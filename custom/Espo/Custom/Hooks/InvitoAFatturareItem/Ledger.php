<?php
namespace Espo\Custom\Hooks\InvitoAFatturareItem;

use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Custom\Services\InvitoWorkflow;

class Ledger implements \Espo\Core\Hook\Hook\BeforeSave, \Espo\Core\Hook\Hook\AfterSave, \Espo\Core\Hook\Hook\BeforeRemove, \Espo\Core\Hook\Hook\AfterRemove
{
    public static int $order = 5;
    public function __construct(private EntityManager $em, private InvitoWorkflow $flow, private Acl $acl) {}

    private function draft(Entity $line): Entity
    {
        $id=$line->get('invitoId');
        if (!$id) throw new BadRequest('Specificare l invito a fatturare.');
        $i=$this->em->getEntityById('InvitoAFatturare',$id);
        if (!$i) throw new BadRequest('Invito non trovato.');
        if (!$this->acl->checkEntity($i,'edit')) throw new Forbidden();
        $this->flow->lock($i);
        $i=$this->em->getEntityById('InvitoAFatturare',$id);
        if (!$this->flow->isDraft($i)) throw new BadRequest('Per modificare le voci, salvare prima l invito in Bozza o In verifica.');
        return $i;
    }

    public function beforeSave(Entity $line, SaveOptions $options): void
    {
        $key = (string) $line->get('voceAutomatica');
        if (!$line->isNew() && str_starts_with((string)$line->getFetched('voceAutomatica'), 'pm:vendita:')) {
            $this->updateMonthlyAmount($line);
            return;
        }
        $existingCorrection = !$line->isNew() && $this->flow->isManualCorrectionKey((string) $line->getFetched('voceAutomatica'));
        $newCorrection = $line->isNew() && !$key && !$line->get('provvigioneId') && $line->get('contrattoId') && $line->get('movimento') === 'Addebito';
        if ($existingCorrection || $newCorrection) {
            $this->saveManualCorrection($line);
            return;
        }
        if ($line->get('voceAutomatica') || (!$line->isNew() && $line->getFetched('voceAutomatica'))) throw new BadRequest('La voce mensile si aggiorna dal riepilogo dell invito e non Ã¨ modificabile manualmente.');
        if (!$line->isNew()) {
            foreach (['invitoId','provvigioneId','movimento','rigaOrigineId','contrattoId'] as $field) {
                if ($line->isAttributeChanged($field)) throw new BadRequest('Per cambiare il movimento, rimuovere la riga dalla bozza e aggiungerla nuovamente.');
            }
        }
        $i=$this->draft($line);
        $movement=$line->get('movimento') ?: 'Addebito';
        if (!in_array($movement,['Addebito','Storno'],true)) throw new BadRequest('Operazione non valida.');
        $origin=null;
        $availableToReverse=0;
        if ($movement==='Storno' && $line->get('rigaOrigineId')) {
            if (!$line->get('rigaOrigineId')) throw new BadRequest('Selezionare l addebito originario da stornare.');
            $s=$this->em->getPDO()->prepare('SELECT id FROM invito_a_fatturare_item WHERE id=? AND deleted=0 FOR UPDATE');
            $s->execute([$line->get('rigaOrigineId')]);
            $origin=$this->em->getEntityById('InvitoAFatturareItem',$line->get('rigaOrigineId'));
            if (!$origin || !$origin->get('provvigioneId') || $origin->get('movimento')!=='Addebito') throw new BadRequest('Selezionare una riga provvigionale originaria, non uno storno.');
            if (!$this->acl->checkEntity($origin,'read')) throw new Forbidden();
            $originalInvoice=$this->em->getEntityById('InvitoAFatturare',$origin->get('invitoId'));
            if (!$originalInvoice || !$this->flow->isFinal($originalInvoice)) throw new BadRequest('L addebito da stornare deve appartenere a un invito Definitivo o Pagato.');
            if (!$this->acl->checkEntity($originalInvoice,'read')) throw new Forbidden();
            $active=$this->em->getPDO()->prepare("SELECT l.importo_consolidato FROM invito_a_fatturare_item l JOIN invito_a_fatturare i ON i.id=l.invito_id AND i.deleted=0 WHERE l.riga_origine_id=? AND l.id<>? AND l.deleted=0 AND i.stato<>'Annullato' FOR UPDATE");
            $active->execute([$origin->getId(),$line->getId() ?? '']);
            $availableToReverse = -(int)round(100*(float)$origin->get('importoConsolidato'));
            foreach ($active->fetchAll(\PDO::FETCH_COLUMN) as $prior) $availableToReverse -= (int)round(100*(float)$prior);
            $line->set('provvigioneId',$origin->get('provvigioneId'));
        } elseif ($line->get('rigaOrigineId')) {
            throw new BadRequest('L addebito originario va selezionato solo per uno storno.');
        }
        $p=$line->get('provvigioneId') ? $this->flow->invoiceCommission($line->get('provvigioneId')) : null;
        if (!$p) throw new BadRequest('Selezionare una provvigione.');
        if (!$this->acl->checkEntity($p,'read')) throw new Forbidden();
        $contractId = $p->get('contrattoId');
        if (!$contractId || !$this->em->getEntityById('Quote', $contractId)) {
            throw new BadRequest('La provvigione deve avere un contratto di origine.');
        }
        if ($line->isNew() && $line->get('contrattoId') && $line->get('contrattoId') !== $contractId) {
            throw new BadRequest('Il contratto selezionato non corrisponde alla provvigione.');
        }
        $line->set('contrattoId', $contractId);
        $s=$this->em->getPDO()->prepare('SELECT id FROM provvigione WHERE id=? FOR UPDATE');$s->execute([$p->getId()]);
        if ($line->isNew() && $movement==='Addebito' && in_array($p->getId(),$this->flow->reservedCommissionIds((string)$i->get('fornitorePartnerId')),true)) throw new BadRequest('Provvigione gia inserita in un invito attivo. Sono disponibili solo i residui degli acconti.');
        if ($movement==='Addebito') $this->flow->validateMember($i,$p);
        elseif ($p->get('fornitorePartnerId')!==$i->get('fornitorePartnerId')) throw new BadRequest('Fornitore non corrispondente.');
        if ($movement==='Storno' && !$origin) {
            $dupe=$this->em->getPDO()->prepare("SELECT l.id FROM invito_a_fatturare_item l JOIN invito_a_fatturare i ON i.id=l.invito_id AND i.deleted=0 WHERE l.invito_id=? AND l.provvigione_id=? AND l.movimento='Storno' AND l.deleted=0 AND i.stato<>'Annullato' FOR UPDATE");
            $dupe->execute([$i->getId(),$p->getId()]);
            foreach ($dupe->fetchAll(\PDO::FETCH_COLUMN) as $other) {
                if ($line->isNew() || $other!==$line->getId()) throw new BadRequest('Questa provvigione ha gia uno storno in questo invito. Modificare la riga esistente.');
            }
        }
        if ($movement==='Addebito') {
            foreach ($this->em->getRDBRepository('InvitoAFatturareItem')->where(['invitoId'=>$i->getId(),'provvigioneId'=>$p->getId(),'movimento'=>'Addebito'])->find() as $same) {
                if ($same->getId()!==$line->getId()) throw new BadRequest('La provvigione Ã¨ gia presente in questo invito. PuÃ² essere aggiunta a un altro invito.');
            }
        }
        $choice=$line->get('tipoLiquidazione') ?: 'Saldo';
        if (!in_array($choice,['Acconto','Saldo','Chiusura con differenza','Da verificare'],true)) throw new BadRequest('Tipo di liquidazione non valido.');
        if ($line->isNew() && $choice === 'Saldo' && in_array($p->get('tipo'), ['Plus Provvigionale','Minus Provvigionale'], true)) {
            $choice = 'Da verificare';
        }
        $line->set('tipoLiquidazione',$choice);
        if ($line->isNew()) {
            $source=$origin ?: $p;
            $amount=($movement==='Addebito' && !$origin) ? $this->flow->invoiceExpectedAmount($p) : ($source->get('importoConsolidato') ?? $source->get('importo'));
            if ($movement==='Storno' && !$origin) $amount=$line->get('importoConsolidato')!==null ? -(float)$line->get('importoConsolidato') : abs((float)$amount);
            if ($origin) {
                $entered=$line->get('importoConsolidato') ?? $availableToReverse/100;
                if (!is_numeric($entered) || !is_finite((float)$entered) || round((float)$entered,2)!==(float)$entered) {
                    throw new BadRequest('Inserire un importo con massimo due decimali.');
                }
                $amount=-(float)$entered;
            }
            if ($amount===null) throw new BadRequest('La provvigione non ha un importo.');
            if ($movement==='Addebito') {
                $used=$this->em->getPDO()->prepare("SELECT COALESCE(SUM(l.importo_consolidato),0) FROM invito_a_fatturare_item l JOIN invito_a_fatturare i ON i.id=l.invito_id WHERE l.provvigione_id=? AND l.movimento='Addebito' AND l.deleted=0 AND i.deleted=0 AND i.stato<>'Annullato'");
                $used->execute([$p->getId()]);
                $amount=$line->get('importoConsolidato') ?? round((float)$amount-(float)$used->fetchColumn(),2);
            }
            $line->set([
                'movimento'=>$movement,
                'name'=>($movement==='Storno'?'RETTIFICA - ':'').$p->get('name'),
                'tipo'=>$source->get('tipo'), 'baseCalcolo'=>$source->get('baseCalcolo'),
                'importoBaseCalcolo'=>$source->get('importoBaseCalcolo'), 'importoBaseCalcoloCurrency'=>'EUR',
                'tassoProvvigioni'=>$source->get('tassoProvvigioni'),
                'importoConsolidato'=>round((float)$amount*($movement==='Storno'?-1:1),2),
                'importoConsolidatoCurrency'=>'EUR',
                'assignedUserId'=>$i->get('assignedUserId'),
            ]);
        } else {
            foreach (['name','tipo','baseCalcolo','importoBaseCalcolo','importoBaseCalcoloCurrency','tassoProvvigioni','importoConsolidatoCurrency'] as $field) {
                if ($line->isAttributeChanged($field)) throw new BadRequest('L importo e i dati della riga derivano dalla provvigione originaria.');
            }
        }
        if (!$line->isNew()) {
            $original=$line->getFetched('importoOriginaleInvito');
            if ($original===null) $original=$line->getFetched('importoConsolidato');
            $line->set(['importoOriginaleInvito'=>$original,'importoOriginaleInvitoCurrency'=>'EUR','differenzaFornitore'=>round((float)$line->get('importoConsolidato')-(float)$original,2),'differenzaFornitoreCurrency'=>'EUR']);
        }
        if ($movement==='Storno' && !$origin) {
            $amount=$line->get('importoConsolidato');
            if (!is_numeric($amount) || !is_finite((float)$amount) || abs(round((float)$amount,2)-(float)$amount)>0.000001) throw new BadRequest('Inserire un importo di rettifica positivo o negativo con massimo due decimali.');
            $line->set('tipoLiquidazione','Da verificare');
            $expected=$line->get('importoOriginaleInvito') ?? -abs((float)($p->get('importoConsolidato') ?? $p->get('importo')));
            $line->set(['importoPrevistoRiga'=>$expected,'importoPrevistoRigaCurrency'=>'EUR','differenzaImporto'=>round((float)$amount-(float)$expected,2),'differenzaImportoCurrency'=>'EUR']);
            return;
        }
        if ($movement==='Storno') {
            $amount=$line->get('importoConsolidato');
            $cents=(int)round(100*(float)$amount);
            $originalCents=(int)round(100*(float)$origin->get('importoConsolidato'));
            if (!is_numeric($amount) || !is_finite((float)$amount) || round((float)$amount,2)!==(float)$amount ||
                !$cents || $cents*$originalCents>=0 || $cents*$availableToReverse<=0 || abs($cents)>abs($availableToReverse)) {
                throw new BadRequest('La rettifica deve avere segno opposto alla riga originaria e rientrare nel residuo rettificabile.');
            }
            $line->set(['importoPrevistoRiga'=>$cents/100,'importoPrevistoRigaCurrency'=>'EUR']);
            $line->set('tipoLiquidazione',$origin->get('tipoLiquidazione') ?: 'Saldo');
            return;
        }
        $this->flow->validateAllocation($line,$p);
    }

