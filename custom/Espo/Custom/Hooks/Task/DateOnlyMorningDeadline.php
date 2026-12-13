<?php
namespace Espo\Custom\Hooks\Task;

use Espo\Core\Hook\Hook\BeforeSave;
use Espo\Core\Hook\Hook\AfterSave;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\Option\SaveOptions;

/** Date-only deadlines and their popup reminders use 09:00 Europe/Rome. */
class DateOnlyMorningDeadline implements BeforeSave, AfterSave
{
    public static int $order = 15;
    public function __construct(private EntityManager $entityManager) {}

    public function beforeSave(Entity $entity, SaveOptions $options): void
    {
        if (!$entity->get('dateEndDate') || in_array($entity->get('status'), ['Completed','Canceled'], true)) return;
        if (!$entity->isNew() && !$entity->isAttributeChanged('dateEndDate') && !$entity->isAttributeChanged('dateEnd')) return;
        $due = (new \DateTimeImmutable($entity->get('dateEndDate').' 09:00:00', new \DateTimeZone('Europe/Rome')))
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $entity->set('dateEnd', $due);
        $reminders = $entity->get('reminders') ?? [];
        if (!$entity->isNew() && !$entity->isAttributeChanged('reminders')) {
            $reminders = [];
            foreach ($this->entityManager->getRDBRepository('Reminder')->where(['entityType'=>'Task','entityId'=>$entity->getId()])->find() as $r) {
                $reminders[] = (object) ['type'=>$r->get('type'),'seconds'=>(int)$r->get('seconds')];
            }
        }
        $other = array_values(array_filter($reminders, fn($r) => ((array)$r)['type'] !== 'Popup'));
        $other[] = (object) ['type'=>'Popup','seconds'=>0];
        $entity->set('reminders', $other);
    }

    public function afterSave(Entity $entity, SaveOptions $options): void
    {
        if (!$entity->get('dateEndDate') || !$entity->get('dateEnd') ||
            in_array($entity->get('status'), ['Completed','Canceled'], true) ||
            (!$entity->isNew() && !$entity->isAttributeChanged('dateEndDate') && !$entity->isAttributeChanged('dateEnd'))) return;
        foreach ($this->entityManager->getRDBRepository('Reminder')->where(['entityType'=>'Task','entityId'=>$entity->getId(),'type'=>'Popup'])->find() as $r) {
            $r->set(['startAt'=>$entity->get('dateEnd'),'remindAt'=>$entity->get('dateEnd'),'seconds'=>0,'isSubmitted'=>false]);
            $this->entityManager->saveEntity($r, ['skipHooks'=>true,'silent'=>true]);
        }
    }
}
