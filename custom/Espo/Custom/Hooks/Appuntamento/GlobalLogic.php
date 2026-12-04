<?php
// ========================================
// FIX ID: CRM-HOOK-005
// VERSIONE: 1.0.0
// DATA: 2026-08-13
// ENTITÀ: Appuntamento
//
// DESCRIZIONE:
// Consolidamento della logica beforeSave di Appuntamento in GlobalLogic.
// Gli hook SyncStatiEsito (order 7), GoogleCalendarSyncBeforeGlobal (order 8)
// e GoogleCalendarSyncAfterGlobal (order 10) sono stati incorporati in questo
// GlobalLogic, preservando l'ordine di esecuzione e i guard originali.
//
// MOTIVAZIONE:
// La fase beforeSave di Appuntamento era frammentata in 4 hook separati con
// ordine sequenziale (7→8→9→10). Consolidando in un unico GlobalLogic si
// centralizza la logica per entità, come da piano CRM-001.
//
// MODIFICHE EFFETTUATE:
// - Aggiunte dipendenze iniettate AppuntamentoStatiRules e AppuntamentoGoogleSync.
// - Incorporati i 3 hook beforeSave (SyncStatiEsito, GoogleCalendarSyncBeforeGlobal,
//   GoogleCalendarSyncAfterGlobal) come metodi privati, nell'ordine originale.
// - Allineato $order della classe a 9 (coerente con metadata/hooks/Appuntamento.json).
// - Rimossi i 3 hook dal metadata (non più registrati singolarmente).
//
// VERSIONI PRECEDENTI:
// - 1.7.17 (2026-05-22): GlobalLogic standalone, $order=5.
// ========================================
// ========================================
// VERSIONE: 1.7.17
// DATA: 2026-05-22
// AUTORE: CARMINE ALVINO + CHATGPT
// FILE:
// custom/Espo/Custom/Hooks/Appuntamento/GlobalLogic.php
// ========================================
//
// STORICO VERSIONI
// ========================================
//
// 1.5.x
// ----------------------------------------
// ✔ Sync Prospect → Appuntamento
// ✔ CAP automatico
// ✔ Location automatica
// ✔ Description automatica
// ✔ Colori automatici
// ✔ Creazione Lead automatica
//
// 1.5.9
// ----------------------------------------
// ✔ Fix sincronizzazione indirizzo
// ✔ Fix location dinamica
//
// 1.6.0
// ----------------------------------------
// ✔ Relazione reale con Lead
// ✔ Nome Lead corretto
// ✔ Fix indirizzo Appuntamento
// ✔ Fix mappe Google
// ✔ Fix CAP
// ✔ Fix colori calendario
// ✔ Fix sottostato Chiuso Positivamente
// ✔ Fix assegnazione ADMIN
//
// FIX 07-05-2026 16:36
// ----------------------------------------
// ✔ Mapping stato Lead automatico
// ✔ Assegnazione utente Lead automatica
// ✔ Sync assegnatario Appuntamento → Lead
//
// 1.6.1
// ----------------------------------------
// ✔ FIX PRODUZIONE SYNC PROSPECT → LEAD
// ✔ Su Lead esistente compila campi vuoti da Prospect
// ✔ Indirizzo, CAP, telefono, azienda
// ✔ NON sovrascrive dati manuali gia' presenti
//
// ROLLBACK:
// backup/hooks_cleanup/
// backup-appuntamento-globallogic-1.6.0-prospect-lead-stabile.php
//
// 1.6.2
// ----------------------------------------
// ✔ REGOLA PRODUZIONE LEAD AUTOMATICO
// ✔ Qualsiasi Appuntamento con status = Held genera/aggiorna Lead
// ✔ Il sottostato NON blocca la creazione Lead
// ✔ Il sottostato decide solo Lead.status
//
// MAPPATURA LEAD.status:
// - sottostato Pending -> In Process
// - sottostato Non Interessato -> Dead
// - sottostato Chiuso Positivamente -> Assegnato
// - altri sottostati Held -> In Process
//
// ROLLBACK:
// backup/hooks_cleanup/
// backup-appuntamento-globallogic-1.6.1-held-lead-stabile.php
//
// 1.6.3
// ----------------------------------------
// ✔ FIX PRODUZIONE DESCRIZIONE LEAD
// ✔ Lead.description deve arrivare da Prospect.description
// ✔ Non usa la description automatica dell'Appuntamento
// ✔ Campo UI: Descrizione Attività
//
// ROLLBACK:
// backup/hooks_cleanup/
// backup-appuntamento-globallogic-1.6.2-description-prospect-stabile.php
//
// 1.6.4
// ----------------------------------------
// ✔ FIX PRODUZIONE FORNITORE / BRAND
// ✔ Sync fornitorePartner e productBrand
//    Prospect/Lead -> Appuntamento
// ✔ Sync fornitorePartner e productBrand
//    Prospect -> Lead
// ✔ NON sovrascrive dati manuali gia' presenti sul Lead
//
// ROLLBACK:
// backup/hooks_cleanup/
// backup-appuntamento-globallogic-1.6.3-brand-partner-sync-stabile.php
//
// 1.6.5
// ----------------------------------------
// ✔ FIX PRODUZIONE PRODUCT BRAND
// ✔ Se productBrand manca, viene risolto dal vecchio campo azienda
// ✔ Usa ProductBrand.name = azienda
// ✔ Compila anche fornitorePartner dal brand
//
// ROLLBACK:
// backup/hooks_cleanup/
// backup-appuntamento-globallogic-1.6.4-brand-fallback-stabile.php
//
// 1.7.1
// ----------------------------------------
// ✔ LineaProdottoCategorySync su save
//
// 1.7.2 (27-05-2026)
// ----------------------------------------
// ✔ dataAppuntamento sincronizzato da dateStartDate / dateStart
//    per report e filtri su data senza ora
//
// 1.7.3 (27-05-2026)
// ----------------------------------------
// ✔ Nuovo appuntamento: dateEnd = dateStart + 1h30 (5400 sec)
//    (calendario / dettaglio piccolo; backup server-side)
//
// 1.7.0 (25-05-2026)
// -----------------------------------------------------
// - Sync Lead completo da Prospect (email, WhatsApp, telefono da wa.me)
// - LeadProspectSync + repair massivo Lead/action/repairFromProspect
//
// MAPPATURA:
//
// Appuntamento.sottostato
// → Lead.status
//
// Pending
// → In Process
//
// Non Interessato
// → Dead
//
// Chiuso Positivamente
// → Assegnato
//
// ========================================

