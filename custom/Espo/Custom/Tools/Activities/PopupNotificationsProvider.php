<?php

namespace Espo\Custom\Tools\Activities;

use DateTime;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Log;
use Espo\Entities\User;
use Espo\Custom\Services\AppuntamentoPendingCallCreator;
use Espo\Custom\Tools\Appuntamento\PendingCallDateTime;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Reminder;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\Crm\Tools\Activities\PopupNotificationsProvider as BasePopupNotificationsProvider;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\Tools\PopupNotification\Item;
use Exception;
use Throwable;

class PopupNotificationsProvider extends BasePopupNotificationsProvider
{
    /**
     * Entità escluse dai popup promemoria.
     *
     * @var string[]
     */
    private const BLOCKED_POPUP_ENTITY_TYPES = [
        'Disponibilita',
        'Meeting',
    ];

    /**
     * @var array<string, string[]>
     */
    private const PLANNED_STATUS_BY_ENTITY_TYPE = [
        'Appuntamento' => ['Planned'],
        'Meeting' => ['Planned'],
        'Call' => ['Planned'],
        'Task' => ['Not Started', 'Started'],
    ];

    /** @var array<string, true>|null */
    private ?array $historicalAppointmentPopupExclusions = null;

    /** @return array<string, true> */
    private function historicalAppointmentPopupExclusions(): array
    {
        return $this->historicalAppointmentPopupExclusions ??=
            array_fill_keys(require __DIR__ . '/historical-appointment-popup-exclusions.php', true);
    }

    public function __construct(
        private Config $config,
        private EntityManager $entityManager,
        private Log $log,
        private AppuntamentoPendingCallCreator $callCreator,
    ) {
        parent::__construct($config, $entityManager);
    }

    /**
     * @return Item[]
     * @throws Exception
     */
    public function get(User $user): array
    {
        // Gli "Impegni" (Meeting) non devono generare popup:
        // appena scadono li esitiamo automaticamente come Svolti (Held).
        $this->autoCompleteDueMeetings($user);

        $items = [];

        try {
            $items = array_values(array_filter(
                parent::get($user),
                fn (Item $item): bool => $this->isItemVisible($item)
            ));
        } catch (Throwable $e) {
            // Non bloccare i promemoria custom se il provider core fallisce
            // (es. colonne assenti / job in errore).
            $this->log->error(
                'PopupNotificationsProvider parent::get failed: ' . $e->getMessage(),
                ['exception' => $e]
            );
        }

        $seenReminderIds = [];
        $seenEntityKeys = [];
        $seenCallSignatures = [];

        foreach ($items as $item) {
            $reminderId = $item->getId();

            if ($reminderId) {
                $seenReminderIds[$reminderId] = true;
            }

            $entityKey = $this->getItemEntityKey($item);

            if ($entityKey) {
                $seenEntityKeys[$entityKey] = true;
            }

            $this->rememberCallSignature($item, $seenCallSignatures);
        }

        foreach ($this->findPlannedReminderItems($user) as $item) {
            $reminderId = $item->getId();

            if ($reminderId && isset($seenReminderIds[$reminderId])) {
                continue;
            }

            $entityKey = $this->getItemEntityKey($item);

            if ($entityKey && isset($seenEntityKeys[$entityKey])) {
                continue;
            }

            if ($this->isDuplicateCallSignature($item, $seenCallSignatures)) {
                continue;
            }

            $items[] = $item;

            if ($reminderId) {
                $seenReminderIds[$reminderId] = true;
            }

            if ($entityKey) {
                $seenEntityKeys[$entityKey] = true;
            }

            $this->rememberCallSignature($item, $seenCallSignatures);
        }

        foreach ($this->findPastPlannedActivityEntityItems($user, $seenEntityKeys, $seenCallSignatures) as $item) {
            $items[] = $item;
        }

        usort($items, function (Item $a, Item $b): int {
            return $this->compareItems($a, $b);
        });

        return array_values(array_filter(
            $items,
            fn (Item $item): bool => $this->isItemVisible($item)
        ));
    }

