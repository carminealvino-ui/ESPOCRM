<?php
declare(strict_types=1);

namespace Espo\Modules\McReport\Services;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use PDO;

final class AppointmentCountGrids
{
    private const GROUPS = [
        'status' => 'a.status', 'sottostato' => 'a.sottostato', 'esito' => 'a.esito',
        'azienda' => 'a.azienda', 'callCenter' => 'a.call_center',
        'cAP.area' => 'cap.area_id', 'cAP.macroArea' => 'cap.macro_area_id',
        'productBrand' => 'a.product_brand_id', 'productCategory' => 'a.product_category_id',
        'MONTH:dataAppuntamento' => "DATE_FORMAT(a.data_appuntamento, '%Y-%m')",
        'WEEK:dataAppuntamento' => "CONCAT(SUBSTRING(YEARWEEK(a.data_appuntamento, 3), 1, 4), '/', TRIM(LEADING '0' FROM SUBSTRING(YEARWEEK(a.data_appuntamento, 3), 5, 2)))",
    ];
    private const FIELDS = [
        'status' => 'a.status', 'sottostato' => 'a.sottostato', 'esito' => 'a.esito',
        'azienda' => 'a.azienda', 'callCenter' => 'a.call_center', 'tipo' => 'a.tipo',
        'dataAppuntamento' => 'a.data_appuntamento', 'cAP.areaId' => 'cap.area_id',
    ];

    public function __construct(private EntityManager $entityManager, private AclManager $acl) {}