namespace Espo\Custom\Hooks\Appuntamento;

use Espo\Core\Hook\Hook\AfterSave;
use Espo\Core\Hook\Hook\BeforeSave;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Log;
use Espo\Custom\Services\AppuntamentoCalendarColor;
use Espo\Custom\Services\AppuntamentoGoogleSync;
use Espo\Custom\Services\AppuntamentoNameBuilder;
use Espo\Custom\Services\AppuntamentoPendingCallCreator;
use Espo\Custom\Services\AppuntamentoStatiRules;
use Espo\Custom\Services\LeadProspectSync;
use Espo\Custom\Services\LineaProdottoCategorySync;
use Espo\Custom\Services\ProvvigioneManager;
use Espo\ORM\Entity;
use Espo\ORM\Repository\Option\SaveOptions;

class GlobalLogic implements BeforeSave, AfterSave
{
    public static int $order = 9;

    private function getDescriptionPhoneNumbers(Entity $source): array
    {
        $numbers = [];
        $append = static function ($value) use (&$numbers): void {
            $number = trim((string) ($value ?? ''));
            if ($number === '') return;
            // Ignore formatting differences while preserving the displayed number.
            $key = preg_replace('/[\s().-]+/', '', $number);
            if (!array_key_exists($key, $numbers)) $numbers[$key] = $number;
        };

        $append($source->get('phoneNumber'));
        $phoneData = $this->entityManager->getRepository('PhoneNumber')->getPhoneNumberData($source);
        foreach ($phoneData as $item) {
            $append($item->phoneNumber ?? null);
        }
        $append($source->get('telefono'));

        return array_values($numbers);
    }

