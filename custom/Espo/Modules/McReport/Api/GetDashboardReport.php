<?php
declare(strict_types=1);

namespace Espo\Modules\McReport\Api;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Entities\User;
use Espo\Modules\McReport\Services\ContractListReport;
use Espo\Modules\McReport\Services\ContractMonthlyGrid;
use Espo\Modules\McReport\Services\OperationalLists;
use Espo\Modules\McReport\Services\OperationalMonthlyGrids;
use Espo\ORM\EntityManager;
use Espo\Modules\McReport\Services\ActivityReportGrids;
use Espo\Modules\McReport\Services\BusinessReportGrids;
use Espo\Modules\McReport\Services\LeadCountGrids;
use Espo\Modules\McReport\Services\OpportunityGrids;
use Espo\Modules\McReport\Services\AppointmentCountGrids;

final class GetDashboardReport implements Action
{
    private const CONTRACT_LISTS = ['6a21254a2f9c6f493', '6a2399c3de62bb193', '6a35c5aea66d7158d'];
    private const CONTRACT_GRIDS = ['6a23a14cc96e303fc', '6a30e32ad4d071972', '6a30e4311cadd4e79',
        '6a30e91ae164af916', '6a30e947d8d3077de'];

    private const APPOINTMENT_GRIDS = ['681466b6b58920e7d', '6aacdf49afdb09d74', '6810754584c85d9aa', '682071e85183dbc46', '683586617d80ce50f', '68400ae5470668086', '6842b7581f7147624', '68720cb597d966bec', '68c2566323a310e7a', '694882520772f0900', '694d91bbdc691169e', '6a1d79631fd7fe887', '6a1d79632876db1b0', '6a1d79632f3bd219e', '6a1d796332a147fc5', '6a1d7963367ac3d42', '6a1d796339ebaee98', '6a1d79633d3694d95', '681467301efbcb79d', '68146aee799b552e1', '68146d87c36abb76f', '682077c81d34bae16', '6842af1b3934e4627', '6842af35a4d77b41b', '6842af5ff31229628', '6842af7608bfd8a7e', '6874d3d94ea177d0f', '6874d4552fd76edd6', '6969190d76e37f0de', '6a1d425dda479e6a5', '6a1d425de39a017ef', '6a1d425de7b4a861a', '6a1d425deba437621', '6a1d425defc8986d1', '6a1d425e002336542', '6a1d425e045ddf903', '6a1d425e0862e7e50', '6a1d79632bbd11335'];

    private const OPPORTUNITY_GRIDS = ['004', '007', '009', '682af6a7a4aaf3f01', '683fffe389f70f355', '6840004d7f9078d69', '686cbfda36429cb56', '6922e03feb21640a9', '6931aede5d5373292', '697b355df36112904', '6991aed4256ed0aee', '6992d39a883a1d24a', '6996fa59d568f6720', '006', '6826f7a35f1c15722', '685ced19a481cba6f', '68c257c20b65e9ade', '69280388f3ed6f65c', '6980ce0206fa934d2', '681da98ab4674a98d', '68bfc0e02468aa56b', '6931a3b409170571b', '6931a3d0c302c480a', '6931ab15a6c0d1aeb', '6931aca595388546c', '69690fd968dde0eae', '696910b8d4f015601', '6980c60cc57785bb7', '6980c6a8a7327a9dd', '6991aeb9a6768fddf', '6996fb0bf2236c6d3', '69a485a5a639a15ab'];

    private const LEAD_GRIDS = ['005', '008', '010'];

    public function __construct(private User $user, private EntityManager $entityManager,
        private ContractListReport $contractList, private ContractMonthlyGrid $contractGrid,
        private OperationalLists $operationalLists, private OperationalMonthlyGrids $operationalGrids, private AppointmentCountGrids $appointments, private OpportunityGrids $opportunityGrids, private LeadCountGrids $leads, private BusinessReportGrids $business, private ActivityReportGrids $activities) {}

