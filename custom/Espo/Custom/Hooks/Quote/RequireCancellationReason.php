<?php
namespace Espo\Custom\Hooks\Quote;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Utils\Metadata;
use Espo\Core\Hook\Hook\BeforeSave;
use Espo\Core\Record\Hook\SaveHook;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\Option\SaveOptions;
class RequireCancellationReason implements BeforeSave, SaveHook
{
    public static int $order = 10001;
    public function __construct(private EntityManager $em, private Metadata $metadata) {}
    private function allowedReasons(): array
    {
        $options = $this->metadata->get(['entityDefs', 'Quote', 'fields', 'causaleAnnullamento', 'options']) ?? [];
        return array_values(array_filter($options, static fn ($value) => is_string($value) && trim($value) !== ''));
    }
    public function process(Entity $entity): void
    {
        if ($entity->isNew() || trim((string)$entity->get('causaleAnnullamento')) !== '') return;
        $query = $this->em->getPDO()->prepare('SELECT stato_contratto,causale_annullamento FROM quote WHERE id=? AND deleted=0');
        $query->execute([$entity->getId()]);
        $saved = $query->fetch(\PDO::FETCH_ASSOC);
        if ($saved && $saved['stato_contratto'] === 'Annullato'
            && in_array($saved['causale_annullamento'], $this->allowedReasons(), true)) {
            $entity->set('causaleAnnullamento', $saved['causale_annullamento']);
        }
    }
    public function beforeSave(Entity $entity, SaveOptions $options): void
    {
        if ($entity->get('statoContratto') !== 'Annullato') return;
        $this->process($entity);
        if (!in_array($entity->get('causaleAnnullamento'), $this->allowedReasons(), true)) {
            throw new BadRequest('Per un contratto annullato occorre indicare una causale di annullamento valida.');
        }
    }
}