    private EntityManager $entityManager;

    private AppuntamentoStatiRules $statiRules;

    private AppuntamentoGoogleSync $appuntamentoGoogleSync;

    private Log $log;

    private AppuntamentoPendingCallCreator $callCreator;

    private ProvvigioneManager $provvigioneManager;

    private static bool $processing = false;

    public function __construct(
        EntityManager $entityManager,
        AppuntamentoStatiRules $statiRules,
        AppuntamentoGoogleSync $appuntamentoGoogleSync,
        Log $log,
        AppuntamentoPendingCallCreator $callCreator,
        ProvvigioneManager $provvigioneManager
    ) {
        $this->entityManager = $entityManager;
        $this->statiRules = $statiRules;
        $this->appuntamentoGoogleSync = $appuntamentoGoogleSync;
        $this->log = $log;
        $this->callCreator = $callCreator;
        $this->provvigioneManager = $provvigioneManager;
    }

    public function beforeSave(Entity $entity, SaveOptions $options): void
    {
        if ($options->get('skipHooks')) {
            return;
        }

        if (self::$processing) {
            return;
        }

        self::$processing = true;

        try {

            // ========================================
            // CRM-HOOK-005: ex SyncStatiEsito (order 7)
            // ========================================

            if (!$options->get('silent')) {
                $this->statiRules->apply($entity);
            }

            // ========================================
            // CRM-HOOK-005: ex GoogleCalendarSyncBeforeGlobal (order 8)
            // ========================================

            if (!$options->get('isImport')) {
                if ($this->appuntamentoGoogleSync->shouldRemoveFromGoogleCalendar($entity)) {
                    $this->appuntamentoGoogleSync->handleNotHeldStatus($entity);
                }
            }

            // ========================================
            // VERSIONE HOOK
            // ========================================

            $entity->set(
                'hookVersion',
                '1.7.17'
            );

            if ($entity->hasAttribute('zTL') && $entity->get('zTL') === null) {
                $entity->set('zTL', false);
            }

            if ($entity->hasAttribute('videoCallTelefonico') && $entity->get('videoCallTelefonico') === null) {
                $entity->set('videoCallTelefonico', false);
            }

            if ($entity->hasAttribute('taxi') && $entity->get('taxi') === null) {
                $entity->set('taxi', false);
            }

            if ($entity->hasAttribute('syncConGoogle') && $entity->get('syncConGoogle') === null) {
                $entity->set('syncConGoogle', false);
            }

            $this->applyDefaultDurationOnCreate($entity);
            $this->syncDataAppuntamentoFromDateStart($entity);

            // ========================================
            // RECUPERO STATUS
            // ========================================

            $status = $entity->get('status');

            $sottostato = $entity->get('sottostato');

            $esito = $entity->get('esito');

            // ========================================
            // RECUPERO PROSPECT
            // ========================================

            $prospect = null;

            if (

                $entity->get('parentType') === 'Prospect' &&
                $entity->get('parentId')

            ) {

                $prospect = $this->entityManager->getEntityById(
                    'Prospect',
                    (string) $entity->get('parentId')
                );
            }

            if (

                !$prospect &&
                $entity->get('prospectId')

            ) {

                $prospect = $this->entityManager->getEntityById(
                    'Prospect',
                    (string) $entity->get('prospectId')
                );
            }

            // ========================================
            // RECUPERO LEAD
            // ========================================

            $lead = null;

            if (

                $entity->get('parentType') === 'Lead' &&
                $entity->get('parentId')

            ) {

                $lead = $this->entityManager->getEntityById(
                    'Lead',
                    (string) $entity->get('parentId')
                );
            }

            // ========================================
            // SORGENTE DATI
            // PRIORITÀ:
            // 1. LEAD
            // 2. PROSPECT
            // ========================================

            $source = ($lead && $lead->get('intestatarioDiversoDaProspect') && $prospect) ? $prospect : ($lead ?: $prospect);

            // ========================================
            // FIX RELAZIONE PROSPECT
            // ========================================

            if ($prospect) {

                $entity->set(
                    'prospectId',
                    $prospect->getId()
                );

                $entity->set(
                    'prospectName',
                    $prospect->get('name')
                );
            }

            // ========================================
            // FIX RELAZIONE LEAD
            // ========================================

            if ($lead) {

                $entity->set(
                    'parentType',
                    'Lead'
                );

                $entity->set(
                    'parentId',
                    $lead->getId()
                );

                // ========================================
                // FIX NOME LEAD
                // ========================================

                $leadName = $lead->get('name');

                if (!$leadName) {

                    $firstName = $lead->get('firstName');
                    $lastName = $lead->get('lastName');

                    $leadName = trim(
                        $firstName . ' ' . $lastName
                    );
                }

                if (!$leadName) {
                    $leadName = $lead->get('phoneNumber');
                }

                $entity->set(
                    'parentName',
                    $leadName
                );
            }

            // ========================================
            // SYNC FORNITORE / BRAND (1.6.4)
            // ========================================

            $this->syncBrandPartnerFromCallCenter($entity);
            $this->completeImportedAppointmentRelations($entity);

            $this->normalizeProductCascade($entity);


            // ========================================
            // FIX CAP
            // ========================================

            if (

                $source &&
                $source->get('cAPId')

            ) {

                $entity->set(
                    'cAPId',
                    $source->get('cAPId')
                );
            }

            // ========================================
            // FIX INDIRIZZO APPUNTAMENTO
            // ========================================

            if ($source) {

                $entity->set(
                    'indirizzoStreet',
                    $source->get('addressStreet')
                );

                $entity->set(
                    'indirizzoCity',
                    $source->get('addressCity')
                );

                $entity->set(
                    'indirizzoPostalCode',
                    $source->get('addressPostalCode')
                );

                $entity->set(
                    'indirizzoState',
                    $source->get('addressState')
                );

                $entity->set(
                    'indirizzoCountry',
                    $source->get('addressCountry')
                );
            }

            // ========================================
            // FIX LOCATION
            // ========================================

            if ($source) {

                $location = [];

                if ($source->get('addressStreet')) {
                    $location[] = $source->get('addressStreet');
                }

                if ($source->get('addressPostalCode')) {
                    $location[] = $source->get('addressPostalCode');
                }

                if ($source->get('addressCity')) {
                    $location[] = $source->get('addressCity');
                }

                if ($source->get('addressState')) {
                    $location[] = $source->get('addressState');
                }

                if ($source->get('addressCountry')) {
                    $location[] = $source->get('addressCountry');
                }

                $entity->set(
                    'location',
                    implode(', ', $location)
                );
            }

            // ========================================
            // DESCRIPTION AUTOMATICA
            // ========================================

            if (

                !$entity->get('description') &&
                $source

            ) {

                $description = [];

                $clienteNome = $source->get('name');

                if (!$clienteNome) {

                    $clienteNome = trim(
                        ($source->get('firstName') ?: '') .
                        ' ' .
                        ($source->get('lastName') ?: '')
                    );
                }

                if ($clienteNome) {
                    $description[] = 'Cliente: ' . $clienteNome;
                }

                foreach ($this->getDescriptionPhoneNumbers($source) as $phoneNumber) {
                    $description[] = 'Telefono: ' . $phoneNumber;
                }

                if ($entity->get('noteCallCenter')) {
                    $description[] = 'Note Call Center: ' . $entity->get('noteCallCenter');
                }

                $entity->set(
                    'description',
                    implode("\n", $description)
                );
            }

            // ========================================
            // COLORI CALENDARIO (palette Okabe–Ito via AppuntamentoCalendarColor)
            // ========================================

            $calendarColor = (new AppuntamentoCalendarColor($this->entityManager))
                ->resolveColor($entity);

            if ($calendarColor !== null) {
                $entity->set('color', $calendarColor);
            }

            // ========================================
            // CREAZIONE LEAD AUTOMATICA (1.6.2)
            // ========================================
            //
            // REGOLA PRODUZIONE:
            // qualsiasi Appuntamento con status = Held genera
            // o aggiorna Lead. Il sottostato serve solo per
            // mappare Lead.status e NON blocca la creazione.
            //
            // ========================================

            if (

                $status === 'Held' &&
                $prospect

            ) {

                $leadSync = new LeadProspectSync($this->entityManager);

                $existingLead = $leadSync->findExistingLeadByProspect($prospect);

                $lead = $existingLead;

                $isNewLead = !$lead;

                // ========================================
                // MAPPING STATO LEAD (1.6.2)
                // ========================================

                $leadStatus = 'In Process';

                if ($sottostato === 'Pending') {

                    $leadStatus = 'In Process';

                } elseif ($sottostato === 'Non Interessato') {

                    $leadStatus = 'Dead';

                } elseif ($sottostato === 'Chiuso Positivamente') {

                    $leadStatus = 'Assegnato';
                }

                // ========================================
                // RECUPERO UTENTE ASSEGNATO
                // ========================================

                $assignedUsersIds = $entity->get('assignedUsersIds') ?: [];

                $leadAssignedUserId = null;

                if (!empty($assignedUsersIds)) {

                    $leadAssignedUserId = $assignedUsersIds[0];
                }

                // ========================================
                // CREA LEAD (scheletro) + SYNC COMPLETO 1.7.0
                // ========================================

                if (!$lead) {

                    $lead = $this->entityManager->createEntity('Lead');

                    $lead->set([
                        'status' => $leadStatus,
                        'assignedUserId' => $leadAssignedUserId,
                    ]);

                    $this->entityManager->saveEntity($lead);
                }

                if ($lead) {

                    $leadSync->syncLeadFromProspect(
                        $lead,
                        $prospect,
                        !$isNewLead
                    );

                    $lead->set('status', $leadStatus);

                    if ($leadAssignedUserId) {
                        $lead->set('assignedUserId', $leadAssignedUserId);
                    }

                    $this->entityManager->saveEntity($lead);
                }

                // ========================================
                // RELAZIONE APPUNTAMENTO → LEAD
                // ========================================

                $entity->set(
                    'parentType',
                    'Lead'
                );

                $entity->set(
                    'parentId',
                    $lead->getId()
                );

                // ========================================
                // FIX NOME LEAD
                // ========================================

                $leadName = $lead->get('name');

                if (!$leadName) {

                    $leadName = trim(
                        ($lead->get('firstName') ?: '') .
                        ' ' .
                        ($lead->get('lastName') ?: '')
                    );
                }

                if (!$leadName) {
                    $leadName = $lead->get('phoneNumber');
                }

                $entity->set(
                    'parentName',
                    $leadName
                );
            }

            // ========================================
            // NAMING (1.7.16) — PHP al posto della formula (api script azzerava name)
            // ========================================

            $nameBuilder = new AppuntamentoNameBuilder($this->entityManager);
            $builtName = $nameBuilder->build($entity);

            if ($builtName !== '') {
                $entity->set('name', $builtName);
            }

            // ========================================
            // FIX ASSEGNAZIONE ADMIN (Non Svolto / annullati)
            // Solo assignedUserId in beforeSave: assignedUsersIds qui
            // può causare fatal su Espo 10. Link multiple → afterSave.
            // ========================================

            if ($this->shouldReassignToAdmin($status, $sottostato, $esito)) {
                if ($status !== 'Not Held') {
                    $entity->set('status', 'Not Held');
                }

                $adminId = $this->resolveAdminUserId();

                if ($adminId) {
                    $entity->set('assignedUserId', $adminId);
                }
            }

            // ========================================
            // CRM-HOOK-005: ex GoogleCalendarSyncAfterGlobal (order 10)
            // ========================================

            if (!$options->get('isImport')) {
                if ($this->appuntamentoGoogleSync->shouldRemoveFromGoogleCalendar($entity)) {
                    $this->appuntamentoGoogleSync->handleNotHeldStatus($entity);
                }

                $this->appuntamentoGoogleSync->syncAssignedUserIdFromAssignedUsers($entity);
                $this->appuntamentoGoogleSync->handleConsultantChange($entity);
            }

        } catch (\Throwable $e) {
            error_log(
                '[Appuntamento GlobalLogic] ' . $e->getMessage() . ' in ' .
                $e->getFile() . ':' . $e->getLine()
            );

            throw $e;
        } finally {

            self::$processing = false;
        }
    }

