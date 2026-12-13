<?php
declare(strict_types=1);
require __DIR__.'/routes.php';
if(realpath(getcwd())!==realpath(__DIR__.'/../..'))exit(1);
require 'bootstrap.php';
$app=new Espo\Core\Application();$app->setupSystemUser();
$c=$app->getContainer();$em=$c->get('entityManager');$p=$em->getPDO();


$route=mcRoutes()[getenv('MC_ROUTE_ID')]??throw new RuntimeException('Unknown route');
$leg=basename(__FILE__,'.php');
if(!in_array($route['direction'],[$leg,'both'],true))throw new RuntimeException('Disabled direction');
$owner=$route['owner'];$routeId=$route['binding'];$calendar=$route['calendar'];
$q=$p->prepare('SELECT legacy_id FROM mc_calendar_legacy_target WHERE provider=? AND calendar_key=?');
$q->execute([$route['provider'],hash('sha256',$calendar)]);
$legacyCalendarIds=$q->fetchAll(PDO::FETCH_COLUMN);


$providers=[
 'google'=>['Google','https://oauth2.googleapis.com/token','https://www.googleapis.com/auth/calendar.events.owned'],
 'outlook'=>['Outlook','https://login.microsoftonline.com/common/oauth2/v2.0/token','https://graph.microsoft.com/Calendars.ReadWrite'],
];

