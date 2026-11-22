<?php
namespace Espo\Custom\Hooks\Quote;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Hook\Hook\BeforeSave;
use Espo\ORM\Entity;
use Espo\ORM\Repository\Option\SaveOptions;
class RequireCancellationReason implements BeforeSave
{
    public static int $order = 10001;
    public function beforeSave(Entity $entity, SaveOptions $options): void
    {
        if ($entity->get('statoContratto') !== 'Annullato') return;
        $allowed = ['Finanziamento KO','Infattibilità tecnica','Altro'];
        // A stale form can submit an empty reason after the cancellation was classified.
        if (!$entity->isNew() && $entity->getFetched('statoContratto') === 'Annullato'
            && trim((string)$entity->get('causaleAnnullamento')) === ''
            && in_array($entity->getFetched('causaleAnnullamento'), $allowed, true)) {
            $entity->set('causaleAnnullamento', $entity->getFetched('causaleAnnullamento'));
        }
        if (!in_array($entity->get('causaleAnnullamento'), ['Finanziamento KO','Infattibilità tecnica','Altro'], true)) {
            throw new BadRequest('Per un contratto Annullato è obbligatorio indicare la Causale annullamento.');
        }
    }
}