    // ========================================
    // SYNC PROSPECT -> LEAD (1.6.1)
    // ========================================

    private function syncLeadFromProspect(
        Entity $lead,
        Entity $prospect
    ): void {
        (new LeadProspectSync($this->entityManager))
            ->syncLeadFromProspect($lead, $prospect, true);
    }

    // ========================================
    // SYNC FORNITORE / BRAND (1.6.4)
    // ========================================

    /** Complete explicit GDL agenda records; preserve lead relations and manual choices. */
    private function completeImportedAppointmentRelations(Entity $entity): void
    {
        $prospectId=$entity->get('prospectId');
        if ($prospectId && !$entity->get('parentId') && !$entity->get('parentType')) {
            $prospect=$this->entityManager->getEntityById('Prospect',$prospectId);
            if ($prospect) $entity->set(['parentType'=>'Prospect','parentId'=>$prospectId,'parentName'=>$prospect->get('name')]);
        }
        // A brand alone does not establish a call-center origin (e.g. personal referrals).
        if (!str_starts_with((string)$entity->get('description'),'Cliente:') ||
            !str_contains((string)$entity->get('description'),'Note Call Center:') ||
            !str_contains((string)$entity->get('noteCallCenter'),'Presenza:')) return;
        $brand=$entity->get('productBrandId')?$this->entityManager->getEntityById('ProductBrand',$entity->get('productBrandId')):null;
        $supplier=$entity->get('fornitorePartnerId')?$this->entityManager->getEntityById('FornitorePartner',$entity->get('fornitorePartnerId')):null;
        if (!$brand || $brand->get('name')!=='ARIEL' || !$supplier || $supplier->get('name')!=='GDL') return;
        if (!$entity->get('callCenter')) $entity->set('callCenter','ARIEL');
        if (!$entity->get('tipo') && $entity->get('callCenter')==='ARIEL') $entity->set('tipo',['Appuntamento Call Center']);
    }