    private function updateMonthlyAmount(Entity $line): void
    {
        $this->draft($line);
        foreach (['invitoId','contrattoId','provvigioneId','movimento','rigaOrigineId','voceAutomatica','tipo',
                  'importoBaseCalcolo','tassoProvvigioni','importoConsolidatoCurrency'] as $field) {
            if ($line->isAttributeChanged($field)) throw new BadRequest('Per questa voce modificare solo l importo da fatturare.');
        }
        $amount = $line->get('importoConsolidato');
        $original = $line->getFetched('importoOriginaleInvito') ?? $line->getFetched('importoConsolidato');
        if (!is_numeric($amount) || !is_finite((float)$amount) || abs((float)$amount)>100000000 ||
            round((float)$amount,2)!==(float)$amount || (float)$amount*(float)$original<0) {
            throw new BadRequest('Inserire un importo con massimo due decimali e con lo stesso segno.');
        }
        $difference = round((float)$amount-(float)$original,2);
        $line->set([
            'importoOriginaleInvito'=>$original,'importoOriginaleInvitoCurrency'=>'EUR',
            'importoPrevistoRiga'=>$line->getFetched('importoPrevistoRiga') ?? $original,'importoPrevistoRigaCurrency'=>'EUR',
            'differenzaImporto'=>$difference,'differenzaImportoCurrency'=>'EUR',
            'differenzaFornitore'=>$difference,'differenzaFornitoreCurrency'=>'EUR',
            'tipoLiquidazione'=>$difference==0?'Saldo':'Da verificare',
        ]);
    }

