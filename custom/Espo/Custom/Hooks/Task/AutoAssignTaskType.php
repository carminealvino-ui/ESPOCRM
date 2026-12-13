<?php
namespace Espo\Custom\Hooks\Task;

use Espo\Core\Hook\Hook\BeforeSave;
use Espo\ORM\Entity;
use Espo\ORM\Repository\Option\SaveOptions;

/** Infer only when creating an unclassified task; manual choices always win. */
class AutoAssignTaskType implements BeforeSave
{
    public static int $order = 9;

    public function beforeSave(Entity $entity, SaveOptions $options): void
    {
        if (!$entity->isNew() || $entity->get('tipologia')) return;
        if ($entity->get('verificaInstallazioneContratto')) {
            $entity->set('tipologia', 'Verifica installazione');
            return;
        }
        $type = self::infer((string)$entity->get('name')) ?? self::infer((string)$entity->get('description'));
        if ($type) $entity->set('tipologia', $type);
    }

    private static function infer(string $text): ?string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('~https?://\S+~iu', '', $text);
        // Channels describe the action even if the message concerns a bill or document.
        $rules = [
            'WhatsApp' => '/\b(?:richiamo\s+whatsapp|(?:inviare|invia|mandare|manda|scrivere|scrivi|rispondere|rispondi)\b[^.!?\n]{0,80}\bwhatsapp)\b/iu',
            'Telefonata' => '/\b(?:telefonata|telefonare|telefona|chiamare|chiamalo|chiamala|chiama|richiamare|richiama)\b/iu',
            'Email' => '/\b(?:e-?mail|posta\s+elettronica|conversazione\s+outlook)\b[^.!?\n]{0,60}\b(?:inviare|invia|mandare|rispondere|rispondi|scrivere)\b|\b(?:inviare|invia|mandare|manda|rispondere|rispondi|scrivere|scrivi)\b[^.!?\n]{0,80}\b(?:e-?mail|posta\s+elettronica|conversazione\s+outlook)\b/iu',
            'Verifica installazione' => '/\bverific(?:a|are)\s+(?:(?:se|l[’\x27])\s*)?installazione\b/iu',
            'Archiviazione' => '/\b(?:archiviare|archivia|archiviazione)\b/iu',
            'Pagamento' => '/\b(?:pagamento|pagare|paga|saldare|salda|versare|versa)\b/iu',
            'Preparazione Documento' => '/\b(?:preparare|prepara|compilare|compila|redigere|redigi|inviare|invia|consegnare|consegna)\b[^.!?\n]{0,60}\b(?:document[io]|documentazione|preventivo|offerta|fattura|modulo|distinta|contratto)\b|\b(?:documenti\s+cciaa|preparazione\s+document[io])\b/iu',
            'Sollecito' => '/\b(?:sollecito|sollecitare|sollecita)\b/iu',
            'Appuntamento' => '/\b(?:partecipare|recarsi|andare)\b[^.!?\n]{0,60}\b(?:appuntamento|visita|incontro|sopralluogo)\b/iu',
        ];
        foreach ($rules as $type => $pattern) if (preg_match($pattern, $text)) return $type;
        return null;
    }
}