    public function run(string $id, User $user, DateTimeImmutable $asOf, array $runtime = []): array
    {
        if (!$user->isAdmin() || !$this->acl->checkScope($user, 'Appuntamento', 'read')) {
            throw new Forbidden();
        }
        $definition = $this->entityManager->getEntityById('McReportDefinition', $id);
        if (!$definition || $definition->get('sourceDeleted') || $definition->get('reportType') !== 'Grid' ||
            $definition->get('targetType') !== 'Appuntamento') {
            throw new BadRequest('Definizione appuntamenti non supportata.');
        }
        $config = (array) $definition->get('definition');
        $decode = static fn(string $key): array => json_decode($config[$key] ?? 'null', true, 512, JSON_THROW_ON_ERROR) ?? [];
        $groups = $decode('group_by');
        if (!$groups || array_diff($groups, array_keys(self::GROUPS)) || $decode('columns') !== ['COUNT:id'] ||
            ($decode('runtime_filters') && $id !== '6aacdf49afdb09d74') || $decode('filters_data')) {
            throw new BadRequest('Raggruppamento o filtri non supportati.');
        }
        $columns = array_map(static fn(string $key): string => self::GROUPS[$key], $groups);
        $where = ['a.deleted=0', "COALESCE(a.sottostato,'') <> 'Rifissato'", "COALESCE(a.esito,'') <> 'Annullato Call Center'"]; $params = [];
        foreach ($decode('filters_data_list') as $filter) {
            if ($filter === []) {
                continue;
            }
            if (($filter['type'] ?? null) === 'complexExpression' && $id === '6aacdf49afdb09d74' && ($filter['params']['expression'] ?? null) === "NOT_EQUAL:(IFNULL:(sottostato, ''), 'Rifissato')") {
                $where[] = "COALESCE(a.sottostato, '') <> 'Rifissato'";
                continue;
            }
            $where[] = $this->filter($filter['params'] ?? [], $asOf->setTimezone(new DateTimeZone('Europe/Rome')), $params);
        }
        if ($runtime && $id !== '6aacdf49afdb09d74') {
            throw new BadRequest('Il report non accetta filtri aggiuntivi.');
        }
        foreach ($runtime as $field => $value) {
            $where[] = $this->runtimeCondition($field, $value, $params);
        }
        $groupSql = implode(', ', $columns);
        $stmt = $this->entityManager->getPDO()->prepare(
            "SELECT $groupSql, COUNT(*) FROM appuntamento a LEFT JOIN c_a_p cap ON cap.id=a.c_a_p_id AND cap.deleted=0 WHERE " . implode(' AND ', $where) . " GROUP BY $groupSql"
        );
        $stmt->execute($params);
        $grid = []; $total = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
            $count = (int) array_pop($row);
            $total += $count;
            $node = &$grid;
            foreach ($row as $value) {
                $key = $value ?? '';
                if (!isset($node[$key])) {
                    $node[$key] = [];
                }
                $node = &$node[$key];
            }
            $node['COUNT:id'] = $count;
            unset($node);
        }
        if (str_starts_with($groups[0], 'MONTH:')) {
            $grid = MonthlyGridCompletion::fill($grid, ['COUNT:id'], count($groups) > 1);
        }
        return ['sums' => $total === 0 && count($groups) === 1 ? [] : ['COUNT:id' => $total], 'data' => $grid];
    }

    private function filter(array $filter, DateTimeImmutable $asOf, array &$params): string
    {
        $type = $filter['type'] ?? '';
        $value = $filter['value'] ?? null;
        if (in_array($type, ['and','or'], true) && is_array($value) && $value) {
            $parts = [];
            foreach ($value as $nested) {
                $parts[] = $this->filter($nested, $asOf, $params);
            }
            return '(' . implode(' ' . strtoupper($type) . ' ', $parts) . ')';
        }

        $field = self::FIELDS[$filter['field'] ?? $filter['attribute'] ?? ''] ?? null;
        if (!$field) {
            throw new BadRequest('Campo filtro appuntamenti non supportato.');
        }
        if ($type === 'ever') {
            return '1=1';
        }
        if ($type === 'isNull' || $type === 'isNotNull') {
            return $field . ($type === 'isNull' ? ' IS NULL' : ' IS NOT NULL');
        }
        if ($type === 'notEquals' && is_scalar($value)) {
            $params[] = $value;
            return "$field <> ?";
        }
        if (in_array($type, ['in','notIn','arrayAnyOf'], true) && is_array($value) && $value) {
            foreach ($value as $item) {
                if (!is_string($item)) {
                    throw new BadRequest('Valore filtro non supportato.');
                }
                $params[] = $item;
            }
            if ($type === 'arrayAnyOf') {
                return "EXISTS (SELECT 1 FROM array_value av WHERE av.entity_type='Appuntamento' AND av.attribute='tipo' AND av.entity_id=a.id AND av.value IN (" .
    implode(',', array_fill(0, count($value), '?')) . '))';
            }
            return $field . ($type === 'in' ? ' IN (' : ' NOT IN (') . implode(',', array_fill(0, count($value), '?')) . ')';
        }

        $day = $asOf->setTime(0, 0);
        $month = $day->modify('first day of this month');
        $quarter = $month->modify('-' . (((int) $month->format('n') - 1) % 3) . ' months');
        [$start, $end] = match ($type) {
            'currentMonth' => [$month, $month->modify('+1 month')],
            'lastMonth' => [$month->modify('-1 month'), $month],
            'lastQuarter' => [$quarter->modify('-3 months'), $quarter],
            'currentYear' => [$day->modify('first day of January'), $day->modify('first day of January next year')],
            'lastXDays' => is_numeric($value) && (int) $value > 0 && (int) $value < 367
                ? [$day->modify('-' . ((int) $value - 1) . ' days'), $day->modify('+1 day')]
                : throw new BadRequest('Intervallo giorni non supportato.'),
            default => throw new BadRequest('Operatore filtro appuntamenti non supportato.'),
        };
        $params[] = $start->format('Y-m-d H:i:s');
        $params[] = $end->format('Y-m-d H:i:s');
        return "($field >= ? AND $field < ?)";
    }

    private function runtimeCondition(string $field, mixed $value, array &$params): string
    {
        if ($field === 'dateStart') {
            if (!is_array($value) || count($value) !== 2 || !array_is_list($value)) {
                throw new BadRequest('Intervallo date non valido.');
            }
            $zone = new DateTimeZone('Europe/Rome');
            $from = is_string($value[0]) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value[0], $zone) : false;
            $end = is_string($value[1]) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value[1], $zone) : false;
            if (!$from || !$end || $from->format('Y-m-d') !== $value[0] || $end->format('Y-m-d') !== $value[1] || $from > $end) {
                throw new BadRequest('Intervallo date non valido.');
            }
            $utc = new DateTimeZone('UTC');
            $params[] = $from->setTimezone($utc)->format('Y-m-d H:i:s');
            $params[] = $end->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
            return '(a.date_start >= ? AND a.date_start < ?)';
        }

        $fields = [
            'productBrand'=>'a.product_brand_id','productCategory'=>'a.product_category_id',
            'fornitorePartner'=>'a.fornitore_partner_id','cAP.area'=>'cap.area_id','callCenter'=>'a.call_center',
        ];
        $values = is_array($value) ? $value : [$value];
        if (!$values || count($values) > 50 || count(array_filter($values, 'is_string')) !== count($values)) {
            throw new BadRequest('Valori filtro non validi.');
        }
        array_push($params, ...$values);
        $slots = implode(',', array_fill(0, count($values), '?'));
        if (isset($fields[$field])) {
            return $fields[$field] . " IN ($slots)";
        }
        if ($field === 'teams' || $field === 'assignedUsers') {
            [$table,$column] = $field === 'teams' ? ['entity_team','team_id'] : ['entity_user','user_id'];
            return "EXISTS (SELECT 1 FROM $table f WHERE f.entity_id=a.id AND f.entity_type='Appuntamento' AND f.deleted=0 AND f.$column IN ($slots))";
        }
        throw new BadRequest('Campo filtro non supportato.');
    }
}
