<?php
namespace Espo\Custom\Services;

use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\Core\Exceptions\BadRequest;

class ContractPartyIdentity
{
    public function __construct(private EntityManager $entityManager) {}

    public function prospectForAccount(Entity $account): ?Entity
    {
        $em=$this->entityManager;
        if($account->get('prospectId')) return $em->getEntityById('Prospect',$account->get('prospectId'));
        if($account->get('originalLeadId')) {
            $lead=$em->getEntityById('Lead',$account->get('originalLeadId'));
            if($lead && $lead->get('prospectId'))return $em->getEntityById('Prospect',$lead->get('prospectId'));
        }
        if(!$account->getId())return null;
        return $em->getRDBRepository('Prospect')->where(['clienteId'=>$account->getId()])->findOne();
    }

    public function applyAccount(Entity $account, ?Entity $prospect=null): void
    {
        $lead=$account->get('originalLeadId')?$this->entityManager->getEntityById('Lead',$account->get('originalLeadId')):null;
        if(!$lead && !$account->isNew())$lead=$this->entityManager->getRDBRepository('Lead')->where(['createdAccountId'=>$account->getId()])->findOne();
        if($lead && $lead->get('intestatarioDiversoDaProspect')){
            $business=(bool)$lead->get('b2B');
            $name=trim((string)$lead->get($business?'ragioneSociale':'name'));
            $account->set(['b2B'=>$business,'type'=>$business?'B2B':'B2C','segmento'=>$business?'B2B':'B2C']);
            if($name!=='')$account->set('name',$name);
            return;
        }
        $prospect ??= $this->prospectForAccount($account);
        if(!$prospect)return;
        $business=(bool)$prospect->get('b2B');
        $account->set(['b2B'=>$business,'type'=>$business?'B2B':'B2C','segmento'=>$business?'B2B':'B2C']);
        $name=trim((string)$prospect->get($business?'ragioneSociale':'name'));
        // An absent legal name must never be replaced with the business sign or a person.
        if($name!=='')$account->set('name',$name);
        if($business && $prospect->get('partitaIVA'))$account->set('partitaIVA',$prospect->get('partitaIVA'));
    }

    /** @return array{type:string,id:string,name:string}|null */
    public function resolve(Entity $quote): ?array
    {
        $em=$this->entityManager;
        $account=$quote->get('accountId')?$em->getEntityById('Account',$quote->get('accountId')):null;
        $prospect=$account?$this->prospectForAccount($account):null;
        $opportunity=$quote->get('opportunityId')?$em->getEntityById('Opportunity',$quote->get('opportunityId')):null;
        if($opportunity && $opportunity->get('prospectId'))$prospect=$em->getEntityById('Prospect',$opportunity->get('prospectId'));
        $lead=$opportunity?->get('leadId')?$em->getEntityById('Lead',$opportunity->get('leadId')):null;
        if($lead && $lead->get('intestatarioDiversoDaProspect'))$prospect=null;
        $business=$prospect?(bool)$prospect->get('b2B'):(bool)$account?->get('b2B');
        if($business){
            if(!$account)throw new BadRequest('Collegare il cliente societario prima di salvare il contratto B2B.');
            $name=trim((string)($prospect?$prospect->get('ragioneSociale'):$account->get('name')));
            return ['type'=>'Account','id'=>$account->getId(),'name'=>$name,'needsReview'=>$name===''];
        }
        foreach(['billingContactId'=>'Contact','accountId'=>'Account'] as $field=>$type){
            if(!$quote->get($field))continue;
            $party=$em->getEntityById($type,$quote->get($field));
            if($party && !$party->get('deleted') && trim((string)$party->get('name'))!=='')return ['type'=>$type,'id'=>$party->getId(),'name'=>$party->get('name')];
        }
        return null;
    }

    public function applyQuote(Entity $quote): void
    {
        $party=$this->resolve($quote);
        $pending=(bool)($party['needsReview']??false);
        if($pending && $quote->isNew())throw new BadRequest('Completare la ragione sociale del prospect B2B prima di creare il contratto.');
        $quote->set(['contractingPartyType'=>$party['type']??null,'contractingPartyId'=>$party['id']??null,'contractingPartyName'=>$party['name']??null,'contractingPartyNeedsReview'=>$pending]);
        if($party && !$pending)$quote->set('name',(new LeadDocumentNames($this->entityManager))->quoteTitle($quote,$party['name']));
    }
}