    public function supports(string $id): bool
    {
        return $this->operationalLists->supports($id) || $this->operationalGrids->supports($id) ||
            in_array($id, self::CONTRACT_LISTS, true) || in_array($id, self::CONTRACT_GRIDS, true) || in_array($id, self::APPOINTMENT_GRIDS, true) || in_array($id, self::OPPORTUNITY_GRIDS, true) || in_array($id, self::LEAD_GRIDS, true) || $this->business->supports($id) || in_array($id, ['001', '003'], true);
    }

    public function process(Request $request): Response
    {
        if (!$this->user->isAdmin()) {
            throw new Forbidden();
        }
        $id = $request->getRouteParam('id') ?? '';
        if (!$this->supports($id)) {
            throw new NotFound();
        }
        $definition = $this->entityManager->getEntityById('McReportDefinition', $id);
        if (!$definition || $definition->get('sourceDeleted')) {
            throw new NotFound();
        }
        $filters = [];
        if ($request->getQueryParam('filters') !== null) {
            try {
                $filters = json_decode($request->getQueryParam('filters'), true, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new \Espo\Core\Exceptions\BadRequest('Filtri non validi.');
            }
            if ((!in_array($id, ['6aacdf49afdb09d74', '002', '003', '007', '009', '6aae2f4845a2e2223'], true) && !$this->business->supports($id)) || !is_array($filters) || ($filters && array_is_list($filters))) {
                throw new \Espo\Core\Exceptions\BadRequest('Filtri non validi per questo report.');
            }
        }
        $range = [null, null];
        if ($filters && in_array($id, ['007','009'], true)) {
            $range = $filters['closeDate'] ?? null;
            if (count($filters) !== 1 || !is_array($range) || !array_is_list($range) || count($range) !== 2 ||
                count(array_filter($range, 'is_string')) !== 2) {
                throw new \Espo\Core\Exceptions\BadRequest('Intervallo di chiusura non valido.');
            }
        }
        $asOf = new DateTimeImmutable('now', new DateTimeZone('Europe/Rome'));
        $result = match (true) {
            $this->operationalLists->supports($id) => $this->operationalLists->run($id, $this->user, $asOf, $filters),
            $this->operationalGrids->supports($id) => $this->operationalGrids->run($id, $this->user, $asOf),
            in_array($id, self::CONTRACT_LISTS, true) => $this->contractList->run($id, $this->user, $asOf),
            in_array($id, self::APPOINTMENT_GRIDS, true) => $this->appointments->run($id, $this->user, $asOf, $filters),
            in_array($id, self::OPPORTUNITY_GRIDS, true) => $this->opportunityGrids->run($id, $this->user, $asOf, $range[0], $range[1]),
            in_array($id, self::LEAD_GRIDS, true) => $this->leads->run($id, $this->user),
            $this->business->supports($id) => $this->business->run($id, $this->user, $asOf, $filters),
            in_array($id, ['001','003'], true) => $this->activities->run($id, $this->user, $asOf, $filters),
            default => $this->contractGrid->run($id, $this->user, $asOf),
        };
        $ids = [];
        $collect = static function (array $node) use (&$collect, &$ids): void {
            foreach ($node as $key => $child) {
                if (!is_array($child)) continue;
                if (preg_match('/^[a-z0-9]{17,24}$/D', (string)$key)) $ids[(string)$key] = true;
                $collect($child);
            }
        };
        $collect($result['data'] ?? []);
        $labels = [];
        foreach (['ProductBrand','ProductCategory','Area','MacroArea','User','FornitorePartner'] as $scope) {
            if (!$ids) break;
            foreach ($this->entityManager->getRDBRepository($scope)->where(['id'=>array_keys($ids)])->find() as $row) {
                if ($row->get('name')) {
                    $labels[$row->getId()] = $row->get('name');
                    unset($ids[$row->getId()]);
                }
            }
        }
        $result['labels'] = $labels;
        return ResponseComposer::json(['name' => $definition->get('name'), 'entity' => $definition->get('targetType')] + $result);
    }
}
