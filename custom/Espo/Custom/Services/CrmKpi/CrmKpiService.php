<?php

namespace Espo\Custom\Services\CrmKpi;

use Espo\Custom\Tools\CrmKpi\Alerts;
use Espo\Custom\Tools\CrmKpi\DateRange;
use Espo\Custom\Tools\CrmKpi\FunnelBuilder;
use Espo\Custom\Tools\CrmKpi\KpiContext;
use Espo\Custom\Tools\CrmKpi\WeekOfMonth;
use Espo\Custom\Tools\CrmKpi\YieldBuilder;
use Espo\Core\AclManager;
use Espo\Core\Acl\Table;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

class CrmKpiService
{
    private const ID_CHUNK_SIZE = 500;
    private ?User $appointmentUser = null;
    private ?array $appointmentMetricsCache = null;

    /** @var array<string, mixed>|null */
    private ?array $periodPipelineCache = null;

  /** @var string[] */
    private const ESITI_ANNULLATI = [
        'Annullato dal Potenziale',
        'Annullato dal Consulente',
        'Annullato Azienda',
        'Annullato Call Center',
        'Appuntamento non in agenda',
        'Cliente Assente',
    ];

    /** @var string[] */
    private const STAGE_WON = [
        'Closed Won',
        'Chiuso Positivamente',
    ];

    /** @var string[] */
    private const STAGE_LOST = [
        'Closed Lost',
        'Chiusa persa',
        'Chiuso Negativamente',
    ];

    private const FINANCING_REJECTED_STATES = [
        'Respinto',
    ];

    private const CONTRACT_RECESSO = 'Recesso';

    private const CONTRACT_SOSPESO = 'Sospeso';

    public function __construct(
        private EntityManager $entityManager,
        private AclManager $aclManager,
        private AppointmentDashboard $appointmentDashboard,
    ) {}