    private function syncBrandPartnerFromCallCenter(Entity $entity): void
    {
        // Category belongs to the appointment; never inherit it from the prospect/lead.
        if (!$entity->isNew() && $entity->isAttributeChanged('callCenter') &&
            !$entity->isAttributeChanged('productCategoryId')) {
            $entity->set('productCategoryId', null);
            $entity->set('productCategoryName', null);
            $entity->set('lineaProdotto', null);
        }

        $callCenter = $entity->get('callCenter');
        if (!$callCenter) {
            return;
        }
        $brands = $this->entityManager->getRepository('ProductBrand')
            ->where(['name' => $callCenter])->limit(0, 2)->find();
        if (count($brands) !== 1) {
            return; // No unambiguous direct relation: preserve manual selection.
        }
        $brand = null;
        foreach ($brands as $item) { $brand = $item; }
        if (!$brand || !$brand->get('fornitorePartnerId')) {
            return;
        }
        $entity->set('productBrandId', $brand->getId());
        $entity->set('productBrandName', $brand->get('name'));
        $entity->set('fornitorePartnerId', $brand->get('fornitorePartnerId'));
        $entity->set('fornitorePartnerName', $brand->get('fornitorePartnerName'));
    }

    // ========================================
    // SET CAMPO SOLO SE VUOTO (1.6.1)
    // ========================================

