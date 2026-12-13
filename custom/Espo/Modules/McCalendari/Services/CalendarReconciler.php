<?php
declare(strict_types=1);

namespace Espo\Modules\McCalendari\Services;

use Espo\ORM\EntityManager;
use RuntimeException;

final class CalendarReconciler
{
    public function __construct(
        private EntityManager $entityManager,
        private CalendarEventReader $events,
        private EventReferenceResolver $references,
    ) {}

    public function apply(string $provider, string $calendarId, string $ownerId, array $event,string $type="Meeting"): string
    {
        if(!in_array($type,['Meeting','Appuntamento'],true))throw new RuntimeException('Invalid calendar entity');
        $data = $this->events->normalize($provider, $event, true);
        $sourceId = substr(hash('sha256', "mc:sync:" . $provider . ':' . $calendarId . ':' . $data['remoteId']), 0, 24);

        return $this->entityManager->getTransactionManager()->run(function () use ($provider, $calendarId, $ownerId, $data, $sourceId, $type): string {
            $owner = $this->entityManager->getRDBRepository('User')->where(['id' => $ownerId])->forUpdate()->findOne();
            if (!$owner || !$owner->get('isActive')) {
                throw new RuntimeException('Calendar owner unavailable.');
            }

            $link = $this->entityManager->getRDBRepository('McCalendarReference')
                ->where(['provider' => $provider, 'sourceId' => $sourceId])->forUpdate()->findOne();
            $identity = $this->references->resolve($provider, $calendarId, $data['remoteId']);
            if ($identity['status'] === 'ambiguous' || ($link && $identity['status'] === 'linked' &&
                ($identity['entityType'] !== $type || $identity['entityId'] !== $link->get('entityId')))) {
                return 'ambiguousRequiresReview';
            }
            if ($link && ($link->get('calendarId') !== $calendarId || $link->get('remoteEventId') !== $data['remoteId'] ||
                $link->get('sourceDeleted') || $link->get('entityType') !== $type)) {
                return 'existingReference';
            }
            if (!$link && $identity['status'] !== 'unknown') {
                return 'existingReference';
            }
            if (!$link && $data['removed']) {
                return 'unknownCancellation';
            }

            $meeting = $link ? $this->entityManager->getRDBRepository($type)
                ->where(['id' => $link->get('entityId')])->forUpdate()->findOne() : $this->entityManager->getNewEntity($type);
            if ($meeting && !$data['removed']) $this->ensureCalendarOwner($meeting, $ownerId);
            if (!$meeting || ($link && ($link->get('userId') !== $ownerId ||
                !$this->matchesSyncBaseline($meeting, $link->get('syncFingerprint'))))) {
                return 'localChangeRequiresReview';
            }
            if ($link && $data['removed'] && $link->get('remoteDeleted')) {
                return 'unchanged';
            }

            if ($data['removed']) {
                $meeting->set('status', 'Not Held');
                $result = 'cancelled';
            } else {
                $dates = $data['allDay'] ? [
                    'dateStart' => null, 'dateEnd' => null,
                    'dateStartDate' => $data['dateStart'],
                    'dateEndDate' => (new \DateTimeImmutable($data['dateEnd'], new \DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d'),
                ] : [
                    'dateStart' => $data['dateStart'], 'dateEnd' => $data['dateEnd'],
                    'dateStartDate' => null, 'dateEndDate' => null,
                ];
                $sameTime = $data['allDay']
                    ? ['dateStartDate' => $dates['dateStartDate'], 'dateEndDate' => $dates['dateEndDate']]
                    : ['dateStart' => $dates['dateStart'], 'dateEnd' => $dates['dateEnd']];
                // Simultaneous events are valid. Reuse an unambiguous exact private
                // copy when another connected calendar exposes the same event.
                if (!$link && $type === 'Meeting') {
                    $matches = $this->entityManager->getRDBRepository($type)->where($sameTime + [
                        'assignedUserId' => $ownerId, 'name' => $data['name'], 'privato' => true,
                    ])->find();
                    $copies = [];
                    foreach ($matches as $copy) $copies[] = $copy;
                    if (count($copies) > 1) return 'ambiguousRequiresReview';
                    if (count($copies) === 1) $meeting = $copies[0];
                }
                $attributes = $dates + [
                    'assignedUserId' => $ownerId, 'name' => $data['name'], 'privato' => true,
                    'status' => $meeting->get('status') === 'Held' ? 'Held' : 'Planned',
                    'isAllDay' => $data['allDay'],
                ];
                if($type==='Appuntamento'){
                    unset($attributes['privato']);$attributes['name']=$data['name'];
                    if ($meeting->isNew()) $attributes['syncConGoogle']=true;
                }
                $comparison = $attributes;
                if ($data['allDay']) {
                    // EspoCRM derives UTC boundaries from the inclusive dates.
                    unset($comparison['dateStart'], $comparison['dateEnd']);
                }
                $unchanged = (bool) $link;
                foreach ($comparison as $field => $value) {
                    if ($meeting->get($field) !== $value) {
                        $unchanged = false;
                        break;
                    }
                }
                if ($unchanged) {
                    $current=$this->fingerprint($meeting);
                    if ($link->get('syncFingerprint')!==$current) {
                        $link->set('syncFingerprint',$current);
                        $this->entityManager->saveEntity($link,['skipHooks'=>true,'silent'=>true]);
                    }
                    return 'unchanged';
                }
                $meeting->set($attributes);
                $result = $link ? 'updated' : 'created';
            }

            $options = ['skipHooks' => true, 'silent' => true];
            $this->entityManager->saveEntity($meeting, $options);
            $this->ensureCalendarOwner($meeting, $ownerId);
            if (!$link) {
                $link = $this->entityManager->getNewEntity('McCalendarReference');
                $link->set([
                    'provider' => $provider, 'sourceId' => $sourceId, 'calendarId' => $calendarId,
                    'entityType' => $type, 'entityId' => $meeting->getId(), 'userId' => $ownerId,
                    'remoteEventId' => $data['remoteId'], 'remoteEventKey' => hash('sha256', $data['remoteId']),
                    'sourceDeleted' => false, 'originatesInCrm' => 0,
                ]);
            }
            $link->set(['remoteDeleted' => (int) $data['removed'], 'syncFingerprint' => $this->fingerprint($meeting)]);
            $this->entityManager->saveEntity($link, $options);
            return $result;
        });
    }

    /** Local calendar participation only; no provider RSVP or messages. */
    private function ensureCalendarOwner(object $meeting, string $ownerId): void
    {
        if ($meeting->getEntityType() !== 'Meeting' || !$meeting->get('id') ||
            !$meeting->get('privato') || $meeting->get('assignedUserId') !== $ownerId ||
            $meeting->get('status') === 'Not Held') return;
        $relation = $this->entityManager->getRDBRepository('Meeting')->getRelation($meeting, 'users');
        if (!$relation->isRelatedById($ownerId)) {
            $relation->relateById($ownerId, ['status'=>'None'], ['skipHooks'=>true]);
        }
    }

    private function fingerprint(object $meeting): string
    {
        $copy=clone $meeting;
        if ($copy->get('dateStartDate') || $copy->get('dateEndDate')) $copy->set(['dateStart'=>null,'dateEnd'=>null]);
        return $this->legacyFingerprint($copy);
    }

    private function matchesSyncBaseline(object $meeting, ?string $stored): bool
    {
        if (!$stored) return false;
        $variants=[$meeting];
        if ($meeting->get('status')==='Held') { $copy=clone $meeting; $copy->set('status','Planned'); $variants[]=$copy; }
        foreach($variants as $candidate) if ($this->fingerprint($candidate)===$stored || $this->legacyFingerprint($candidate)===$stored) return true;
        return false;
    }

    private function legacyFingerprint(object $meeting): string
    {
        $fields = ['assignedUserId', 'name', 'privato', 'dateStart', 'dateEnd', 'status'];
        if($meeting->getEntityType()==='Appuntamento')unset($fields[2]);
        if ($meeting->get('dateStartDate') || $meeting->get('dateEndDate')) {
            array_push($fields, 'dateStartDate', 'dateEndDate');
        }
        return hash('sha256', json_encode(array_map($meeting->get(...), $fields), JSON_THROW_ON_ERROR));
    }

    public function applyMonitored(array $route, string $calendarId, array $legacyIds, array $event, CalendarAccessToken $tokens): string
    {
        $owner = $route['owner'];
        $id = $event['id'];
        $targets = [];
        foreach ($legacyIds as $legacyId) {
            $match = $this->references->resolve('outlook', $legacyId, $id);
            if ($match['status'] === 'unknown') continue;
            if ($match['status'] !== 'linked' || $match['entityType'] !== 'Meeting') return 'legacyRequiresReview';
            $targets[$match['entityId']] = true;
        }
        if (count($targets) > 1) return 'ambiguousRequiresReview';
        if ($targets) {
            $target = (string) array_key_first($targets);
            $source = substr(hash('sha256', 'mc:sync:outlook:' . $calendarId . ':' . $id), 0, 24);
            $repo = $this->entityManager->getRDBRepository('McCalendarReference');
            $existing = $repo->where(['provider'=>'outlook', 'sourceId'=>$source])->findOne();
            if ($existing && $existing->get('entityId') !== $target) return 'ambiguousRequiresReview';
            if (!$existing) {
                $data = $this->events->normalize('outlook', $event, true);
                $meeting = $this->entityManager->getEntityById('Meeting', $target);
                if (!$meeting || $meeting->get('assignedUserId') !== $owner || !$meeting->get('privato') ||
                    $meeting->get('status') !== 'Planned' || $data['removed'] || $data['allDay'] ||
                    $meeting->get('dateStart') !== $data['dateStart'] || $meeting->get('dateEnd') !== $data['dateEnd'] ||
                    $this->references->resolve('outlook', $calendarId, $id)['status'] !== 'unknown') {
                    return 'legacyRequiresReview';
                }
                $link = $repo->getNew();
                $link->set([
                    'provider'=>'outlook', 'sourceId'=>$source, 'calendarId'=>$calendarId, 'entityType'=>'Meeting',
                    'entityId'=>$target, 'userId'=>$owner, 'remoteEventId'=>$id, 'remoteEventKey'=>hash('sha256',$id),
                    'sourceDeleted'=>false, 'remoteDeleted'=>0, 'originatesInCrm'=>0,
                    'syncFingerprint'=>$this->fingerprint($meeting),
                ]);
                $this->entityManager->saveEntity($link, ['skipHooks'=>true, 'silent'=>true]);
                return 'legacyLinked';
            }
        }
        $result = $this->apply('outlook', $calendarId, $owner, $event);
        return $result === 'localChangeRequiresReview'
            ? $this->updateLinkedTime($route, $calendarId, $event, $tokens)
            : $result;
    }

    private function updateLinkedTime(array $route, string $calendarId, array $event, CalendarAccessToken $tokens): string
    {
        $review = 'localChangeRequiresReview';
        if ($route['provider'] !== 'outlook' || $route['direction'] !== 'in' ||
            ($route['updateLinked'] ?? false) !== true ||
            $calendarId !== substr(hash('sha256', 'mc-calendar:outlook:' . $route['calendar']), 0, 24)) {
            return $review;
        }
        $data = $this->events->normalize('outlook', $event, true);
        if ($data['removed'] || $data['allDay']) return $review;
        $id = $data['remoteId'];
        $match = $this->references->resolve('outlook', $calendarId, $id);
        if ($match['status'] !== 'linked' || $match['entityType'] !== 'Meeting') return $review;
        $link = $this->entityManager->getRDBRepository('McCalendarReference')->where([
            'sourceId' => substr(hash('sha256', 'mc:sync:outlook:' . $calendarId . ':' . $id), 0, 24),
            'provider' => 'outlook', 'userId' => $route['owner'], 'entityType' => 'Meeting',
            'entityId' => $match['entityId'], 'remoteDeleted' => 0, 'sourceDeleted' => false,
        ])->findOne();
        $meeting = $this->entityManager->getEntityById('Meeting', $match['entityId']);
        if (!$link || !$meeting || $link->get('remoteEventId') !== $id || $link->get('calendarId') !== $calendarId ||
            $meeting->get('assignedUserId') !== $route['owner'] || !$meeting->get('privato') ||
            $meeting->get('isAllDay') || $meeting->get('status') !== 'Planned' ||
            !$meeting->get('dateStart') || !$meeting->get('dateEnd') ||
            $meeting->get('dateStart') >= $meeting->get('dateEnd')) return $review;

        $account = $this->entityManager->getEntityById('OAuthAccount', $route['write']);
        $provider = $account?->getProvider();
        if (!$provider || !$provider->isActive() || $account->get('userId') !== $route['owner'] ||
            $provider->getTokenEndpoint() !== 'https://login.microsoftonline.com/common/oauth2/v2.0/token' ||
            !in_array('https://graph.microsoft.com/Calendars.ReadWrite', $provider->getScopes(), true)) {
            throw new RuntimeException('Invalid linked Outlook account');
        }
        $url = 'https://graph.microsoft.com/v1.0/me/calendars/' . rawurlencode($route['calendar']) . '/events/' . rawurlencode($id);
        $http = new \GuzzleHttp\Client(['timeout'=>12, 'connect_timeout'=>5, 'allow_redirects'=>false, 'http_errors'=>false]);
        $headers = ['Authorization'=>'Bearer ' . $tokens->get($account->getId()), 'Prefer'=>'outlook.timezone="UTC"'];
        $response = $http->get($url, ['headers'=>$headers]);
        if ($response->getStatusCode() !== 200) return $review;
        $remote = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        if (($remote['id'] ?? null) !== $id || empty($remote['@odata.etag']) ||
            ($remote['attendees'] ?? null) !== [] || empty($remote['isOrganizer']) ||
            !in_array($remote['type'] ?? '', ['singleInstance','occurrence','exception'], true)) return $review;
        $current = $this->events->normalize('outlook', $remote, true);
        if ($current['removed'] || $current['allDay']) return $review;
        $fingerprint = $this->fingerprint($meeting);
        $same = $current['dateStart'] === $meeting->get('dateStart') && $current['dateEnd'] === $meeting->get('dateEnd');
        if (!$same) {
            $baseline = clone $meeting;
            $baseline->set(['dateStart'=>$current['dateStart'], 'dateEnd'=>$current['dateEnd']]);
            if ($this->fingerprint($baseline) !== $link->get('syncFingerprint')) return 'concurrentChangeRequiresReview';
            $headers['If-Match'] = $remote['@odata.etag'];
            $payload = [];
            foreach (['start'=>'dateStart','end'=>'dateEnd'] as $key=>$field) {
                $payload[$key] = ['dateTime'=>str_replace(' ', 'T', $meeting->get($field)), 'timeZone'=>'UTC'];
            }
            $response = $http->patch($url, ['headers'=>$headers, 'json'=>$payload]);
            if ($response->getStatusCode() === 412) return 'concurrentChangeRequiresReview';
            if ($response->getStatusCode() !== 200) throw new RuntimeException('Outlook linked update failed');
            $updated = $this->events->normalize('outlook', json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR), true);
            if ($updated['remoteId'] !== $id || $updated['removed'] || $updated['dateStart'] !== $meeting->get('dateStart') ||
                $updated['dateEnd'] !== $meeting->get('dateEnd')) throw new RuntimeException('Outlook time mismatch');
        }
        if ($same && $meeting->get('name') !== 'Impegno privato') return $review;
        $link->set('syncFingerprint', $fingerprint);
        $this->entityManager->saveEntity($link, ['skipHooks'=>true, 'silent'=>true]);
        return $same ? 'linkedConfirmed' : 'linkedUpdated';
    }
}