    public function getSummary(
        User $user,
        string $period = 'currentMonth',
        ?string $productBrandId = null,
        ?string $dateFrom = null,
        ?string $dateTo = null
    ): object {
        try {
            return $this->buildSummary($user, $period, $productBrandId, $dateFrom, $dateTo);
        } catch (\Espo\Core\Exceptions\BadRequest $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                'CrmKpi getSummary [' . $period . ']: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * Drill-down del KPI. Usa gli stessi filtri e gli stessi predicati dei riquadri.
     * Restituisce un'anteprima limitata, senza alterare il riepilogo esistente.
     */
    public function getAnalysis(
        User $user,
        string $period,
        ?string $productBrandId,
        string $analysisType,
        string $metric = 'totali',
        ?string $sliceKind = null,
        int $sliceIndex = 0,
        ?string $dateFrom = null,
        ?string $dateTo = null
    ): object {
        $allowed = [
            'appuntamenti' => ['totali', 'annullati', 'lordi', 'ingestibili', 'netti'],
            'opportunita' => ['totali', 'perse', 'pending', 'concluse'],
            'contratti' => ['totali', 'recessi', 'lordi', 'finanziamentiRifiutati', 'sospesi', 'netti'],
            'valoreProduzione' => ['totali', 'recessi', 'lordi', 'finanziamentiRifiutati', 'sospesi', 'netti'],
            'provvigioni' => ['totali', 'recessi', 'lordi', 'finanziamentiRifiutati', 'sospesi', 'netti'],
        ];

        if (!isset($allowed[$analysisType]) || !in_array($metric, $allowed[$analysisType], true)) {
            throw new \InvalidArgumentException('Tipologia o metrica KPI non valida.');
        }
        if ($sliceKind !== null && (!in_array($sliceKind, ['weekday', 'week'], true)
            || $sliceIndex < 1 || $sliceIndex > 53
            || !in_array($analysisType, ['appuntamenti', 'contratti'], true)
            || !in_array($metric, $analysisType === 'contratti' ? ['totali', 'netti'] : ['totali', 'lordi', 'netti'], true))) {
            throw new \InvalidArgumentException('Selezione resa KPI non valida.');
        }

        $summary = $this->getSummary($user, $period, $productBrandId, $dateFrom, $dateTo);
        $ctx = new KpiContext($summary->from, $summary->to, $this->normalizeBrandId($productBrandId));
        $records = [];
        $entityType = 'Quote';
        $note = null;

        if ($analysisType === 'appuntamenti') {
            $entityType = 'Appuntamento';
            $base = $this->analysisEntities('Appuntamento', $this->appuntamentiBaseWhere($ctx));
            $lordi = $this->analysisEntities('Appuntamento', $this->combineWhere(
                $this->appuntamentiBaseWhere($ctx), $this->notAnnullatoWhere()
            ));
            $netti = $this->analysisEntities('Appuntamento', $this->combineWhere(
                $this->appuntamentiBaseWhere($ctx), $this->notAnnullatoWhere(), ['status!=' => 'Ingestibile']
            ));
            $records = match ($metric) {
                'annullati' => $this->analysisDifference($base, $lordi),
                'lordi' => $lordi,
                'ingestibili' => $this->analysisDifference($lordi, $netti),
                'netti' => $netti,
                default => $base,
            };
        } elseif ($analysisType === 'opportunita') {
            $entityType = 'Opportunity';
            $appuntamentoIds = $this->getNetAppuntamentoIds($ctx);
            $where = ['appuntamentoId' => $metric === 'pending'
                ? $this->getPendingAppuntamentoIds($appuntamentoIds)
                : $appuntamentoIds];
            if ($ctx->productBrandId) {
                $where['productBrandId'] = $ctx->productBrandId;
            }
            if ($metric === 'perse') {
                $where['stage'] = self::STAGE_LOST;
            } elseif ($metric === 'concluse') {
                $where['stage'] = self::STAGE_WON;
            }
            $records = $appuntamentoIds === [] || ($metric === 'pending' && $where['appuntamentoId'] === [])
                ? [] : $this->analysisEntities('Opportunity', $where);
            if ($metric === 'totali') {
                $note = 'Il KPI usa gli appuntamenti netti come base. Alcuni non hanno opportunità collegate; altri ne hanno più di una.';
            } elseif ($metric === 'pending') {
                $note = 'Pending nel KPI deriva dal sottostato dell’appuntamento collegato.';
            }
        } else {
            $flags = match ($metric) {
                'recessi' => [false, false, false, true, false, false],
                'lordi' => [false, true, false, false, false, false],
                'finanziamentiRifiutati' => [false, true, true, false, false, false],
                'sospesi' => [false, true, false, false, true, false],
                'netti' => [true, true, false, false, false, true],
                default => [false, false, false, false, false, false],
            };
            $records = $this->filterQuotesForTile($ctx, ...$flags);
        }

        $metricValue = $summary->tiles->{$analysisType}->{$metric};
        $sliceLabel = null;
        if ($sliceKind !== null) {
            $columnIndex = $analysisType === 'appuntamenti'
                ? ['totali' => 0, 'lordi' => 1, 'netti' => 2][$metric]
                : ['totali' => 3, 'netti' => 4][$metric];
            $rows = $sliceKind === 'weekday' ? $summary->yieldsByWeekday : $summary->yieldsByWeek;
            if (!isset($rows[$sliceIndex - 1], $rows[$sliceIndex - 1]->cells[$columnIndex])) {
                throw new \InvalidArgumentException('Riga resa KPI non valida.');
            }
            $sliceLabel = (string) $rows[$sliceIndex - 1]->label;
            $metricValue = (int) $rows[$sliceIndex - 1]->cells[$columnIndex]->value;
            if ($analysisType === 'contratti') {
                $records = $this->analysisEntities('Quote', $ctx->quoteWhere());
                if ($metric === 'netti') {
                    $opportunityIds = array_values(array_filter(array_map(
                        fn (Entity $quote) => $quote->get('opportunitaId'), $records
                    )));
                    $rejectedMap = $this->loadOpportunityFinancingRejectedMap($opportunityIds);
                    $records = array_values(array_filter($records,
                        fn (Entity $quote) => $this->isQuoteNetto($quote, $rejectedMap)));
                }
            }
            $weeks = $sliceKind === 'week' ? WeekOfMonth::validWeeksForRange($ctx->from, $ctx->to) : [];
            $records = array_values(array_filter($records, function (Entity $record) use ($analysisType, $sliceKind, $sliceIndex, $weeks): bool {
                $date = $analysisType === 'appuntamenti'
                    ? $this->resolveAppuntamentoDate($record)
                    : $record->get('dateQuoted');
                if (!$date) return false;
                $date = substr((string) $date, 0, 10);
                if ($sliceKind === 'weekday') {
                    return (int) (new \DateTimeImmutable($date))->format('N') === $sliceIndex;
                }
                return isset($weeks[$sliceIndex])
                    && $date >= $weeks[$sliceIndex]['start'] && $date <= $weeks[$sliceIndex]['end'];
            }));
        }

        $records = array_values(array_filter(
            $records,
            fn (Entity $record) => $this->aclManager->check($user, $record, Table::ACTION_READ)
        ));
        $dateField = match ($entityType) {
            'Appuntamento' => 'dataAppuntamento',
            'Opportunity' => 'dataOpportunit',
            default => 'dateQuoted',
        };
        usort($records, static function (Entity $left, Entity $right) use ($dateField, $entityType): int {
            $leftDate = (string) ($left->get($dateField) ?? '');
            $rightDate = (string) ($right->get($dateField) ?? '');
            if ($entityType === 'Appuntamento') {
                $leftDate = $leftDate ?: (string) ($left->get('dateStart') ?? '');
                $rightDate = $rightDate ?: (string) ($right->get('dateStart') ?? '');
            }
            $comparison = strcmp($rightDate, $leftDate);
            if ($comparison !== 0) {
                return $comparison;
            }
            $comparison = strcmp(
                (string) ($right->get('createdAt') ?? ''),
                (string) ($left->get('createdAt') ?? '')
            );
            return $comparison !== 0
                ? $comparison
                : strcmp((string) $right->getId(), (string) $left->getId());
        });
        $totalRecords = count($records);
        $preview = [];
        $statusField = match ($entityType) {
            'Appuntamento' => 'status',
            'Opportunity' => 'stage',
            default => 'statoContratto',
        };
        foreach (array_slice($records, 0, 50) as $record) {
            $dateValue = $record->get($dateField);
            if ($entityType === 'Appuntamento' && !$dateValue
                && $this->aclManager->checkField($user, $entityType, 'dateStart', Table::ACTION_READ)) {
                $dateValue = $record->get('dateStart');
            }
            $row = [
                'id' => $record->getId(),
                'name' => $this->aclManager->checkField($user, $entityType, 'name', Table::ACTION_READ)
                    ? (string) ($record->get('name') ?? $record->getId()) : (string) $record->getId(),
                'date' => $this->aclManager->checkField($user, $entityType, $dateField, Table::ACTION_READ)
                    ? (string) ($dateValue ?? '') : '',
                'status' => $this->aclManager->checkField($user, $entityType, $statusField, Table::ACTION_READ)
                    ? (string) ($record->get($statusField) ?? '') : '',
            ];
            if ($entityType === 'Quote') {
                $canReadAmount = $analysisType === 'provvigioni'
                    ? $this->aclManager->check($user, 'Provvigione', Table::ACTION_READ)
                    : $this->aclManager->checkField($user, 'Quote', 'importoContratto', Table::ACTION_READ);
                $row['amount'] = $canReadAmount
                    ? ($analysisType === 'provvigioni'
                        ? round($this->resolveProvvigioniAmountForQuote($record), 2)
                        : round($this->analysisQuoteAmount($record), 2))
                    : null;
            }
            $extraFields = $entityType === 'Quote'
                ? ['numeroContratto', 'assignedUserName', 'productBrandName', 'statoFinanziamento', 'dataInstallazione']
                : ($entityType === 'Appuntamento'
                    ? ['assignedUserName', 'productBrandName', 'esito', 'sottostato']
                    : ['assignedUserName', 'productBrandName', 'appuntamentoName']);
            foreach ($extraFields as $field) {
                $aclField = match ($field) {
                    'assignedUserName' => 'assignedUser',
                    'productBrandName' => 'productBrand',
                    'appuntamentoName' => 'appuntamento',
                    default => $field,
                };
                $row[$field] = $this->aclManager->checkField($user, $entityType, $aclField, Table::ACTION_READ)
                    ? (string) ($record->get($field) ?? '') : '';
                if ($field === 'numeroContratto' && $row[$field] === ''
                    && $this->aclManager->checkField($user, $entityType, 'numberA', Table::ACTION_READ)) {
                    $row[$field] = (string) ($record->get('numberA') ?? '');
                }
            }
            if ($entityType === 'Quote') {
                $row['commission'] = $this->aclManager->check($user, 'Provvigione', Table::ACTION_READ)
                    ? round($this->resolveProvvigioniAmountForQuote($record), 2) : null;
            }
            $preview[] = $row;
        }

        return (object) [
            'analysisType' => $analysisType,
            'metric' => $metric,
            'entityType' => $entityType,
            'period' => $summary->period,
            'from' => $summary->from,
            'to' => $summary->to,
            'productBrandName' => $summary->productBrandName,
            'tile' => $summary->tiles->{$analysisType},
            'metricValue' => $metricValue,
            'sliceKind' => $sliceKind,
            'sliceLabel' => $sliceLabel,
            'totalRecords' => $totalRecords,
            'records' => $preview,
            'note' => $note,
        ];
    }

    /** @return Entity[] */
    private function analysisEntities(string $entityType, array $where): array
    {
        $result = [];
        foreach ($this->entityManager->getRDBRepository($entityType)->where($where)->find() as $entity) {
            $result[] = $entity;
        }
        return $result;
    }

    /** @param Entity[] $all @param Entity[] $exclude @return Entity[] */
    private function analysisDifference(array $all, array $exclude): array
    {
        $excludeIds = [];
        foreach ($exclude as $entity) {
            $excludeIds[$entity->getId()] = true;
        }
        return array_values(array_filter($all, fn (Entity $entity) => !isset($excludeIds[$entity->getId()])));
    }

    private function analysisQuoteAmount(Entity $quote): float
    {
        foreach (['importoContratto', 'amount', 'grandTotalAmount'] as $attribute) {
            $value = $quote->get($attribute);
            if ($value !== null && $value !== '' && (float) $value !== 0.0) {
                return (float) $value;
            }
        }
        return 0.0;
    }

    private function buildSummary(User $user, string $period, ?string $productBrandId, ?string $dateFrom=null, ?string $dateTo=null): object
    {
        $this->periodPipelineCache = null;
        $this->appointmentUser = $user;
        $this->appointmentMetricsCache = null;

        $period = DateRange::normalizePeriod($period);
        [$from, $to] = DateRange::resolve($period, $dateFrom, $dateTo);
        $ctx = new KpiContext($from, $to, $this->normalizeBrandId($productBrandId));

        $appuntamenti = $this->getAppuntamentiTile($ctx);
        $opportunita = $this->getOpportunitaTile($ctx, (int) $appuntamenti->netti);
        $contratti = $this->getContrattiTile($ctx);
        $valore = $this->getValoreProduzioneTile($ctx);
        $provvigioni = $this->getProvvigioniTile($ctx);

        return (object) [
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'productBrandId' => $ctx->productBrandId,
            'productBrandName' => $this->resolveBrandName($ctx->productBrandId),
            'tiles' => (object) [
                'appuntamenti' => $appuntamenti,
                'opportunita' => $opportunita,
                'contratti' => $contratti,
                'valoreProduzione' => $valore,
                'provvigioni' => $provvigioni,
            ],
            'salesPipeline' => FunnelBuilder::buildSalesPipeline(
                (float) $appuntamenti->totali,
                (float) $appuntamenti->lordi,
                (float) $appuntamenti->netti,
                (float) $contratti->lordi,
                (float) $contratti->netti
            ),
            'yieldsByWeekday' => $this->buildYieldsByWeekday($ctx),
            'yieldsByWeek' => $this->buildYieldsByWeek($ctx),
            'yieldColumns' => YieldBuilder::pipelineColumns(),
            'alerts' => $this->getAlertsSafe($from, $to, $ctx->productBrandId),
        ];
    }

    /** Shared contract classification for the commission dashboard; no writes. */
    public function commissionDashboardQuotes(User $user, KpiContext $ctx): array
    {
        $result = [];
        foreach ($this->filterQuotesForTile($ctx) as $q) {
            if (!$this->aclManager->check($user, $q, Table::ACTION_READ)) continue;
            $bucket = $this->isQuoteRecesso($q) ? 'recessi'
                : ($this->isQuoteFinancingRejected($q) ? 'finanziamentiRifiutati'
                : ($this->isQuoteSospeso($q) ? 'sospesi' : 'netti'));
            $result[] = ['entity' => $q, 'bucket' => $bucket,
                'amount' => $this->resolveProvvigioniAmountForQuote($q)];
        }
        return $result;
    }

    private function normalizeBrandId(?string $productBrandId): ?string
    {
        $productBrandId = trim((string) $productBrandId);

        return $productBrandId !== '' ? $productBrandId : null;
    }

    private function resolveBrandName(?string $productBrandId): ?string
    {
        if (!$productBrandId) {
            return null;
        }

        $brand = $this->entityManager->getEntityById('ProductBrand', $productBrandId);

        return $brand ? (string) $brand->get('name') : null;
    }

    private function appointmentMetrics(KpiContext $ctx): array
    {
        if ($this->appointmentMetricsCache !== null) return $this->appointmentMetricsCache;
        if (!$this->appointmentUser) throw new \LogicException('Utente KPI non impostato.');
        $summary = $this->appointmentDashboard->summary(
            $this->appointmentUser, $ctx->productBrandId,
            $ctx->from === null ? 'totals' : 'custom', $ctx->from, $ctx->to
        );
        return $this->appointmentMetricsCache = $summary->cardMetrics;
    }

    private function getAppuntamentiTile(KpiContext $ctx): object
    {
        $metrics = $this->appointmentMetrics($ctx);
        $tile = new \stdClass();
        foreach (['totali', 'annullatiCallCenter', 'annullati', 'lordi', 'ingestibili', 'netti'] as $key) {
            $tile->$key = $metrics[$key]['count'];
        }
        return $tile;
    }

    private function getOpportunitaTile(KpiContext $ctx, int $nettiAppuntamenti): object
    {
        // Netti appuntamenti = base opportunità
        $totali = $nettiAppuntamenti;
        $concluse = $this->countOpportunities($ctx, won: true);
        $pending = $this->countOpportunities($ctx, pending: true);
        $perse = $this->countOpportunities($ctx, lost: true);

        return (object) [
            'totali' => $totali,
            'concluse' => $concluse,
            'pending' => $pending,
            'perse' => $perse,
        ];
    }

    private function getContrattiTile(KpiContext $ctx): object
    {
        // Allineato ad Appuntamenti: Totali → Recessi → Lordi=Totali−Recessi → … → Netti
        $totali = $this->countQuotes($ctx);
        $recessi = $this->countQuotes($ctx, onlyRecesso: true);
        $lordi = $this->countQuotes($ctx, excludeRecesso: true);
        $finanziamentiRifiutati = $this->countQuotes($ctx, onlyFinancingKo: true, excludeRecesso: true);
        $sospesi = $this->countQuotes($ctx, onlySospesi: true, excludeRecesso: true);
        $netti = $this->countQuotes(
            $ctx,
            excludeFinancingKo: true,
            excludeRecesso: true,
            excludeSospesi: true
        );

        return (object) [
            'totali' => $totali,
            'recessi' => $recessi,
            'lordi' => $lordi,
            'finanziamentiRifiutati' => $finanziamentiRifiutati,
            'sospesi' => $sospesi,
            'netti' => $netti,
        ];
    }

    private function getValoreProduzioneTile(KpiContext $ctx): object
    {
        $totali = $this->sumQuoteAmount($ctx);
        $recessi = $this->sumQuoteAmount($ctx, onlyRecesso: true);
        $lordi = $this->sumQuoteAmount($ctx, excludeRecesso: true);
        $finanziamentiRifiutati = $this->sumQuoteAmount($ctx, onlyFinancingKo: true, excludeRecesso: true);
        $sospesi = $this->sumQuoteAmount($ctx, onlySospesi: true, excludeRecesso: true);
        $netti = $this->sumQuoteAmount(
            $ctx,
            excludeFinancingKo: true,
            excludeRecesso: true,
            excludeSospesi: true
        );

        return (object) [
            'totali' => round($totali, 2),
            'recessi' => round($recessi, 2),
            'lordi' => round($lordi, 2),
            'finanziamentiRifiutati' => round($finanziamentiRifiutati, 2),
            'sospesi' => round($sospesi, 2),
            'netti' => round($netti, 2),
        ];
    }

    private function getProvvigioniTile(KpiContext $ctx): object
    {
        $totali = $this->sumQuoteProvvigioni($ctx);
        $recessi = $this->sumQuoteProvvigioni($ctx, onlyRecesso: true);
        $lordi = $this->sumQuoteProvvigioni($ctx, excludeRecesso: true);
        $finanziamentiRifiutati = $this->sumQuoteProvvigioni($ctx, onlyFinancingKo: true, excludeRecesso: true);
        $sospesi = $this->sumQuoteProvvigioni($ctx, onlySospesi: true, excludeRecesso: true);
        $netti = $this->sumQuoteProvvigioni(
            $ctx,
            excludeFinancingKo: true,
            excludeRecesso: true,
            excludeSospesi: true
        );

        return (object) [
            'totali' => round($totali, 2),
            'recessi' => round($recessi, 2),
            'lordi' => round($lordi, 2),
            'finanziamentiRifiutati' => round($finanziamentiRifiutati, 2),
            'sospesi' => round($sospesi, 2),
            'netti' => round($netti, 2),
        ];
    }

    private function countAppuntamentiTotali(KpiContext $ctx): int
    {
        // Totali = SOLO periodo selezionato, esclusi Pianificati e Rifissati.
        // Usa combineWhere: array_merge su due 'OR' cancellava il filtro date.
        return (int) $this->entityManager
            ->getRDBRepository('Appuntamento')
            ->where($this->appuntamentiBaseWhere($ctx))
            ->count();
    }

    private function countAppuntamentiLordi(KpiContext $ctx): int
    {
        // Lordi = Totali - Annullati
        return (int) $this->entityManager
            ->getRDBRepository('Appuntamento')
            ->where($this->combineWhere(
                $this->appuntamentiBaseWhere($ctx),
                $this->notAnnullatoWhere()
            ))
            ->count();
    }

    private function countAppuntamentiIngestibili(KpiContext $ctx): int
    {
        return (int) $this->entityManager
            ->getRDBRepository('Appuntamento')
            ->where($this->combineWhere(
                $this->appuntamentiBaseWhere($ctx),
                $this->notAnnullatoWhere(),
                ['status' => 'Ingestibile']
            ))
            ->count();
    }

    private function countAppuntamentiNetti(KpiContext $ctx): int
    {
        // Derivato in getAppuntamentiTile; tenuto per aggregazioni
        return (int) $this->entityManager
            ->getRDBRepository('Appuntamento')
            ->where($this->combineWhere(
                $this->appuntamentiBaseWhere($ctx),
                $this->notAnnullatoWhere(),
                ['status!=' => 'Ingestibile']
            ))
            ->count();
    }

    /**
     * Base comune tile Appuntamenti: periodo + esclusione Pianificati/Rifissati.
     *
     * @return array<string, mixed>
     */
    private function appuntamentiBaseWhere(KpiContext $ctx): array
    {
        // Stessa popolazione del KPI Appuntamenti, comprese catene rifissate e permessi.
        return ['id' => array_column($this->appointmentMetrics($ctx)['totali']['records'], 'id')];
    }

    /**
     * Compone clausole WHERE senza array_merge: due chiavi 'OR'/'AND' in merge
     * sovrascrivono il filtro periodo e contano TUTTA la storia.
     *
     * @param array<string, mixed> ...$parts
     * @return array<string, mixed>
     */
    private function combineWhere(array ...$parts): array
    {
        $clauses = [];

        foreach ($parts as $part) {
            if ($part === []) {
                continue;
            }

            $clauses[] = $part;
        }

        if ($clauses === []) {
            return [];
        }

        if (count($clauses) === 1) {
            return $clauses[0];
        }

        return ['AND' => $clauses];
    }

    /**
     * @return array<string, mixed>
     */
    private function notPianificatoWhere(): array
    {
        return ['status!=' => 'Planned'];
    }

    /**
     * @return array<string, mixed>
     */
    private function notRifissatoWhere(): array
    {
        return [
            'OR' => [
                ['sottostato!=' => 'Rifissato'],
                ['sottostato' => null],
                ['sottostato' => ''],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function notAnnullatoWhere(): array
    {
        return [
            'AND' => [
                [
                    'OR' => [
                        ['sottostato!=' => ['Annullato', 'Non Ricevuto']],
                        ['sottostato' => null],
                        ['sottostato' => ''],
                    ],
                ],
                [
                    'OR' => [
                        ['esito' => null],
                        ['esito' => ''],
                        ['esito!=' => self::ESITI_ANNULLATI],
                    ],
                ],
            ],
        ];
    }

    /**
     * Appuntamenti netti = lordi - ingestibili (esclusi Rifissati e Annullati).
     *
     * @return string[]
     */
    private function getNetAppuntamentoIds(KpiContext $ctx): array
    {
        $ids = [];

        $collection = $this->entityManager
            ->getRDBRepository('Appuntamento')
            ->select(['id'])
            ->where($this->combineWhere(
                $this->appuntamentiBaseWhere($ctx),
                $this->notAnnullatoWhere(),
                ['status!=' => 'Ingestibile']
            ))
            ->find();

        foreach ($collection as $appuntamento) {
            $ids[] = $appuntamento->getId();
        }

        return $ids;
    }

    private function countOpportunities(
        KpiContext $ctx,
        bool $won = false,
        bool $pending = false,
        bool $lost = false
    ): int {
        if ($pending) {
            return $this->countOpportunitiesPending($this->getNetAppuntamentoIds($ctx), $ctx);
        }

        $appuntamentoIds = $this->getNetAppuntamentoIds($ctx);

        if ($appuntamentoIds === []) {
            return 0;
        }

        $where = [
            'appuntamentoId' => $appuntamentoIds,
        ];

        if ($ctx->productBrandId) {
            $where['productBrandId'] = $ctx->productBrandId;
        }

        if ($won) {
            $where['stage'] = self::STAGE_WON;
        } elseif ($lost) {
            $where['stage'] = self::STAGE_LOST;
        }

        return (int) $this->entityManager
            ->getRDBRepository('Opportunity')
            ->where($where)
            ->count();
    }

    /**
     * @param string[] $appuntamentoIds
     */
    private function countOpportunitiesPending(array $appuntamentoIds, KpiContext $ctx): int
    {
        $pendingAppuntamentoIds = $this->getPendingAppuntamentoIds($appuntamentoIds);

        if ($pendingAppuntamentoIds === []) {
            return 0;
        }

        $where = [
            'appuntamentoId' => $pendingAppuntamentoIds,
        ];

        if ($ctx->productBrandId) {
            $where['productBrandId'] = $ctx->productBrandId;
        }

        return (int) $this->entityManager
            ->getRDBRepository('Opportunity')
            ->where($where)
            ->count();
    }

    /**
     * @param string[] $appuntamentoIds
     * @return string[]
     */
    private function getPendingAppuntamentoIds(array $appuntamentoIds): array
    {
        $ids = [];

        $collection = $this->entityManager
            ->getRDBRepository('Appuntamento')
            ->select(['id'])
            ->where([
                'id' => $appuntamentoIds,
                'sottostato' => 'Pending',
            ])
            ->find();

        foreach ($collection as $appuntamento) {
            $ids[] = $appuntamento->getId();
        }

        return $ids;
    }

    private function countQuotes(
        KpiContext $ctx,
        bool $excludeFinancingKo = false,
        bool $excludeRecesso = false,
        bool $onlyFinancingKo = false,
        bool $onlyRecesso = false,
        bool $onlySospesi = false,
        bool $excludeSospesi = false
    ): int {
        if (
            $onlyFinancingKo
            || $excludeFinancingKo
            || $onlyRecesso
            || $excludeRecesso
            || $onlySospesi
            || $excludeSospesi
        ) {
            return $this->countQuotesResolved(
                $ctx,
                $excludeFinancingKo,
                $excludeRecesso,
                $onlyFinancingKo,
                $onlyRecesso,
                $onlySospesi,
                $excludeSospesi
            );
        }

        return (int) $this->entityManager
            ->getRDBRepository('Quote')
            ->where($this->quoteFilterWhere(
                $ctx,
                $excludeFinancingKo,
                $excludeRecesso,
                $onlyFinancingKo,
                $onlyRecesso,
                $onlySospesi,
                $excludeSospesi
            ))
            ->count();
    }

    private function sumQuoteAmount(
        KpiContext $ctx,
        bool $excludeFinancingKo = false,
        bool $excludeRecesso = false,
        bool $onlyFinancingKo = false,
        bool $onlyRecesso = false,
        bool $onlySospesi = false,
        bool $excludeSospesi = false
    ): float {
        if (
            $onlyFinancingKo
            || $excludeFinancingKo
            || $onlyRecesso
            || $excludeRecesso
            || $onlySospesi
            || $excludeSospesi
        ) {
            return $this->sumQuoteFieldResolved(
                $ctx,
                ['importoContratto', 'amount', 'grandTotalAmount'],
                $excludeFinancingKo,
                $excludeRecesso,
                $onlyFinancingKo,
                $onlyRecesso,
                $onlySospesi,
                $excludeSospesi
            );
        }

        return $this->safeSum(
            'Quote',
            $this->quoteFilterWhere(
                $ctx,
                $excludeFinancingKo,
                $excludeRecesso,
                $onlyFinancingKo,
                $onlyRecesso,
                $onlySospesi,
                $excludeSospesi
            ),
            ['importoContratto', 'amount', 'grandTotalAmount']
        );
    }

    private function sumQuoteProvvigioni(
        KpiContext $ctx,
        bool $excludeFinancingKo = false,
        bool $excludeRecesso = false,
        bool $onlyFinancingKo = false,
        bool $onlyRecesso = false,
        bool $onlySospesi = false,
        bool $excludeSospesi = false
    ): float {
        // Sempre via resolve: su Recesso/Sospeso totaleProvvigioni può essere 0
        // (provvigioni Inesigibili escluse dal campo), ma il KPI deve mostrare l'importo.
        $quotes = $this->filterQuotesForTile(
            $ctx,
            $excludeFinancingKo,
            $excludeRecesso,
            $onlyFinancingKo,
            $onlyRecesso,
            $onlySospesi,
            $excludeSospesi
        );

        $sum = 0.0;

        foreach ($quotes as $quote) {
            $sum += $this->resolveProvvigioniAmountForQuote($quote);
        }

        return $sum;
    }

    /**
     * Importo provvigioni per KPI: somma righe Provvigione (anche Inesigibili),
     * fallback a Quote.totaleProvvigioni.
     */
    private function resolveProvvigioniAmountForQuote(Entity $quote): float
    {
        $quoteId = $quote->getId();

        if ($quoteId) {
            $fromRows = $this->sumProvvigioneRowsForQuoteId($quoteId);

            if ($fromRows > 0.0) {
                return $fromRows;
            }
        }

        $stored = $quote->get('totaleProvvigioni');

        if ($stored !== null && $stored !== '' && (float) $stored !== 0.0) {
            return (float) $stored;
        }

        return 0.0;
    }

    private function sumProvvigioneRowsForQuoteId(string $quoteId): float
    {
        $totale = 0.0;

        $collection = $this->entityManager
            ->getRDBRepository('Provvigione')
            ->where(['contrattoId' => $quoteId])
            ->find();

        foreach ($collection as $provvigione) {
            $importo = $provvigione->get('importoConsolidato') ?? $provvigione->get('importo');

            if ($importo === null || $importo === '') {
                continue;
            }

            $totale += (float) $importo;
        }

        return round($totale, 2);
    }

    private function countQuotesResolved(
        KpiContext $ctx,
        bool $excludeFinancingKo = false,
        bool $excludeRecesso = false,
        bool $onlyFinancingKo = false,
        bool $onlyRecesso = false,
        bool $onlySospesi = false,
        bool $excludeSospesi = false
    ): int {
        return count($this->filterQuotesForTile(
            $ctx,
            $excludeFinancingKo,
            $excludeRecesso,
            $onlyFinancingKo,
            $onlyRecesso,
            $onlySospesi,
            $excludeSospesi
        ));
    }

    /**
     * @param string[] $attributes
     */
    private function sumQuoteFieldResolved(
        KpiContext $ctx,
        array $attributes,
        bool $excludeFinancingKo = false,
        bool $excludeRecesso = false,
        bool $onlyFinancingKo = false,
        bool $onlyRecesso = false,
        bool $onlySospesi = false,
        bool $excludeSospesi = false
    ): float {
        $quotes = $this->filterQuotesForTile(
            $ctx,
            $excludeFinancingKo,
            $excludeRecesso,
            $onlyFinancingKo,
            $onlyRecesso,
            $onlySospesi,
            $excludeSospesi
        );
        $sum = 0.0;

        foreach ($quotes as $quote) {
            foreach ($attributes as $attribute) {
                $value = $quote->get($attribute);

                if ($value !== null && $value !== '' && (float) $value !== 0.0) {
                    $sum += (float) $value;
                    break;
                }
            }
        }

        return $sum;
    }

    /**
     * @return Entity[]
     */
    private function filterQuotesForTile(
        KpiContext $ctx,
        bool $excludeFinancingKo = false,
        bool $excludeRecesso = false,
        bool $onlyFinancingKo = false,
        bool $onlyRecesso = false,
        bool $onlySospesi = false,
        bool $excludeSospesi = false
    ): array {
        $collection = $this->entityManager
            ->getRDBRepository('Quote')
            ->where($ctx->quoteWhere())
            ->find();

        $opportunityIds = [];

        foreach ($collection as $quote) {
            $opportunityId = $quote->get('opportunitaId');

            if ($opportunityId) {
                $opportunityIds[] = $opportunityId;
            }
        }

        $opportunityRejectedMap = $this->loadOpportunityFinancingRejectedMap($opportunityIds);
        $matched = [];

        foreach ($collection as $quote) {
            if ($this->quoteMatchesTileFilter(
                $quote,
                $opportunityRejectedMap,
                $excludeFinancingKo,
                $excludeRecesso,
                $onlyFinancingKo,
                $onlyRecesso,
                $onlySospesi,
                $excludeSospesi
            )) {
                $matched[] = $quote;
            }
        }

        return $matched;
    }

    /**
     * @param array<string, bool> $opportunityRejectedMap
     */
    private function quoteMatchesTileFilter(
        Entity $quote,
        array $opportunityRejectedMap,
        bool $excludeFinancingKo,
        bool $excludeRecesso,
        bool $onlyFinancingKo,
        bool $onlyRecesso,
        bool $onlySospesi,
        bool $excludeSospesi,
    ): bool {
        $isRecesso = $this->isQuoteRecesso($quote);
        $isFinancingRejected = $this->isQuoteFinancingRejected($quote, $opportunityRejectedMap);
        $isSospeso = $this->isQuoteSospeso($quote);

        if ($onlyRecesso) {
            return $isRecesso;
        }

        if ($excludeRecesso && $isRecesso) {
            return false;
        }

        if ($onlyFinancingKo) {
            return $isFinancingRejected;
        }

        if ($onlySospesi) {
            return $isSospeso;
        }

        if ($excludeFinancingKo && $isFinancingRejected) {
            return false;
        }

        if ($excludeSospesi && $isSospeso) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function quoteFilterWhere(
        KpiContext $ctx,
        bool $excludeFinancingKo = false,
        bool $excludeRecesso = false,
        bool $onlyFinancingKo = false,
        bool $onlyRecesso = false,
        bool $onlySospesi = false,
        bool $excludeSospesi = false
    ): array {
        $where = $ctx->quoteWhere();

        if ($onlyRecesso) {
            return array_merge($where, ['statoContratto' => self::CONTRACT_RECESSO]);
        }

        if ($onlyFinancingKo) {
            return array_merge($where, $this->financingRejectedWhere());
        }

        if ($onlySospesi) {
            return array_merge($where, [
                'OR' => [
                    ['statoContratto' => self::CONTRACT_SOSPESO],
                    ['numeroContratto' => null],
                    ['numeroContratto' => ''],
                ],
            ]);
        }

        $excludedStates = [];

        if ($excludeRecesso) {
            $excludedStates[] = self::CONTRACT_RECESSO;
        }

        if ($excludeSospesi) {
            $excludedStates[] = self::CONTRACT_SOSPESO;
        }

        if ($excludedStates !== []) {
            $where['statoContratto!='] = $excludedStates;
        }

        if ($excludeSospesi) {
            $where[] = [
                'AND' => [
                    ['numeroContratto!=' => null],
                    ['numeroContratto!=' => ''],
                ],
            ];
        }

        if ($excludeFinancingKo) {
            $where[] = $this->excludeFinancingRejectedWhere();
        }

        return $where;
    }

    /**
     * Finanziamento respinto: solo Respinto e mai su contratti in recesso
     * (il recesso annulla il finanziamento senza richiesta/rifiuto bancario).
     *
     * @return array<string, mixed>
     */
    private function financingRejectedWhere(): array
    {
        return [
            'AND' => [
                ['statoContratto!=' => self::CONTRACT_RECESSO],
                [
                    'OR' => [
                        ['statoFinanziamento' => self::FINANCING_REJECTED_STATES],
                        ['opportunita.statoFinanziamento' => self::FINANCING_REJECTED_STATES],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function excludeFinancingRejectedWhere(): array
    {
        return [
            'NOT' => $this->financingRejectedWhere(),
        ];
    }

    private function isFinancingRejectedState(?string $state): bool
    {
        return $state !== null
            && $state !== ''
            && in_array($state, self::FINANCING_REJECTED_STATES, true);
    }

    private function isQuoteRecesso(Entity $quote, ?Entity $opportunity = null): bool
    {
        if ($quote->get('statoContratto') === self::CONTRACT_RECESSO) {
            return true;
        }

        if ($opportunity !== null) {
            return $opportunity->get('statoContratto') === self::CONTRACT_RECESSO;
        }

        $opportunityId = $quote->get('opportunitaId');

        if (!$opportunityId) {
            return false;
        }

        $linkedOpportunity = $this->entityManager->getEntityById('Opportunity', $opportunityId);

        return $linkedOpportunity
            && $linkedOpportunity->get('statoContratto') === self::CONTRACT_RECESSO;
    }

    private function isQuoteSospeso(Entity $quote, ?Entity $opportunity = null): bool
    {
        if ($this->isQuoteRecesso($quote, $opportunity)) {
            return false;
        }

        // Senza numero contratto: trattato come sospeso nei KPI (in attesa numerazione).
        if (!$this->quoteHasNumeroContratto($quote)) {
            return true;
        }

        if ($quote->get('statoContratto') === self::CONTRACT_SOSPESO) {
            return true;
        }

        if ($opportunity !== null) {
            return $opportunity->get('statoContratto') === self::CONTRACT_SOSPESO;
        }

        $opportunityId = $quote->get('opportunitaId');

        if (!$opportunityId) {
            return false;
        }

        $linkedOpportunity = $this->entityManager->getEntityById('Opportunity', $opportunityId);

        return $linkedOpportunity
            && !$this->isQuoteRecesso($quote, $linkedOpportunity)
            && $linkedOpportunity->get('statoContratto') === self::CONTRACT_SOSPESO;
    }

    private function quoteHasNumeroContratto(Entity $quote): bool
    {
        $value = $quote->get('numeroContratto');

        return $value !== null && trim((string) $value) !== '';
    }

    /**
     * @param array<string, bool>|null $opportunityRejectedMap
     */
    private function isQuoteFinancingRejected(Entity $quote, ?array $opportunityRejectedMap = null): bool
    {
        if ($this->isQuoteRecesso($quote)) {
            return false;
        }

        if ($this->isFinancingRejectedState($quote->get('statoFinanziamento'))) {
            return true;
        }

        $opportunityId = $quote->get('opportunitaId');

        if (!$opportunityId) {
            return false;
        }

        if ($opportunityRejectedMap !== null) {
            return $opportunityRejectedMap[$opportunityId] ?? false;
        }

        $opportunity = $this->entityManager->getEntityById('Opportunity', $opportunityId);

        if (!$opportunity || $this->isQuoteRecesso($quote, $opportunity)) {
            return false;
        }

        return $this->isFinancingRejectedState($opportunity->get('statoFinanziamento'));
    }

    /**
     * @param string[] $opportunityIds
     * @return array<string, bool>
     */
    private function loadOpportunityFinancingRejectedMap(array $opportunityIds): array
    {
        $opportunityIds = array_values(array_unique(array_filter($opportunityIds)));

        if ($opportunityIds === []) {
            return [];
        }

        $map = [];

        $collection = $this->entityManager
            ->getRDBRepository('Opportunity')
            ->select(['id', 'statoContratto', 'statoFinanziamento'])
            ->where(['id' => $opportunityIds])
            ->find();

        foreach ($collection as $opportunity) {
            $map[$opportunity->getId()] = $opportunity->get('statoContratto') !== self::CONTRACT_RECESSO
                && $this->isFinancingRejectedState($opportunity->get('statoFinanziamento'));
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $where
     * @param string[] $attributes
     */
    private function safeSum(string $entityType, array $where, array $attributes): float
    {
        foreach ($attributes as $attribute) {
            try {
                $sum = $this->entityManager
                    ->getRDBRepository($entityType)
                    ->where($where)
                    ->sum($attribute);

                if ($sum !== null && (float) $sum !== 0.0) {
                    return (float) $sum;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return 0.0;
    }

    /**
     * @return object[]
     */
    private function buildYieldsByWeekday(KpiContext $ctx): array
    {
        try {
            $aggregated = $this->getPeriodPipelines($ctx);

            return YieldBuilder::buildWeekdayRows($aggregated['weekday']);
        } catch (\Throwable $e) {
            $this->logYieldError('weekday', $e);

            return YieldBuilder::emptyWeekdayRows();
        }
    }

    /**
     * @return object[]
     */
    private function buildYieldsByWeek(KpiContext $ctx): array
    {
        try {
            $aggregated = $this->getPeriodPipelines($ctx);

            return YieldBuilder::buildWeekRows(
                $aggregated['week'],
                $aggregated['weeks']
            );
        } catch (\Throwable $e) {
            $this->logYieldError('week', $e);

            return YieldBuilder::emptyWeekRows();
        }
    }

    /**
     * @return array{
     *   weekday: array<int, array<string, int>>,
     *   week: array<int, array<string, int>>,
     *   weeks: array<int, array<string, mixed>>
     * }
     */
    private function getPeriodPipelines(KpiContext $ctx): array
    {
        if ($this->periodPipelineCache !== null) {
            return $this->periodPipelineCache;
        }

        $this->periodPipelineCache = $this->aggregatePeriodPipelines($ctx);

        return $this->periodPipelineCache;
    }

    private function logYieldError(string $scope, \Throwable $e): void
    {
        error_log('CrmKpi yieldsBy' . $scope . ': ' . $e->getMessage());
    }

    /**
     * @return array{
     *   weekday: array<int, array<string, int>>,
     *   week: array<int, array<string, int>>,
     *   weeks: array<int, array<string, mixed>>
     * }
     */
    private function aggregatePeriodPipelines(KpiContext $ctx): array
    {
        $weekdayBuckets = $this->initWeekdayBuckets();
        $weekBuckets = [];
        $weeks = WeekOfMonth::validWeeksForRange($ctx->from, $ctx->to);

        foreach (array_keys($weeks) as $weekIndex) {
            $weekBuckets[$weekIndex] = YieldBuilder::emptyMetrics();
        }

        $collection = $this->entityManager
            ->getRDBRepository('Appuntamento')
            ->where($ctx->appuntamentoWhere())
            ->find();

        $included = array_fill_keys(array_column($this->appointmentMetrics($ctx)['totali']['records'], 'id'), true);
        foreach ($collection as $appuntamento) {
            if (!isset($included[$appuntamento->getId()])) continue;
            $date = $this->resolveAppuntamentoDate($appuntamento);

            if (!$date || !$this->isDateInPeriod($date, $ctx)) {
                continue;
            }

            $weekday = (int) (new \DateTimeImmutable($date))->format('N');
            $weekIndex = WeekOfMonth::resolveIndexForDate($date);

            if (
                !$this->isAppuntamentoPianificato($appuntamento)
                && !$this->isAppuntamentoRifissato($appuntamento)
                && $appuntamento->get('esito') !== 'Annullato Call Center'
            ) {
                $weekdayBuckets[$weekday]['appuntamentiTotali']++;
            }

            if ($this->isAppuntamentoLordo($appuntamento)) {
                $weekdayBuckets[$weekday]['appuntamentiLordi']++;
            }

            if ($this->isAppuntamentoNetto($appuntamento)) {
                $weekdayBuckets[$weekday]['appuntamentiNetti']++;
            }

            if ($weekIndex !== null && isset($weekBuckets[$weekIndex])) {
                if (
                    !$this->isAppuntamentoPianificato($appuntamento)
                    && !$this->isAppuntamentoRifissato($appuntamento)
                && $appuntamento->get('esito') !== 'Annullato Call Center'
                ) {
                    $weekBuckets[$weekIndex]['appuntamentiTotali']++;
                }

                if ($this->isAppuntamentoLordo($appuntamento)) {
                    $weekBuckets[$weekIndex]['appuntamentiLordi']++;
                }

                if ($this->isAppuntamentoNetto($appuntamento)) {
                    $weekBuckets[$weekIndex]['appuntamentiNetti']++;
                }
            }
        }

        try {
            $this->aggregateQuotesByDate($ctx, $weekdayBuckets, $weekBuckets);
        } catch (\Throwable $e) {
            $this->logYieldError('quotes', $e);
        }

        return [
            'weekday' => $weekdayBuckets,
            'week' => $weekBuckets,
            'weeks' => $weeks,
        ];
    }

    /**
     * @return array<int, array<string, int>>
     */
    private function initWeekdayBuckets(): array
    {
        $buckets = [];

        for ($day = 1; $day <= 7; $day++) {
            $buckets[$day] = YieldBuilder::emptyMetrics();
        }

        return $buckets;
    }

    /**
     * @param string[] $appuntamentoIds
     * @param array<int, array<string, int>> $weekdayBuckets
     * @param array<int, array<string, int>> $weekBuckets
     */
    private function aggregateOpportunitiesByAppuntamento(
        KpiContext $ctx,
        array $appuntamentoIds,
        array &$weekdayBuckets,
        array &$weekBuckets,
    ): void {
        foreach (array_chunk($appuntamentoIds, self::ID_CHUNK_SIZE) as $idChunk) {
            $appuntamentoDates = $this->loadAppuntamentoDates($idChunk);

            $where = ['appuntamentoId' => $idChunk];

            if ($ctx->productBrandId) {
                $where['productBrandId'] = $ctx->productBrandId;
            }

            $collection = $this->entityManager
                ->getRDBRepository('Opportunity')
                ->where($where)
                ->find();

            foreach ($collection as $opportunity) {
                $appuntamentoId = $opportunity->get('appuntamentoId');
                $date = $appuntamentoDates[$appuntamentoId] ?? null;

                if (!$date) {
                    continue;
                }

                $weekday = (int) (new \DateTimeImmutable($date))->format('N');
                $weekIndex = WeekOfMonth::resolveIndexForDate($date);

                $weekdayBuckets[$weekday]['opportunita']++;

                if ($weekIndex !== null && isset($weekBuckets[$weekIndex])) {
                    $weekBuckets[$weekIndex]['opportunita']++;
                }
            }
        }
    }

    /**
     * @param array<int, array<string, int>> $weekdayBuckets
     * @param array<int, array<string, int>> $weekBuckets
     */
    private function aggregateQuotesByDate(
        KpiContext $ctx,
        array &$weekdayBuckets,
        array &$weekBuckets,
    ): void {
        $collection = $this->entityManager
            ->getRDBRepository('Quote')
            ->where($ctx->quoteWhere())
            ->find();

        $opportunityIds = [];

        foreach ($collection as $quote) {
            $opportunityId = $quote->get('opportunitaId');

            if ($opportunityId) {
                $opportunityIds[] = $opportunityId;
            }
        }

        $opportunityRejectedMap = $this->loadOpportunityFinancingRejectedMap($opportunityIds);

        foreach ($collection as $quote) {
            $date = $quote->get('dateQuoted');

            if (!$date) {
                continue;
            }

            $date = substr((string) $date, 0, 10);
            $weekday = (int) (new \DateTimeImmutable($date))->format('N');
            $weekIndex = WeekOfMonth::resolveIndexForDate($date);

            $weekdayBuckets[$weekday]['contratti']++;

            if ($this->isQuoteNetto($quote, $opportunityRejectedMap)) {
                $weekdayBuckets[$weekday]['contrattiNetti']++;
            }

            if ($weekIndex !== null && isset($weekBuckets[$weekIndex])) {
                $weekBuckets[$weekIndex]['contratti']++;

                if ($this->isQuoteNetto($quote, $opportunityRejectedMap)) {
                    $weekBuckets[$weekIndex]['contrattiNetti']++;
                }
            }
        }
    }

    /**
     * @param string[] $appuntamentoIds
     * @return array<string, string>
     */
    private function loadAppuntamentoDates(array $appuntamentoIds): array
    {
        $dates = [];

        foreach (array_chunk($appuntamentoIds, self::ID_CHUNK_SIZE) as $idChunk) {
            $collection = $this->entityManager
                ->getRDBRepository('Appuntamento')
                ->where(['id' => $idChunk])
                ->find();

            foreach ($collection as $appuntamento) {
                $date = $this->resolveAppuntamentoDate($appuntamento);

                if ($date) {
                    $dates[$appuntamento->getId()] = $date;
                }
            }
        }

        return $dates;
    }

    /**
     * @param array<string, bool>|null $opportunityRejectedMap
     */
    private function isQuoteNetto(Entity $quote, ?array $opportunityRejectedMap = null): bool
    {
        if ($this->isQuoteRecesso($quote)) {
            return false;
        }

        if ($this->isQuoteFinancingRejected($quote, $opportunityRejectedMap)) {
            return false;
        }

        if ($this->isQuoteSospeso($quote)) {
            return false;
        }

        return true;
    }

    private function resolveAppuntamentoDate(Entity $appuntamento): ?string
    {
        $date = $appuntamento->get('dataAppuntamento');

        if ($date) {
            return substr((string) $date, 0, 10);
        }

        $dateStart = $appuntamento->get('dateStart');

        if (!$dateStart) {
            return null;
        }

        return substr((string) $dateStart, 0, 10);
    }

    /**
     * Sicurezza: anche se la WHERE SQL perde il periodo, le rese restano nel range.
     */
    private function isDateInPeriod(string $date, KpiContext $ctx): bool
    {
        if ($ctx->from !== null && $date < $ctx->from) {
            return false;
        }

        if ($ctx->to !== null && $date > $ctx->to) {
            return false;
        }

        return true;
    }

    private function isAppuntamentoPianificato(Entity $appuntamento): bool
    {
        return $appuntamento->get('status') === 'Planned';
    }

    private function isAppuntamentoRifissato(Entity $appuntamento): bool
    {
        return $appuntamento->get('sottostato') === 'Rifissato';
    }

    private function isAppuntamentoLordo(Entity $appuntamento): bool
    {
        if ($this->isAppuntamentoPianificato($appuntamento) || $this->isAppuntamentoRifissato($appuntamento)) {
            return false;
        }

        return $this->isAppuntamentoNotAnnullato($appuntamento);
    }

    private function isAppuntamentoNetto(Entity $appuntamento): bool
    {
        if (!$this->isAppuntamentoLordo($appuntamento)) {
            return false;
        }

        return $appuntamento->get('status') !== 'Ingestibile';
    }

    private function isAppuntamentoNotAnnullato(Entity $appuntamento): bool
    {
        $sottostato = $appuntamento->get('sottostato');

        if (in_array($sottostato, ['Annullato', 'Non Ricevuto'], true)) {
            return false;
        }

        $esito = $appuntamento->get('esito');

        if ($esito && in_array($esito, self::ESITI_ANNULLATI, true)) {
            return false;
        }

        return true;
    }

    /**
     * @return object[]
     */
    private function getAlertsSafe(?string $from, ?string $to, ?string $productBrandId): array
    {
        try {
            $built = (new Alerts($this->entityManager))->build($from, $to, $productBrandId);

            return $built->criticita ?? [];
        } catch (\Throwable) {
            return [];
        }
    }
}
