<?php
declare(strict_types=1);
require __DIR__.'/routes.php';
if(realpath(getcwd())!==realpath(__DIR__.'/../..'))exit(1);
require 'bootstrap.php';
$app=new Espo\Core\Application();$app->setupSystemUser();
$c=$app->getContainer();$em=$c->get('entityManager');$p=$em->getPDO();


$apply=in_array('--apply',$argv,true);
$lock=fopen('data/mc-calendar-worker.lock','c');
if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) {
    echo gmdate(DATE_ATOM)." MC_CALENDAR_BUSY\n";
    exit(0);
}
$f=$app->getInjectableFactory();
$read=$f->create(Espo\Modules\McCalendari\Services\OAuthCalendarReader::class);
$tokens=$f->create(Espo\Modules\McCalendari\Services\CalendarAccessToken::class);
$events=$f->create(Espo\Modules\McCalendari\Services\CalendarEventReader::class);
$reconcile=$f->create(Espo\Modules\McCalendari\Services\CalendarReconciler::class);
[$from,$to]=Espo\Modules\McCalendari\Services\CalendarSyncWindow::bounds();
$route=mcRoutes()[getenv('MC_ROUTE_ID')]??throw new RuntimeException('Unknown route');
$leg=basename(__FILE__,'.php');
if(!in_array($route['direction'],[$leg,'both'],true))throw new RuntimeException('Disabled direction');
$owner=$route['owner'];$routeId=$route['binding'];$calendar=$route['calendar'];
$q=$p->prepare('SELECT legacy_id FROM mc_calendar_legacy_target WHERE provider=? AND calendar_key=?');
$q->execute([$route['provider'],hash('sha256',$calendar)]);
$legacyCalendarIds=$q->fetchAll(PDO::FETCH_COLUMN);

