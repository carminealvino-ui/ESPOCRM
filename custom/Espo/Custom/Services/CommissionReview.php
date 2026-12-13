<?php
declare(strict_types=1);
namespace Espo\Custom\Services;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Custom\Services\CrmKpi\CommissionDashboard;
final class CommissionReview
{
 public function __construct(private EntityManager $em,private AclManager $acl,private User $user,private CommissionDashboard $dashboard){}
 public function get(array $params):object {
  if(!$this->user->getId()||$this->user->get('type')==='portal')throw new Forbidden();
  foreach(['InvitoAFatturareItem'=>['importoConsolidato','importoPrevistoRiga','incongruenzaStato','incongruenzaNote','incongruenzaStorico','incongruenzaInvitoRettifica'], 'Provvigione'=>['importo','importoConsolidato'], 'Contratti'=>['name']] as $type=>$fields){if(!$this->acl->check($this->user,$type,'read'))throw new Forbidden();foreach($fields as $field)if(!$this->acl->checkField($this->user,$type,$field,'read'))throw new Forbidden();}
  $contractId=null;$invoiceId=null;$line=null;
  if(!empty($params['lineId'])){
   $line=$this->em->getEntityById('InvitoAFatturareItem',(string)$params['lineId']);if(!$line)throw new NotFound();if(!$this->acl->check($this->user,$line,'read'))throw new Forbidden();
   $p=$line->get('provvigioneId')?$this->em->getEntityById('Provvigione',$line->get('provvigioneId')):null;
   $contractId=$line->get('contrattoId') ?: $p?->get('contrattoId');$invoiceId=$line->get('invitoId');
   if(!$contractId)throw new BadRequest('Contratto non collegato.');
  }elseif(($params['scopeType']??'all')!=='all'){
   $type=$params['scopeType']==='Quote'?'Contratti':$params['scopeType'];if(!in_array($type,['Contratti','InvitoAFatturare'],true)||empty($params['id']))throw new BadRequest();
   $e=$this->em->getEntityById($type,(string)$params['id']);if(!$e)throw new NotFound();if(!$this->acl->check($this->user,$e,'read'))throw new Forbidden();
   if($type==='Contratti')$contractId=$e->getId();else $invoiceId=$e->getId();
  }
  $invoices=[];foreach($this->em->getRDBRepository('InvitoAFatturare')->where(['stato!='=>'Annullato'])->find() as $i){if($invoiceId&&$i->getId()!==$invoiceId)continue;if($this->acl->check($this->user,$i,'read'))$invoices[$i->getId()]=$i;}
  $bucket=$this->dashboard->invitationDifferences($this->user,null,$invoices,$contractId,!empty($params['includeResolved'])||$line!==null);
  $out=(object)['bucket'=>$bucket];
  if($line){$record=null;$contract=null;foreach($bucket['records'] as $r)foreach($r['lines'] as $l)if($l['lineId']===$line->getId()){$record=$l;$contract=$r;}if(!$record)throw new NotFound('Differenza non presente.');
   $out->line=$record;$out->contract=['id'=>$contract['id'],'name'=>$contract['name']];
   $q=ContractRecords::find($this->em, $contract['id']);$i=$invoices[$invoiceId]??null;
   $out->canEdit=$i&&$this->acl->check($this->user,$q,'edit')&&$this->acl->check($this->user,$i,'edit');
   $out->invoices=[];foreach($this->em->getRDBRepository('InvitoAFatturare')->where(['fornitorePartnerId'=>$i?->get('fornitorePartnerId'),'stato!='=>'Annullato'])->order('meseCompetenza','DESC')->find() as $ref)if($this->acl->check($this->user,$ref,'read'))$out->invoices[]=['id'=>$ref->getId(),'name'=>$ref->get('name'),'state'=>$ref->get('stato')];
  }return $out;
 }
 public function save(array $data):object {
  $states=['Da verificare','Chiarimento richiesto','Confermata','Rettificata'];
  if(!isset($data['lineId'],$data['state'],$data['version'])||!in_array($data['state'],$states,true)||!is_int($data['version']))throw new BadRequest('Dati verifica non validi.');
  $notes=$data['notes']??'';if(!is_string($notes)||mb_strlen($notes)>4000)throw new BadRequest('Nota troppo lunga.');$notes=trim($notes);
  if($data['state']!=='Da verificare'&&$notes==='')throw new BadRequest('Inserire una nota con il motivo o l’esito.');
  $detail=$this->get(['lineId'=>$data['lineId']]);if(!$detail->canEdit)throw new Forbidden();
  $line=$this->em->getEntityById('InvitoAFatturareItem',$data['lineId']);$invoice=$this->em->getEntityById('InvitoAFatturare',$line->get('invitoId'));
  $refId=$data['correctionInvoiceId']??null;if($refId!==null&&!is_string($refId))throw new BadRequest();$refId=$refId?:null;
  if($data['state']==='Rettificata'&&!$refId)throw new BadRequest('Collegare l’invito della rettifica.');
  if($refId){$ref=$this->em->getEntityById('InvitoAFatturare',$refId);if(!$ref||!$this->acl->check($this->user,$ref,'read'))throw new Forbidden();if($ref->get('fornitorePartnerId')!==$invoice->get('fornitorePartnerId')||$ref->get('stato')==='Annullato')throw new BadRequest('Invito di rettifica non valido.');if($data['state']==='Rettificata'&&($refId===$invoice->getId()||!in_array($ref->get('stato'),['Definitivo','Pagato'],true)))throw new BadRequest('La rettifica deve riferirsi a un altro invito definitivo o pagato.');}
  if($data['state']==='Rettificata'){$check=$this->em->getPDO()->prepare('SELECT COUNT(*) FROM invito_a_fatturare_item l LEFT JOIN provvigione p ON p.id=l.provvigione_id WHERE l.invito_id=? AND l.deleted=0 AND COALESCE(l.contratto_id,p.contratto_id)=? AND COALESCE(l.tipo,p.tipo)=?');$check->execute([$refId,$detail->contract['id'],$detail->line['name']]);if(!(int)$check->fetchColumn())throw new BadRequest('L’invito scelto non contiene la stessa provvigione del contratto.');}
  $pdo=$this->em->getPDO();$tm=$this->em->getTransactionManager();$tm->start();
  try{
   $stmt=$pdo->prepare('SELECT incongruenza_version,incongruenza_storico FROM invito_a_fatturare_item WHERE id=? AND deleted=0 FOR UPDATE');$stmt->execute([$line->getId()]);$current=$stmt->fetch(\PDO::FETCH_ASSOC);if(!$current)throw new NotFound();if((int)$current['incongruenza_version']!==$data['version'])throw new BadRequest('Verifica modificata da un altro utente: riaprire il dettaglio.');
   $history=json_decode($current['incongruenza_storico']?:'[]',true,512,JSON_THROW_ON_ERROR);$now=gmdate('Y-m-d H:i:s');
   $history[]=['date'=>$now,'userId'=>$this->user->getId(),'userName'=>$this->user->get('name'),'state'=>$data['state'],'notes'=>$notes,'correctionInvoiceId'=>$refId,'expectedCents'=>$detail->line['expectedCents'],'actualCents'=>$detail->line['invitedCents']];$json=json_encode($history,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);if(strlen($json)>60000)throw new BadRequest('Storico verifica troppo esteso.');
   // This action can update only review metadata: final invoice amounts and snapshots remain immutable.
   $stmt=$pdo->prepare('UPDATE invito_a_fatturare_item SET incongruenza_stato=?,incongruenza_note=?,incongruenza_storico=?,incongruenza_invito_rettifica_id=?,incongruenza_modified_at=?,incongruenza_version=? WHERE id=?');$stmt->execute([$data['state'],$notes,$json,$refId,$now,$data['version']+1,$line->getId()]);$tm->commit();
  }catch(\Throwable $e){if($tm->isStarted())$tm->rollback();throw $e;}
  return (object)['success'=>true,'version'=>$data['version']+1];
 }
}