    private function saveManualCorrection(Entity $line): void
    {
        if (!$line->isNew()) {
            foreach (['invitoId','contrattoId','provvigioneId','movimento','rigaOrigineId','voceAutomatica'] as $field) {
                if ($line->isAttributeChanged($field)) {
                    throw new BadRequest('Per cambiare il contratto o il movimento, aggiungere una nuova riga.');
                }
            }
        }
        $invoice = $this->draft($line);
        if (!$invoice->get('arielRegolamento') || $invoice->get('arielIncludiSaldoMensile')) {
            throw new BadRequest('La correzione GDL richiede un invito senza saldo mensile automatico.');
        }
        if ($line->get('rigaOrigineId') || $line->get('movimento') !== 'Addebito') {
            throw new BadRequest('Per una correzione Plus/Minus selezionare il contratto e l operazione Provvigione.');
        }
        $contract = $this->em->getEntityById('Quote', $line->get('contrattoId'));
        if (!$contract || !$this->acl->checkEntity($contract, 'read')) throw new Forbidden();
        if ($contract->get('fornitorePartnerId') !== $invoice->get('fornitorePartnerId')) {
            throw new BadRequest('Il contratto deve appartenere al fornitore dell invito.');
        }
        $rawAmount = $line->get('importoConsolidato');
        if (!is_numeric($rawAmount) || !is_finite((float) $rawAmount) ||
            abs((float) $rawAmount) > 100000000 || round((float) $rawAmount, 2) !== (float) $rawAmount ||
            (float) $rawAmount === 0.0) {
            throw new BadRequest('Inserire un importo diverso da zero con massimo due decimali.');
        }
        $amount = (float) $rawAmount;
        $type = $amount > 0 ? 'Plus Provvigionale' : 'Minus Provvigionale';
        $original = $line->isNew() ? $amount : (float) $line->getFetched('importoOriginaleInvito');
        if ($line->isNew()) {
            $matches = iterator_to_array($this->em->getRDBRepository('Provvigione')->where([
                'contrattoId'=>$contract->getId(),'fornitorePartnerId'=>$invoice->get('fornitorePartnerId'),'tipo'=>$type,
            ])->find(),false);
            if (count($matches) === 1 && $this->acl->checkEntity($matches[0],'read')) {
                $line->set('provvigioneId',$matches[0]->getId());
            }
        }
        $source = $this->flow->invoiceCommission($line->get('provvigioneId'));
        if ($source && $source->get('tipo') !== $type) {
            throw new BadRequest('Per cambiare da Plus a Minus aggiungere una nuova riga.');
        }
        $expected = $line->isNew() ? ($source && !$source->get('invitoAFatturareId') ? (float)$source->get('importo') : 0.0)
            : (float)($line->getFetched('importoPrevistoRiga') ?? 0);
        $line->set([
            'name' => $this->flow->monthlyRowLabel($contract, $type, $amount),
            'tipo' => $type,
            'tipoLiquidazione' => 'Da verificare',
            'baseCalcolo' => $amount > 0 ? 'Plusvalenza' : 'Minusvalenza',
            'importoBaseCalcolo' => round($amount / 0.35, 2),
            'importoBaseCalcoloCurrency' => 'EUR',
            'tassoProvvigioni' => 35,
            'importoConsolidatoCurrency' => 'EUR',
            'importoOriginaleInvito' => $original,
            'importoOriginaleInvitoCurrency' => 'EUR',
            'importoPrevistoRiga' => $expected,
            'importoPrevistoRigaCurrency' => 'EUR',
            'differenzaImporto' => round($amount - $expected, 2),
            'differenzaImportoCurrency' => 'EUR',
            'differenzaFornitore' => round($amount - $original, 2),
            'differenzaFornitoreCurrency' => 'EUR',
        ]);
        if ($line->isNew()) {
            $line->set('voceAutomatica', 'saldoDocumentale:' . $contract->getId() . ':' . bin2hex(random_bytes(8)));
            $line->set('assignedUserId', $invoice->get('assignedUserId'));
        }
    }