$lock=fopen('data/mc-calendar-worker.lock','c');
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){echo "OUTBOUND_BUSY\n";exit(0);}
if(($argv[1]??null)==='--apply' && $route['provider']==='google'){
    $factory=$app->getInjectableFactory();
    $linked=$factory->create(Espo\Modules\McCalendari\Services\LinkedGoogleSync::class);
    $result=$linked->run($route,$factory->create(Espo\Modules\McCalendari\Services\CalendarAccessToken::class));
    echo gmdate(DATE_ATOM).' google linked '.json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
}
if (($route['entityType']??'Meeting')==='Appuntamento'){
    $export=new Espo\Modules\McCalendari\Services\AppointmentExport($em);
    if(($argv[1]??null)==='--register'){
        $record=$em->getEntityById('Appuntamento',$argv[2]??'');
        if(!$record)throw new RuntimeException('Appointment unavailable');
        $export->enroll($record,$route);
    }elseif(($argv[1]??null)==='--apply'){
        $export->run($route,$app->getInjectableFactory()->create(Espo\Modules\McCalendari\Services\CalendarAccessToken::class));
    }
    exit;
}
if (($argv[1]??null)==='--register') {
    if (count($argv)!==3 || !preg_match('/^[a-z0-9]{17,24}$/D',$argv[2])) throw new RuntimeException('Invalid test Meeting ID.');
    $meeting=$em->getEntityById('Meeting',$argv[2]);
    if (!$meeting || $meeting->get('assignedUserId')!==$owner || !$meeting->get('privato') ||
        
        $meeting->get('status')!=='Planned' || $meeting->get('isAllDay')) {
        throw new RuntimeException('Only a private timed staging test Meeting can be enrolled.');
    }
    $imported=$p->prepare('SELECT COUNT(*) FROM mc_calendar_reference WHERE provider=? AND entity_id=? AND entity_type=? AND deleted=0');
    $imported->execute([$route['provider'],$meeting->getId(),'Meeting']);
    if($imported->fetchColumn())throw new RuntimeException('Existing remote reference requires reconciliation');
    $insert=$p->prepare('INSERT INTO mc_calendar_profile_outbox(profile_id,meeting_id,provider,write_key) VALUES (?,?,?,?)
        ON DUPLICATE KEY UPDATE meeting_id=meeting_id');
    $p->beginTransaction();
    try {
        $insert->execute([$routeId,$meeting->getId(),$route['provider'],bin2hex(random_bytes(16))]);
        $p->commit();
    } catch(Throwable $e){$p->rollBack();throw $e;}
    echo "OUTBOUND_ENROLLED\n";
    exit(0);
}
if(($argv[1]??null)!=='--apply'){
    echo "OUTBOUND_QUEUED_ROWS=".$p->query('SELECT COUNT(*) FROM mc_calendar_profile_outbox WHERE removed=0')->fetchColumn().PHP_EOL;
    exit(0);
}
$only=$route['provider'];
if($only!==null&&!isset($providers[$only]))throw new RuntimeException('Invalid test provider filter.');
$f=$app->getInjectableFactory();
$tokens=$f->create(Espo\Modules\McCalendari\Services\CalendarAccessToken::class);
$writer=new Espo\Modules\McCalendari\Services\CalendarOutbound();
$save=$p->prepare('UPDATE mc_calendar_profile_outbox SET remote_id=?, last_fingerprint=?, removed=? WHERE meeting_id=? AND provider=? AND profile_id=?');
$select=$p->prepare('SELECT meeting_id,provider,write_key,remote_id,last_fingerprint FROM mc_calendar_profile_outbox WHERE removed=0 AND profile_id=? AND provider=? ORDER BY meeting_id');$select->execute([$routeId,$only]);$rows=$select->fetchAll(PDO::FETCH_ASSOC);
$failures=0;
$accounts=[];
foreach($rows as $row){
    $provider=$row['provider'];
    if($only!==null&&$provider!==$only)continue;
    try {
        [$name,$endpoint,$scope]=$providers[$provider]??throw new RuntimeException('Unknown provider.');
        if(!array_key_exists($provider,$accounts)){
            $candidate=$em->getEntityById('OAuthAccount',$route['write']);
            $profile=$candidate?->getProvider();
            if(!$profile || !$profile->isActive() || $profile->getTokenEndpoint()!==$endpoint ||
               !in_array($scope,$profile->getScopes(),true) || $candidate->get('userId')!==$owner)throw new RuntimeException('Write binding unavailable.');
            $accounts[$provider]=$candidate;
        }
        $account=$accounts[$provider];
        if(!$account||!$account->getRefreshToken())throw new RuntimeException('Write consent unavailable.');
        $meeting=$em->getEntityById('Meeting',$row['meeting_id']);
        if($meeting&&($meeting->get('assignedUserId')!==$owner || !$meeting->get('privato') ||
             $meeting->get('isAllDay'))) {
            throw new RuntimeException('Meeting no longer eligible for test sync.');
        }
        $remote=$row['remote_id'];
        if($remote){
            $resolver=$f->create(Espo\Modules\McCalendari\Services\EventReferenceResolver::class);
            foreach(array_merge($legacyCalendarIds,[substr(hash('sha256','mc-calendar:'.$provider.':'.$calendar),0,24)]) as $identity){
                $match=$resolver->resolve($provider,$identity,$remote);
                if($match['status']!=='unknown' && ($match['status']!=='linked'||$match['entityType']!=='Meeting'||$match['entityId']!==$row['meeting_id']))throw new RuntimeException('Calendar identity requires review.');
            }
        }

        if(!$meeting||$meeting->get('status')==='Not Held'){
            if($remote)$writer->apply($provider,$calendar,$tokens->get($account->getId()),'delete',$row['write_key'],$remote);
            $save->execute([$remote,$row['last_fingerprint'],1,$row['meeting_id'],$provider,$routeId]);
            echo gmdate(DATE_ATOM)." $provider deleted\n";
            continue;
        }
        if($meeting->get('status')!=='Planned'||!$meeting->get('dateStart')||!$meeting->get('dateEnd'))throw new RuntimeException('Invalid test meeting status or dates.');
        $timeZone=new DateTimeZone('UTC');
        $start=new DateTimeImmutable($meeting->get('dateStart'),$timeZone);
        $end=new DateTimeImmutable($meeting->get('dateEnd'),$timeZone);
        $fingerprint=hash('sha256',$start->format(DATE_ATOM).'|'.$end->format(DATE_ATOM));
        if($remote && $row['last_fingerprint']===$fingerprint)continue;
        $token=$tokens->get($account->getId());
        $created=!$remote;
        if($created){
            $remote=$writer->apply($provider,$calendar,$token,'create',$row['write_key'],null,$start,$end);
            $save->execute([$remote,null,0,$row['meeting_id'],$provider,$routeId]);
        }
        // Reapply the current dates if a retry recovered an earlier successful create.
        $writer->apply($provider,$calendar,$token,'update',$row['write_key'],$remote,$start,$end);
        $save->execute([$remote,$fingerprint,0,$row['meeting_id'],$provider,$routeId]);
        echo gmdate(DATE_ATOM)." $provider ".($created?'created':'updated').PHP_EOL;
    } catch(Throwable $e) {
        $failures++;
        $message=$e instanceof RuntimeException && preg_match('/^[a-zA-Z0-9 .-]+$/D',$e->getMessage())?$e->getMessage():get_class($e);
        echo gmdate(DATE_ATOM)." $provider failed: $message\n";
    }
}
exit($failures?1:0);


