<?php
namespace Espo\Custom\Hooks\Task;

use Espo\Core\Hook\Hook\BeforeSave;
use Espo\Core\Hook\Hook\AfterSave;
use Espo\Core\Exceptions\BadRequest;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\Option\SaveOptions;

/** @implements BeforeSave<Entity> @implements AfterSave<Entity> */
class RescheduleDeferred implements BeforeSave, AfterSave
{
    public static int $order = 20;
    private array $rescheduled = [];
    public function __construct(private EntityManager $entityManager) {}

    public function beforeSave(Entity $entity, SaveOptions $options): void
    {
        if ($entity->get('status') !== 'Deferred' ||
            (!$entity->isNew() && !$entity->isAttributeChanged('status') &&
                !$entity->isAttributeChanged('dateEnd') && !$entity->isAttributeChanged('dateEndDate'))) return;
        $due = self::deadline($entity->get('dateEnd'), $entity->get('dateEndDate'));
        $old = self::deadline($entity->getFetched('dateEnd'), $entity->getFetched('dateEndDate'));
        if (!$due || $due <= gmdate('Y-m-d H:i:s') || ($old && $due <= $old)) {
            throw new BadRequest('Per prorogare il To Do indica una nuova scadenza futura, successiva a quella attuale.');
        }
        if (!$entity->isAttributeChanged('reminders') && !$entity->isNew()) {
            $reminders = [];
            foreach ($this->entityManager->getRDBRepository('Reminder')->where(['entityType'=>'Task','entityId'=>$entity->getId()])->find() as $r) {
                $reminders[] = (object) ['type'=>$r->get('type'),'seconds'=>(int)$r->get('seconds')];
            }
            if ($reminders) $entity->set('reminders', $reminders);
        }
        // Deferred is an action here: the renewed task must become eligible again at its new deadline.
        $entity->set(['status'=>'Not Started','dateCompleted'=>null]);
        if ($entity->getId()) $this->rescheduled[$entity->getId()] = $due;
    }

    public function afterSave(Entity $entity, SaveOptions $options): void
    {
        $due = $this->rescheduled[$entity->getId()] ?? null;
        unset($this->rescheduled[$entity->getId()]);
        if (!$due) return;
        $date = new \DateTimeImmutable($due, new \DateTimeZone('UTC'));
        foreach ($this->entityManager->getRDBRepository('Reminder')->where(['entityType'=>'Task','entityId'=>$entity->getId()])->find() as $r) {
            $remindAt = $date->modify('-'.(int)$r->get('seconds').' seconds')->format('Y-m-d H:i:s');
            if ($remindAt <= gmdate('Y-m-d H:i:s')) $remindAt = $due;
            $r->set(['startAt'=>$due,'remindAt'=>$remindAt,'isSubmitted'=>false]);
            $this->entityManager->saveEntity($r, ['skipHooks'=>true,'silent'=>true]);
        }
    }

    private static function deadline(?string $dateTime, ?string $date): ?string
    {
        if ($date) return (new \DateTimeImmutable($date.' 23:59:59', new \DateTimeZone('Europe/Rome')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        return $dateTime ?: null;
    }
}