    /**
     * @return Item[]
     */
    private function findPlannedReminderItems(User $user): array
    {
        $userId = $user->getId();
        $now = (new DateTime())->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);

        /** @var iterable<Reminder> $reminderCollection */
        $reminderCollection = $this->entityManager
            ->getRDBRepositoryByClass(Reminder::class)
            ->select([
                'id',
                'entityType',
                'entityId',
            ])
            ->where([
                'type' => Reminder::TYPE_POPUP,
                'userId' => $userId,
                'remindAt<=' => $now,
            ])
            ->find();

        $resultList = [];

        foreach ($reminderCollection as $reminder) {
            $item = $this->buildReminderItem($reminder, $userId);

            if ($item === null) {
                continue;
            }

            $resultList[] = $item;
        }

        return $resultList;
    }

    /**
     * @param array<string, bool> $seenEntityKeys
     * @return Item[]
     */
    private function findPastPlannedActivityEntityItems(
        User $user,
        array $seenEntityKeys,
        array &$seenCallSignatures
    ): array {
        $resultList = [];
        $now = (new DateTime())->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);

        foreach (self::PLANNED_STATUS_BY_ENTITY_TYPE as $entityType => $statusList) {
            try {
                $items = $this->findPastPlannedEntityItemsForType(
                    $user,
                    $entityType,
                    $statusList,
                    $now,
                    $seenEntityKeys,
                    $seenCallSignatures
                );
            } catch (Throwable $e) {
                $this->log->error('PopupNotificationsProvider past planned query failed for ' . $entityType, [
                    'exception' => $e,
                ]);

                continue;
            }

            foreach ($items as $item) {
                $resultList[] = $item;
            }
        }

        return $resultList;
    }

    /**
     * @param string[] $statusList
     * @param array<string, bool> $seenEntityKeys
     * @return Item[]
     */
    private function findPastPlannedEntityItemsForType(
        User $user,
        string $entityType,
        array $statusList,
        string $now,
        array &$seenEntityKeys,
        array &$seenCallSignatures
    ): array {
        if (!$this->entityManager->hasRepository($entityType)) {
            return [];
        }

        $userId = $user->getId();
        $dateField = $entityType === Task::ENTITY_TYPE ? 'dateEnd' : 'dateStart';
        $popupCutoff = $entityType === 'Appuntamento'
            ? PendingCallDateTime::popupEligibilityCutoff()
            : $now;
        $resultList = [];

        if ($entityType === 'Appuntamento') {
            return $this->findPastPlannedAppuntamentoItems(
                $userId,
                $statusList,
                $popupCutoff,
                $seenEntityKeys,
                $seenCallSignatures
            );
        }

        // Meeting gestiti da autoCompleteDueMeetings(): niente popup.
        if ($entityType === Meeting::ENTITY_TYPE) {
            return [];
        }

        $collection = $this->entityManager
            ->getRDBRepository($entityType)
            ->select($this->getPastPlannedSelectFields($entityType, $dateField))
            ->where([
                'status' => $statusList,
                'assignedUserId' => $userId,
                $dateField . '<=' => $popupCutoff,
            ])
            ->order($dateField, 'DESC')
            ->limit(0, 50)
            ->find();

        foreach ($collection as $entity) {
            $item = $this->buildEntityItemIfNew($entity, $seenEntityKeys, $seenCallSignatures);

            if ($item !== null) {
                $resultList[] = $item;
            }
        }

        return $resultList;
    }

    private function autoCompleteDueMeetings(User $user): void
    {
        if (!$this->entityManager->hasRepository(Meeting::ENTITY_TYPE)) {
            return;
        }

        $userId = $user->getId();
        $now = (new DateTime())->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);

        try {
            $collection = $this->entityManager
                ->getRDBRepository(Meeting::ENTITY_TYPE)
                ->select(['id', 'status', 'dateStart', 'assignedUserId'])
                ->where([
                    'status' => ['Planned'],
                    'dateStart<=' => $now,
                    'assignedUserId' => $userId,
                ])
                ->order('dateStart', 'ASC')
                ->limit(0, 100)
                ->find();
        } catch (Throwable $e) {
            $this->log->error('PopupNotificationsProvider autoCompleteDueMeetings query failed: ' . $e->getMessage(), [
                'exception' => $e,
            ]);

            return;
        }

        foreach ($collection as $meeting) {
            try {
                if (!$this->userCanSeeActivity($meeting, $userId)) {
                    continue;
                }

                if ((string) $meeting->get('status') !== 'Planned') {
                    continue;
                }

                $meeting->set('status', 'Held');
                $this->entityManager->saveEntity($meeting, [
                    'silent' => true,
                ]);
            } catch (Throwable $e) {
                $this->log->error('PopupNotificationsProvider autoCompleteDueMeetings save failed: ' . $e->getMessage(), [
                    'meetingId' => $meeting->getId(),
                    'exception' => $e,
                ]);
            }
        }
    }

    /**
     * Appuntamento: non filtrare solo su assignedUserId (spesso vuoto con multi-assegnatari).
     * Carica i Pianificato scaduti e filtra in PHP con userCanSeeActivity.
     *
     * @param string[] $statusList
     * @param array<string, bool> $seenEntityKeys
     * @return Item[]
     */
    private function findPastPlannedAppuntamentoItems(
        string $userId,
        array $statusList,
        string $popupCutoff,
        array &$seenEntityKeys,
        array &$seenCallSignatures
    ): array {
        $resultList = [];
        $candidateIds = [];

        $byAssigned = $this->entityManager
            ->getRDBRepository('Appuntamento')
            ->select(['id'])
            ->where([
                'status' => $statusList,
                'assignedUserId' => $userId,
                'dateStart<=' => $popupCutoff,
                'id!=' => array_keys($this->historicalAppointmentPopupExclusions()),
            ])
            ->order('dateStart', 'DESC')
            ->limit(0, 80)
            ->find();

        foreach ($byAssigned as $row) {
            $candidateIds[(string) $row->getId()] = true;
        }

        foreach ($this->findAppuntamentoIdsForUserViaEntityUser($userId, $statusList, $popupCutoff) as $id) {
            $candidateIds[$id] = true;
        }

        // Fallback: ultimi Pianificato scaduti, filtro visibilità in PHP
        if ($candidateIds === []) {
            $recent = $this->entityManager
                ->getRDBRepository('Appuntamento')
                ->select(['id'])
                ->where([
                    'status' => $statusList,
                    'dateStart<=' => $popupCutoff,
                    'id!=' => array_keys($this->historicalAppointmentPopupExclusions()),
                ])
                ->order('dateStart', 'DESC')
                ->limit(0, 80)
                ->find();

            foreach ($recent as $row) {
                $candidateIds[(string) $row->getId()] = true;
            }
        }

        foreach (array_keys($candidateIds) as $appuntamentoId) {
            $entity = $this->entityManager->getEntityById('Appuntamento', $appuntamentoId);

            if (!$entity || !$this->userCanSeeActivity($entity, $userId)) {
                continue;
            }

            $item = $this->buildEntityItemIfNew($entity, $seenEntityKeys, $seenCallSignatures);

            if ($item !== null) {
                $resultList[] = $item;
            }
        }

        return $resultList;
    }

    /**
     * @param string[] $statusList
     * @return list<string>
     */
    private function findAppuntamentoIdsForUserViaEntityUser(
        string $userId,
        array $statusList,
        string $popupCutoff
    ): array {
        try {
            $pdo = $this->entityManager->getPDO();
            $statusPlaceholders = implode(',', array_fill(0, count($statusList), '?'));
            $excluded = array_keys($this->historicalAppointmentPopupExclusions());
            $excludedPlaceholders = implode(',', array_fill(0, count($excluded), '?'));
            $sql = "SELECT a.id
                FROM appuntamento a
                INNER JOIN entity_user eu
                    ON eu.entity_id = a.id
                    AND eu.entity_type = 'Appuntamento'
                    AND eu.deleted = 0
                    AND eu.user_id = ?
                WHERE a.deleted = 0
                  AND a.status IN ({$statusPlaceholders})
                  AND a.date_start <= ?
                  AND a.id NOT IN ({$excludedPlaceholders})
                ORDER BY a.date_start DESC
                LIMIT 80";

            $params = array_merge([$userId], $statusList, [$popupCutoff], $excluded);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $ids = [];

            while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                if (!empty($row['id'])) {
                    $ids[] = (string) $row['id'];
                }
            }

            return $ids;
        } catch (Throwable $e) {
            $this->log->error(
                'PopupNotificationsProvider entity_user lookup failed: ' . $e->getMessage(),
                ['exception' => $e]
            );

            return [];
        }
    }

    private function buildReminderItem(Reminder $reminder, string $userId): ?Item
    {
        $reminderId = $reminder->getId();
        $entityType = $reminder->getTargetEntityType();
        $entityId = $reminder->getTargetEntityId();

        if (!$entityId || !$entityType) {
            return null;
        }

        if (in_array($entityType, self::BLOCKED_POPUP_ENTITY_TYPES, true)) {
            return null;
        }

        $entity = $this->entityManager->getEntityById($entityType, $entityId);

        if (!$entity || !$this->isPlannedActivity($entity) || !$this->userCanSeeActivity($entity, $userId)) {
            return null;
        }

        if (!$this->isPopupEligible($entity)) {
            return null;
        }

        if (!$this->isCallPopupVisible($entity)) {
            return null;
        }

        if (
            $entity instanceof CoreEntity &&
            $entity->hasLinkMultipleField('users') &&
            $entity->hasAttribute('usersColumns')
        ) {
            $status = $entity->getLinkMultipleColumn('users', 'status', $userId);

            if ($status === Meeting::ATTENDEE_STATUS_DECLINED) {
                return null;
            }
        }

        return new Item($reminderId, $this->buildActivityData($entity));
    }

    /**
     * @param array<string, bool> $seenEntityKeys
     */
    private function buildEntityItemIfNew(
        Entity $entity,
        array &$seenEntityKeys,
        array &$seenCallSignatures
    ): ?Item {
        $entityKey = $this->getEntityKey($entity->getEntityType(), $entity->getId());

        if (!$entityKey || isset($seenEntityKeys[$entityKey])) {
            return null;
        }

        if (!$this->isPlannedActivity($entity)) {
            return null;
        }

        if (!$this->isPopupEligible($entity)) {
            return null;
        }

        if (!$this->isCallPopupVisible($entity)) {
            return null;
        }

        $signature = $this->getCallSignatureForEntity($entity);

        if ($signature && isset($seenCallSignatures[$signature])) {
            return null;
        }

        $seenEntityKeys[$entityKey] = true;

        if ($signature) {
            $seenCallSignatures[$signature] = true;
        }

        return new Item(
            $this->buildPastPlannedItemId($entity->getEntityType(), $entity->getId()),
            $this->buildActivityData($entity)
        );
    }

    private function buildPastPlannedItemId(string $entityType, string $entityId): string
    {
        return 'past-' . $entityType . '-' . $entityId;
    }

    private function buildActivityData(Entity $entity): object
    {
        $entityType = $entity->getEntityType();
        $dateField = $entityType === Task::ENTITY_TYPE ? 'dateEnd' : 'dateStart';

        return (object) [
            'id' => $entity->getId(),
            'entityType' => $entityType,
            'name' => $entity->get(Field::NAME),
            'dateField' => $dateField,
            'attributes' => (object) [
                $dateField => $entity->get($dateField),
                $dateField . 'Date' => $entity->get($dateField . 'Date'),
            ],
        ];
    }

    private function isPlannedActivity(Entity $entity): bool
    {
        $entityType = $entity->getEntityType();
        $statusList = self::PLANNED_STATUS_BY_ENTITY_TYPE[$entityType] ?? null;

        if ($statusList === null) {
            return false;
        }

        return in_array($entity->get('status'), $statusList, true);
    }

    private function isCallPopupVisible(Entity $entity): bool
    {
        if ($entity->getEntityType() !== 'Call') {
            return true;
        }

        return $this->callCreator->shouldShowAutoPendingCallInPopup($entity);
    }

    private function isPopupEligible(Entity $entity): bool
    {
        $entityType = $entity->getEntityType();

        if ($entityType !== 'Appuntamento') {
            return true;
        }

        // Completed outcomes must never reappear through stale core reminders.
        if (!$this->isPlannedActivity($entity) || $entity->get('esito')) {
            return false;
        }

        if (isset($this->historicalAppointmentPopupExclusions()[$entity->getId()])) {
            return false;
        }

        $dateStart = $entity->get('dateStart');

        if (!$dateStart) {
            return false;
        }

        return $dateStart <= PendingCallDateTime::popupEligibilityCutoff();
    }

    /** The task's current deadline takes precedence over a stale reminder timestamp. */
    private function isTaskReminderDue(Entity $task, Item $item): bool
    {
        $due = $task->get('dateEnd');
        if (!$due && $task->get('dateEndDate')) {
            $due = (new \DateTimeImmutable($task->get('dateEndDate').' 09:00:00', new \DateTimeZone('Europe/Rome')))
                ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        if (!$due) return false;
        $seconds = 0;
        if (!str_starts_with($item->getId(), 'past-')) {
            $reminder = $this->entityManager->getEntityById('Reminder', $item->getId());
            if ($reminder && $reminder->get('entityType') === 'Task' && $reminder->get('entityId') === $task->getId()) {
                $seconds = max(0, (int) $reminder->get('seconds'));
            }
        }
        $eligibleAt = (new \DateTimeImmutable($due, new \DateTimeZone('UTC')))->modify('-'.$seconds.' seconds');
        return $eligibleAt->getTimestamp() <= time();
    }

    private function isItemVisible(Item $item): bool
    {
        $data = $item->getData();

        if (!is_object($data)) {
            return true;
        }

        $entityType = $data->entityType ?? null;
        $entityId = $data->id ?? null;

        if ($entityType && in_array($entityType, self::BLOCKED_POPUP_ENTITY_TYPES, true)) {
            return false;
        }

        if ($entityType === 'Appuntamento') {
            if (!$entityId) return false;
            $entity = $this->entityManager->getEntityById('Appuntamento', $entityId);
            return $entity && $this->isPopupEligible($entity);
        }

        // Core reminders can still include Deferred tasks. Apply the same status
        // policy as overdue/custom reminders before returning the popup queue.
        if ($entityType === 'Task' && $entityId) {
            $entity = $this->entityManager->getEntityById('Task', $entityId);
            return $entity && $this->isPlannedActivity($entity) && $this->isTaskReminderDue($entity, $item);
        }

        if ($entityType === 'Call' && $entityId) {
            $entity = $this->entityManager->getEntityById('Call', $entityId);

            if (!$entity) {
                return false;
            }

            return $this->isCallPopupVisible($entity);
        }

        return $this->isItemPopupEligible($item);
    }

    /**
     * @param array<string, bool> $seenCallSignatures
     */
    private function rememberCallSignature(Item $item, array &$seenCallSignatures): void
    {
        $signature = $this->getCallSignatureForItem($item);

        if ($signature) {
            $seenCallSignatures[$signature] = true;
        }
    }

    /**
     * @param array<string, bool> $seenCallSignatures
     */
    private function isDuplicateCallSignature(Item $item, array $seenCallSignatures): bool
    {
        $signature = $this->getCallSignatureForItem($item);

        return $signature !== null && isset($seenCallSignatures[$signature]);
    }

    private function getCallSignatureForItem(Item $item): ?string
    {
        $data = $item->getData();

        if (!is_object($data) || ($data->entityType ?? null) !== 'Call' || !($data->id ?? null)) {
            return null;
        }

        $entity = $this->entityManager->getEntityById('Call', (string) $data->id);

        return $entity ? $this->getCallSignatureForEntity($entity) : null;
    }

    private function getCallSignatureForEntity(Entity $entity): ?string
    {
        if ($entity->getEntityType() !== 'Call') {
            return null;
        }

        if (!$this->callCreator->isAutoManagedRichiamoCall($entity)) {
            return null;
        }

        return $this->callCreator->buildCallAppointmentSignature($entity);
    }

    private function isItemPopupEligible(Item $item): bool
    {
        $data = $item->getData();

        if (!is_object($data) || ($data->entityType ?? null) !== 'Appuntamento') {
            return true;
        }

        if (isset($this->historicalAppointmentPopupExclusions()[$data->id ?? ''])) {
            return false;
        }

        $dateStart = $data->attributes->dateStart ?? null;

        if (!$dateStart) {
            return false;
        }

        return $dateStart <= PendingCallDateTime::popupEligibilityCutoff();
    }

    private function userCanSeeActivity(Entity $entity, string $userId): bool
    {
        if ($entity->get('assignedUserId') === $userId) {
            return true;
        }

        foreach (['assignedUsers', 'collaborators', 'users'] as $link) {
            if (!$entity->hasRelation($link)) {
                continue;
            }

            $ids = $entity->getLinkMultipleIdList($link);

            if (in_array($userId, $ids, true)) {
                return true;
            }
        }

        return false;
    }

    private function getItemEntityKey(Item $item): ?string
    {
        $data = $item->getData();
        $entityType = $data->entityType ?? null;
        $entityId = $data->id ?? null;

        if (!$entityType || !$entityId) {
            return null;
        }

        return $this->getEntityKey($entityType, $entityId);
    }

    private function getEntityKey(string $entityType, string $entityId): string
    {
        return $entityType . ':' . $entityId;
    }

    private function getItemSortDate(Item $item): string
    {
        $data = $item->getData();
        $dateField = $data->dateField ?? 'dateStart';
        $attributes = $data->attributes ?? null;

        if (!$attributes) {
            return '';
        }

        return $attributes->{$dateField} ?? $attributes->dateStart ?? '';
    }

    private function compareItems(Item $a, Item $b): int
    {
        // Prima la scadenza più vecchia: la UI presenta un solo promemoria alla volta.
        $dateCompare = $this->getItemSortTimestamp($a) <=> $this->getItemSortTimestamp($b);

        if ($dateCompare !== 0) {
            return $dateCompare;
        }

        return ($this->getItemEntityKey($a) ?? '') <=> ($this->getItemEntityKey($b) ?? '');
    }

    private function getItemSortTimestamp(Item $item): int
    {
        $data = $item->getData();
        $entityType = $data->entityType ?? null;

        if ($entityType === 'Call') {
            $name = (string) ($data->name ?? '');
            $timestamp = $this->parseItalianDateTimeFromCallName($name);

            if ($timestamp !== null) {
                return $timestamp;
            }
        }

        $date = $this->getItemSortDate($item);

        if ($date === '') {
            return 0;
        }

        try {
            return (new DateTime($date))->getTimestamp();
        } catch (\Throwable) {
            return 0;
        }
    }

    private function parseItalianDateTimeFromCallName(string $name): ?int
    {
        if (!preg_match('/^(\d{2}\/\d{2}\/\d{4})\s+(\d{2}:\d{2})/', $name, $matches)) {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat(
            'd/m/Y H:i',
            $matches[1] . ' ' . $matches[2],
            new \DateTimeZone('Europe/Rome')
        );

        if (!$parsed) {
            return null;
        }

        return $parsed->getTimestamp();
    }

    /**
     * @return string[]
     */
    private function getPastPlannedSelectFields(string $entityType, string $dateField): array
    {
        $select = [
            Field::ID,
            Field::NAME,
            'status',
            'assignedUserId',
        ];

        $defs = $this->entityManager->getDefs()->getEntity($entityType);

        if ($defs->hasAttribute($dateField)) {
            $select[] = $dateField;
        }

        $dateOnlyField = $dateField . 'Date';

        if ($defs->hasAttribute($dateOnlyField)) {
            $select[] = $dateOnlyField;
        }

        return $select;
    }
}
