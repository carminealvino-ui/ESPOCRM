<?php
namespace Espo\Custom\Hooks\Quote;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\Core\Exceptions\BadRequest;
use Espo\Custom\Services\ArielInvoicePolicy;
use Espo\Custom\Services\ArielInvitiService;
class CessioneAzienda implements \Espo\Core\Hook\Hook\BeforeSave
{
 public function __construct(private EntityManager $em,private ArielInvitiService $ariel){}
 public function beforeSave(Entity $q,SaveOptions $options): void {
  $raw=$q->get('dataAccettazioneCessione');
  if(!$raw)return;
  $date=ArielInvoicePolicy::date($raw);
  if(!$date || $date>ArielInvoicePolicy::today())throw new BadRequest('Indicare la data effettiva di accettazione della cessione, non futura.');
  if(!$this->ariel->isAriel($q))throw new BadRequest('La cessione con compenso di 100 EUR si applica ai contratti ARIEL/GDL.');
  $q->set('minusPlus',0.0);
 }
}
