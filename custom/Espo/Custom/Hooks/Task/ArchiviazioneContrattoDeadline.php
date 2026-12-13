<?php
namespace Espo\Custom\Hooks\Task;

use Espo\Core\Hook\Hook\BeforeSave;
use Espo\Core\Hook\Hook\AfterSave;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\Option\SaveOptions;

/** Signed-contract filing is due the next calendar day at 09:00 Europe/Rome. */
class ArchiviazioneContrattoDeadline implements BeforeSave, AfterSave
{
    public static int $order = 10;
    public function __construct(private EntityManager $entityManager) {}

    public function afterSave(Entity $entity, SaveOptions $options): void
    {
        if ($entity->getEntityType() !== 'Task' || !$entity->isAttributeChanged('dateEnd') ||
            !preg_match('/^Archiviare contratto firmato\s+\S+/iu', trim((string)$entity->get('name'))) ||
            in_array($entity->get('status'), ['Completed', 'Canceled'], true) || !$entity->get('dateEnd')) return;
        $due = new \DateTimeImmutable($entity->get('dateEnd'), new \DateTimeZone('UTC'));
        foreach ($this->entityManager->getRDBRepository('Reminder')->where(['entityType'=>'Task','entityId'=>$entity->getId()])->find() as $reminder) {
            $reminder->set(['startAt'=>$due->format('Y-m-d H:i:s'),
                'remindAt'=>$due->modify('-'.(int)$reminder->get('seconds').' seconds')->format('Y-m-d H:i:s'),
                'isSubmitted'=>false]);
            $this->entityManager->saveEntity($reminder, ['skipHooks'=>true,'silent'=>true]);
        }
    }

    public function beforeSave(Entity $entity, SaveOptions $options): void
    {
        if ($entity->getEntityType() === 'Task' && !$entity->get('tipologia') &&
            preg_match('/^Archiviare contratto firmato\s+\S+/iu', trim((string)$entity->get('name')))) {
            $entity->set('tipologia', 'Archiviazione');
        }
        if ($entity->getEntityType() !== 'Task' ||
            !preg_match('/^Archiviare contratto firmato\s+\S+/iu', trim((string)$entity->get('name'))) ||
            in_array($entity->get('status'), ['Completed', 'Canceled'], true)) return;

        $reference = $entity->get('createdAt') ?: gmdate('Y-m-d H:i:s');
        $due = self::deadline((string)$reference, (string)$entity->get('description'));
        // Earlier deadlines remain valid; never postpone an already stricter deadline.
        if (!$entity->get('dateEnd') || $entity->get('dateEnd') > $due || $entity->get('dateEndDate')) {
            if (!$entity->isNew() && !$entity->isAttributeChanged('reminders')) {
                $reminders = [];
                foreach ($this->entityManager->getRDBRepository('Reminder')->where(['entityType'=>'Task','entityId'=>$entity->getId()])->find() as $reminder) {
                    $reminders[] = (object)['type'=>$reminder->get('type'),'seconds'=>(int)$reminder->get('seconds')];
                }
                $entity->set('reminders', $reminders);
            }
            $entity->set(['dateEnd' => $due, 'dateEndDate' => null]);
        }
    }

    public static function deadline(string $createdAt, string $description): string
    {
        $zone = new \DateTimeZone('Europe/Rome');
        $reference = (new \DateTimeImmutable($createdAt, new \DateTimeZone('UTC')))->setTimezone($zone);
        $signed = $reference->setTime(0, 0);
        // Prefer the documented completion date over the time the reminder was entered.
        if (preg_match('/(?:completamento delle firme|firma completata|firme completate)\s+(?:il\s+)?(\d{4}-\d{2}-\d{2}|\d{1,2}[\/.]\d{1,2}[\/.]\d{4})/iu', $description, $m)) {
            $raw = str_replace('.', '/', $m[1]);
            $format = str_contains($raw, '-') ? '!Y-m-d' : '!j/n/Y';
            $parsed = \DateTimeImmutable::createFromFormat($format, $raw, $zone);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($parsed && (!$errors || (!$errors['warning_count'] && !$errors['error_count']))) $signed = $parsed;
        } elseif (preg_match('/(?:completamento delle firme|firma completata|firme completate)\s+(?:il\s+)?(\d{1,2})\s+(gennaio|febbraio|marzo|aprile|maggio|giugno|luglio|agosto|settembre|ottobre|novembre|dicembre)(?:\s+(\d{4}))?/iu', $description, $m)) {
            $months = ['gennaio'=>1,'febbraio'=>2,'marzo'=>3,'aprile'=>4,'maggio'=>5,'giugno'=>6,'luglio'=>7,'agosto'=>8,'settembre'=>9,'ottobre'=>10,'novembre'=>11,'dicembre'=>12];
            $year = isset($m[3]) ? (int)$m[3] : (int)$reference->format('Y');
            $month = $months[strtolower($m[2])]; $day = (int)$m[1];
            if (checkdate($month, $day, $year)) {
                $signed = $reference->setDate($year, $month, $day)->setTime(0, 0);
                if (!isset($m[3]) && $signed > $reference) $signed = $signed->modify('-1 year');
            }
        }
        return $signed->modify('+1 day')->setTime(9, 0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