$failed=false;foreach([$route['provider']] as $provider){
$phase='account';
    try {
        $account=$em->getEntityById('OAuthAccount',$route['read']);
        if(!$account||$account->get('userId')!==$owner||!$account->getRefreshToken())throw new RuntimeException('Calendar account unavailable.');
        $id=$account->getId();
        $phase='pages';
        $indexed=[];
        foreach(Espo\Modules\McCalendari\Services\CalendarSyncWindow::chunks($provider,$from,$to) as [$windowFrom,$windowTo]){
            $cursor=null;$seen=[];$pages=0;
            do {
                if (++$pages>64 || ($cursor!==null && isset($seen[$cursor]))) throw new RuntimeException('Calendar pagination incomplete.');
                if ($cursor!==null) $seen[$cursor]=true;
                $result=$read->readPage($provider,$id,$owner,$calendar,$windowFrom,$windowTo,null,$cursor);
                foreach($result['events'] as $entry){if(empty($entry['id']))throw new RuntimeException('Missing event identity');$indexed[$entry['id']]=$entry;}
                $cursor=$result['next'];
            } while($cursor!==null);
        }
        $items=array_values($indexed);
        $phase='reconcile';
        $counts=['read'=>count($items),'occurrences'=>0];
        $remoteIds=[];
        $mapped=$p->prepare('SELECT write_key,remote_id FROM mc_calendar_profile_outbox WHERE provider=? AND profile_id=?');
        $mapped->execute([$provider,$routeId]);
        $outboundIds=[];$outboundKeys=[];
        while($row=$mapped->fetch(PDO::FETCH_ASSOC)){
            if($row['remote_id'])$outboundIds[$row['remote_id']]=true;
            $outboundKeys[$row['write_key']]=true;
            if($provider==='google')$outboundIds['mct'.$row['write_key']]=true;
        }
        $type=$route['entityType']??'Meeting';
        if($type==='Appuntamento'){
            $shared=$p->prepare('SELECT write_key FROM mc_google_appointment WHERE calendar_key=?');
            $shared->execute([hash('sha256',$calendar)]);
            foreach($shared->fetchAll(PDO::FETCH_COLUMN) as $key)$outboundIds['mct'.$key]=true;
        }
        $calendarKey=substr(hash('sha256','mc-calendar:'.$provider.':'.$calendar),0,24);
        foreach($items as $item) {
            $eventId=$item['id']??'';
            $transaction=$item['transactionId']??'';
            $title=$item['summary']??$item['subject']??'';
            if(isset($outboundIds[$eventId]) || isset($outboundKeys[$transaction])){
                $counts['outboundIgnored']=($counts['outboundIgnored']??0)+1;
                continue;
            }
            $data=$events->normalize($provider,$item,true);
            if(isset($item['recurringEventId'])||in_array($item['type']??'',['occurrence','exception'],true)) $counts['occurrences']++;
            if(!$apply)continue;
            $remoteIds[$data['remoteId']]=true;
            if ($route['updateLinked'] ?? false) {
                    $result = $reconcile->applyMonitored($route, $calendarKey, $legacyCalendarIds, $item, $tokens);
                    $counts[$result] = ($counts[$result] ?? 0) + 1;
                    continue;
                }
                foreach($legacyCalendarIds as $legacyCalendar){
                $legacy=$f->create(Espo\Modules\McCalendari\Services\EventReferenceResolver::class)->resolve($provider,$legacyCalendar,$item['id']);
                if($legacy['status']!=='unknown'){$counts['legacy_'.$legacy['status']]=1+($counts['legacy_'.$legacy['status']]??0);continue 2;}
            }
            $result=$reconcile->apply($provider,$calendarKey,$owner,$item,$type);
            $counts[$result]=($counts[$result]??0)+1;
        }
        if ($apply) {
            $phase='verify-missing-events';
            $http=new GuzzleHttp\Client(['timeout'=>12,'connect_timeout'=>5,'allow_redirects'=>false,'http_errors'=>false]);
            $token=$tokens->get($id);
            $base=$provider==='google'
                ? 'https://www.googleapis.com/calendar/v3/calendars/'.rawurlencode($calendar).'/events/'
                : 'https://graph.microsoft.com/v1.0/me/calendars/'.rawurlencode($calendar).'/events/';
            $active=$em->getRDBRepository('McCalendarReference')->where([
                'provider'=>$provider,'entityType'=>$type,'userId'=>$owner,'calendarId'=>$calendarKey,'remoteDeleted'=>0,'syncFingerprint!='=>null,
            ])->find();
            foreach($active as $ref) {
                $remoteId=$ref->get('remoteEventId');
                if(isset($remoteIds[$remoteId]))continue;
                $meeting=$em->getEntityById($type,$ref->get('entityId'));
                if(!$meeting)continue;
                $start=$meeting->get('dateStart') ?? ($meeting->get('dateStartDate').' 00:00:00');
                $lastDay=$meeting->get('dateEndDate');
                $end=$meeting->get('dateEnd') ?? ($lastDay ? (new DateTimeImmutable($lastDay))->modify('+1 day')->format('Y-m-d H:i:s') : '');
                if($end <= $from->format('Y-m-d H:i:s') || $start >= $to->format('Y-m-d H:i:s'))continue;
                $response=$http->get($base.rawurlencode($remoteId),['headers'=>[
                    'Authorization'=>'Bearer '.$token,'Prefer'=>'outlook.timezone="UTC"',
                ]]);
                $status=$response->getStatusCode();
                if($status===200) {
                    $item=json_decode((string)$response->getBody(),true,512,JSON_THROW_ON_ERROR);
                    if(($item['id']??null)!==$remoteId)throw new RuntimeException('Calendar event identity changed.');
                } elseif($status===404 || ($provider==='google' && $status===410)) {
                    $item=['id'=>$remoteId]+($provider==='google'?['status'=>'cancelled']:['@removed'=>['reason'=>'deleted']]);
                } else {
                    throw new RuntimeException('Cannot confirm missing calendar event.');
                }
                if ($route['updateLinked'] ?? false) {
                    $result = $reconcile->applyMonitored($route, $calendarKey, $legacyCalendarIds, $item, $tokens);
                    $counts[$result] = ($counts[$result] ?? 0) + 1;
                    continue;
                }
                foreach($legacyCalendarIds as $legacyCalendar){
                $legacy=$f->create(Espo\Modules\McCalendari\Services\EventReferenceResolver::class)->resolve($provider,$legacyCalendar,$item['id']);
                if($legacy['status']!=='unknown'){$counts['legacy_'.$legacy['status']]=1+($counts['legacy_'.$legacy['status']]??0);continue 2;}
            }
            $result=$reconcile->apply($provider,$calendarKey,$owner,$item,$type);
                $counts[$result]=($counts[$result]??0)+1;
            }
        }
        echo gmdate(DATE_ATOM)." provider=$provider mode=".($apply?'APPLY':'DRY_RUN')." ".json_encode($counts,JSON_THROW_ON_ERROR).PHP_EOL;
    } catch(Throwable $e) {
        echo gmdate(DATE_ATOM)." provider=$provider phase=$phase failure=".get_class($e).PHP_EOL;
        $failed=true;
    }
}
exit($failed?1:0);