    private function setLeadFieldIfEmpty(
        Entity $lead,
        string $field,
        $value
    ): void {

        if ($value === null || $value === '') {
            return;
        }

        if ($lead->get($field)) {
            return;
        }

        $lead->set(
            $field,
            $value
        );
    }

    private const DEFAULT_DURATION_SECONDS = 5400;

    // ========================================
    // DURATA DEFAULT 1h30 (1.7.3)
    // ========================================

    private function applyDefaultDurationOnCreate(Entity $entity): void
    {
        if (!$entity->isNew()) {
            return;
        }

        if ($entity->get('isAllDay')) {
            return;
        }

        $dateStart = $entity->get('dateStart');

        if (!$dateStart) {
            return;
        }

        $dateEnd = $this->addSecondsToDateTimeString(
            $dateStart,
            self::DEFAULT_DURATION_SECONDS
        );

        if (!$dateEnd) {
            return;
        }

        $entity->set('dateEnd', $dateEnd);
    }

    private function addSecondsToDateTimeString(string $dateTime, int $seconds): ?string
    {
        try {
            // Espo memorizza datetime in UTC: senza timezone esplicita
            // Date End poteva risultare spostato del fuso server.
            $dt = new \DateTimeImmutable($dateTime, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }

        return $dt->modify('+' . $seconds . ' seconds')->format('Y-m-d H:i:s');
    }

    // ========================================
    // DATA APPUNTAMENTO (1.7.2)
    // ========================================

    private function syncDataAppuntamentoFromDateStart(Entity $entity): void
    {
        if (!$entity->hasAttribute('dataAppuntamento')) {
            return;
        }

        $date = $entity->get('dateStartDate');

        if (!$date) {
            $dateStart = $entity->get('dateStart');

            if (is_string($dateStart) && strlen($dateStart) >= 10) {
                $date = substr($dateStart, 0, 10);
            }
        }

        if (!$date) {
            return;
        }

        $entity->set('dataAppuntamento', $date);
    }

    // =====================================================
    // CASCADE PARTNER / BRAND / CATEGORIA (2.2.0)
    // =====================================================

    private function normalizeProductCascade(Entity $entity): void
    {
        (new LineaProdottoCategorySync($this->entityManager))
            ->alignOnEntity($entity);

        if ($entity->get('productBrandId') && !$entity->get('fornitorePartnerId')) {
            $brand = $this->entityManager->getEntityById(
                'ProductBrand',
                $entity->get('productBrandId')
            );

            if ($brand && $brand->get('fornitorePartnerId')) {
                $entity->set(
                    'fornitorePartnerId',
                    $brand->get('fornitorePartnerId')
                );

                $entity->set(
                    'fornitorePartnerName',
                    $brand->get('fornitorePartnerName')
                );
            }
        }

        if (!$entity->get('productCategoryId')) {
            return;
        }

        $category = $this->entityManager->getEntityById(
            'ProductCategory',
            $entity->get('productCategoryId')
        );

        if (!$category) {
            return;
        }


        if (!$category->get('productBrandId')) {
            return;
        }

        if (
            $entity->get('productBrandName') === 'ARTEL' &&
            in_array($category->get('name'), ['CLIMATIZZATORI', 'CLIMATIZZAZIONE', 'CALDAIE A GAS', 'CALDAIE', 'BIOMASSA', 'STUFE', 'STUFE A PELLET', 'FOTOVOLTAICO'], true)
        ) {
            return;
        }

        if (
            $entity->get('productBrandId') &&
            $entity->get('productBrandId') !== $category->get('productBrandId')
        ) {
            $entity->set('productCategoryId', null);
            $entity->set('productCategoryName', null);

            return;
        }

        if (!$entity->get('productBrandId')) {
            $entity->set(
                'productBrandId',
                $category->get('productBrandId')
            );

            $entity->set(
                'productBrandName',
                $category->get('productBrandName')
            );
        }
    }

    private function resolveAdminUserId(): ?string
    {
        static $adminId = null;

        if ($adminId !== null) {
            return $adminId !== '' ? $adminId : null;
        }

        $admin = $this->entityManager
            ->getRDBRepository('User')
            ->where(['userName' => 'admin', 'isActive' => true])
            ->findOne();

        $adminId = $admin?->getId() ?? '1';

        return $adminId !== '' ? $adminId : null;
    }

    private function shouldReassignToAdmin(
        ?string $status,
        ?string $sottostato,
        mixed $esito
    ): bool {
        if ($status === 'Not Held') {
            return true;
        }

        if ($sottostato === 'Annullato') {
            return true;
        }

        if (is_string($esito) && str_starts_with($esito, 'Annullato')) {
            return true;
        }

        return false;
    }

    public function afterSave(Entity $entity, SaveOptions $options): void
    {
        if ($options->get('skipHooks')) {
            return;
        }

        if (self::$processing) {
            return;
        }

        self::$processing = true;

        try {
            $this->createCallFromRichiamo($entity, $options);
            $this->autoCreatePendingCall($entity, $options);
            $this->recalculateProvvigioniOnTaxiChange($entity, $options);
        } catch (\Throwable $e) {
            error_log(
                '[Appuntamento GlobalLogic afterSave] ' . $e->getMessage() . ' in ' .
                $e->getFile() . ':' . $e->getLine()
            );

            throw $e;
        } finally {
            self::$processing = false;
        }
    }

    private function createCallFromRichiamo(Entity $entity, SaveOptions $options): void
    {
        if ($options->get('isImport')) {
            return;
        }

        if ($options->get('skipAutoCreatePendingCall')) {
            return;
        }

        if ($entity->getEntityType() !== 'Appuntamento') {
            return;
        }

        if (!$entity->get('daRichiamare')) {
            return;
        }

        if (!$entity->get('dataRichiamo') || !$entity->get('richiamo')) {
            return;
        }

        if (
            !$entity->isNew()
            && !$entity->isAttributeChanged('daRichiamare')
            && !$entity->isAttributeChanged('dataRichiamo')
            && !$entity->isAttributeChanged('richiamo')
        ) {
            return;
        }

        try {
            $this->callCreator->createRichiamoIfNeeded($entity);
        } catch (\Throwable $e) {
            $this->log->error(
                'Auto-create Call richiamo per Appuntamento {id} fallita: {message}',
                [
                    'id' => $entity->getId(),
                    'message' => $e->getMessage(),
                    'exception' => $e,
                ]
            );
        }
    }

    private function autoCreatePendingCall(Entity $entity, SaveOptions $options): void
    {
        if ($options->get('isImport')) {
            return;
        }

        if ($options->get('skipAutoCreatePendingCall')) {
            return;
        }

        if ($entity->getEntityType() !== 'Appuntamento') {
            return;
        }

        try {
            $this->callCreator->createIfNeeded($entity);
        } catch (\Throwable $e) {
            $this->log->error(
                'Auto-create Call Pending per Appuntamento {id} fallita: {message}',
                [
                    'id' => $entity->getId(),
                    'message' => $e->getMessage(),
                    'exception' => $e,
                ]
            );
        }
    }

    private function recalculateProvvigioniOnTaxiChange(Entity $entity, SaveOptions $options): void
    {
        if ($options->get('silent') || $options->get('isImport')) {
            return;
        }

        if (!$entity->getId() || !$entity->isAttributeChanged('taxi')) {
            return;
        }

        $opportunities = $this->entityManager
            ->getRDBRepository('Opportunity')
            ->where(['appuntamentoId' => $entity->getId()])
            ->find();

        foreach ($opportunities as $opportunity) {
            $quotes = $this->entityManager
                ->getRDBRepository('Quote')
                ->where(['opportunityId' => $opportunity->getId()])
                ->find();

            foreach ($quotes as $quote) {
                try {
                    $this->provvigioneManager->recalculateAllForQuote($quote);
                } catch (\Throwable $e) {
                    error_log(
                        'RecalculateProvvigioniOnTaxiChange ['
                        . $entity->getId()
                        . ' / '
                        . $quote->getId()
                        . ']: '
                        . $e->getMessage()
                    );
                }
            }
        }
    }

}