    public function afterSave(Entity $line, SaveOptions $options): void { $this->refresh($line); }
    public function beforeRemove(Entity $line, RemoveOptions $options): void
    {
        $this->draft($line);
        $key = (string) $line->get('voceAutomatica');
        if ($key && !$this->flow->isManualCorrectionKey($key) && !preg_match('/^pm:(vendita|rettifica):[A-Za-z0-9]+$/D', $key)) {
            throw new BadRequest('La voce mensile si gestisce dal riepilogo dell invito.');
        }
    }
    public function afterRemove(Entity $line, RemoveOptions $options): void
    {
        if (preg_match('/^pm:(vendita|rettifica):[A-Za-z0-9]+$/D', (string) $line->get('voceAutomatica'))) {
            // Keep the user's exclusion on the soft-deleted ledger row, scoped to this invoice.
            $s = $this->em->getPDO()->prepare('UPDATE invito_a_fatturare_item SET description=? WHERE id=? AND deleted=1');
            $s->execute([\Espo\Custom\Services\ArielInvitiService::ROW_EXCLUSION_MARKER . "\n" . (string)$line->get('description'), $line->getId()]);
        }
        $this->refresh($line);
    }
    private function refresh(Entity $line): void
    {
        $i=$this->em->getEntityById('InvitoAFatturare',$line->get('invitoId'));
        if ($i) $this->em->saveEntity($i);
        $p=$this->flow->invoiceCommission($line->get('provvigioneId'));
        if ($p) $this->flow->refreshCommission($p);
    }
}
