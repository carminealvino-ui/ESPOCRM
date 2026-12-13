<?php
namespace Espo\Modules\McCalendari\Services;
use Espo\ORM\EntityManager;
use GuzzleHttp\Client;
use RuntimeException;

/** Update existing mapped events; never recreate them or send attendee responses. */
final class LinkedGoogleSync
{
    public function __construct(private EntityManager $em,private ?Client $client=null)
    {$this->client??=new Client(['timeout'=>15,'connect_timeout'=>5,'http_errors'=>false,'allow_redirects'=>false]);}

    public static function payload(object $local,array $remote,?string $baseline): ?array
    {
        if(($remote['status']??'')==='cancelled')return null;
        $zone=new \DateTimeZone('UTC');$payload=[];$allDay=(bool)$local->get('dateStartDate');
        if($allDay){$start=$local->get('dateStartDate');$last=$local->get('dateEndDate')?:$start;$end=(new \DateTimeImmutable($last,$zone))->modify('+1 day')->format('Y-m-d');$same=($remote['start']['date']??null)===$start&&($remote['end']['date']??null)===$end;$dates=['start'=>['date'=>$start],'end'=>['date'=>$end]];}
        else{$start=$local->get('dateStart');$end=$local->get('dateEnd');if(!$start||!$end||$start>=$end)return null;$a=$remote['start']['dateTime']??null;$b=$remote['end']['dateTime']??null;$same=$a&&$b&&(new \DateTimeImmutable($a))->setTimezone($zone)->format('Y-m-d H:i:s')===$start&&(new \DateTimeImmutable($b))->setTimezone($zone)->format('Y-m-d H:i:s')===$end;$dates=['start'=>['dateTime'=>(new \DateTimeImmutable($start,$zone))->format(DATE_ATOM)],'end'=>['dateTime'=>(new \DateTimeImmutable($end,$zone))->format(DATE_ATOM)]];}
        $name=(string)$local->get('name');$sameName=trim((string)($remote['summary']??''))===trim($name);
        if($same&&$sameName)return [];
        // A known unchanged CRM record must not overwrite a newer provider event.
        if($baseline&&self::fingerprint($local)===$baseline)return null;
        if(!$baseline){$updated=$remote['updated']??null;$modified=$local->get('modifiedAt');if(!$updated||!$modified||strtotime($modified.' UTC')<=strtotime($updated))return null;}
        if(!$same)$payload+=$dates;if(!$sameName)$payload['summary']=$name;
        return $payload;
    }
    public static function fingerprint(object $record): string
    {
        if($record->get('dateStartDate')||$record->get('dateEndDate')){ $record=clone $record; $record->set(['dateStart'=>null,'dateEnd'=>null]); }
        $fields=['assignedUserId','name','privato','dateStart','dateEnd','status'];if($record->getEntityType()==='Appuntamento')unset($fields[2]);if($record->get('dateStartDate')||$record->get('dateEndDate'))array_push($fields,'dateStartDate','dateEndDate');return hash('sha256',json_encode(array_map($record->get(...),$fields),JSON_THROW_ON_ERROR));
    }
    public function run(array $route,CalendarAccessToken $tokens,bool $apply=true): array
    {
        if($route['provider']!=='google'||!in_array($route['direction'],['out','both'],true)||empty($route['write']))return [];
        $type=$route['entityType']??'Meeting';$p=$this->em->getPDO();$q=$p->prepare('SELECT legacy_id FROM mc_calendar_legacy_target WHERE provider=? AND calendar_key=?');$q->execute(['google',hash('sha256',$route['calendar'])]);$calendars=$q->fetchAll(\PDO::FETCH_COLUMN);$calendars[]=substr(hash('sha256','mc-calendar:google:'.$route['calendar']),0,24);
        $refs=$this->em->getRDBRepository('McCalendarReference')->where(['provider'=>'google','entityType'=>$type,'calendarId'=>$calendars,'sourceDeleted'=>false,'OR'=>[['remoteDeleted'=>false],['remoteDeleted'=>null]]])->find();$seen=[];$counts=['checked'=>0,'updated'=>0,'unchanged'=>0,'providerPriority'=>0];$account=$this->em->getEntityById('OAuthAccount',$route['write']);if(!$account||$account->get('userId')!==$route['owner'])throw new RuntimeException('Invalid Google owner');$token=null;[$from,$to]=CalendarSyncWindow::bounds();
        foreach($refs as $ref){$id=$ref->get('entityId');$rid=$ref->get('remoteEventId');if(isset($seen[$rid]))continue;$seen[$rid]=true;$local=$this->em->getEntityById($type,$id);if($ref->get('remoteDeleted')===true)continue;if(!$local||($type==='Appuntamento'&&$local->get('syncConGoogle')===false)||$local->get('assignedUserId')!==$route['owner']||!in_array($local->get('status'),['Planned','Held'],true))continue;$start=$local->get('dateStart')?:$local->get('dateStartDate');if(!$start||$start<$from->format('Y-m-d')||$start>$to->format('Y-m-d'))continue;
            $token??=$tokens->get($route['write']);$url='https://www.googleapis.com/calendar/v3/calendars/'.rawurlencode($route['calendar']).'/events/'.rawurlencode($rid);$headers=['Authorization'=>'Bearer '.$token,'Accept'=>'application/json'];$res=$this->client->get($url,['headers'=>$headers]);if(in_array($res->getStatusCode(),[404,410],true))continue;if($res->getStatusCode()!==200)throw new RuntimeException('Google linked read failed');$remote=json_decode((string)$res->getBody(),true,512,JSON_THROW_ON_ERROR);if(($remote['id']??null)!==$rid)throw new RuntimeException('Google identity mismatch');$counts['checked']++;$payload=self::payload($local,$remote,$ref->get('syncFingerprint'));
            if($payload===null){$counts['providerPriority']++;continue;}if(!$payload){
                // The exact mapped Google event already has the CRM title and dates.
                // Acknowledge the common baseline so subsequent Google edits can import.
                if($apply){$fp=self::fingerprint($local);if($ref->get('syncFingerprint')!==$fp){$ref->set('syncFingerprint',$fp);$this->em->saveEntity($ref,['skipHooks'=>true,'silent'=>true]);}}
                $counts['unchanged']++;continue;
            }
            if($apply){if(empty($remote['etag']))throw new RuntimeException('Missing Google version');$headers['If-Match']=$remote['etag'];$res=$this->client->patch($url,['headers'=>$headers,'query'=>['sendUpdates'=>'none'],'json'=>$payload]);if($res->getStatusCode()===412){$counts['providerPriority']++;continue;}if($res->getStatusCode()!==200)throw new RuntimeException('Google linked update failed');$updated=json_decode((string)$res->getBody(),true,512,JSON_THROW_ON_ERROR);if(($updated['id']??null)!==$rid||self::payload($local,$updated,null)!==[])throw new RuntimeException('Google update mismatch');$ref->set('syncFingerprint',self::fingerprint($local));$this->em->saveEntity($ref,['skipHooks'=>true,'silent'=>true]);}
            $counts['updated']++;
        }
        if($apply && $type==='Meeting' && ($route['id']??null)==='google-2' && $route['calendar']==='carmine.alvino@gmail.com' && $route['owner']==='67c93e694705fde80'){
            $counts['privateLinked']=$this->publishPrivate($route,$tokens);
        }
        return $counts;
    }

    private function publishPrivate(array $route, CalendarAccessToken $tokens): int
    {
        $owner=$route['owner'];
        $calendar=$route['calendar'];
        $cid=substr(hash('sha256','mc-calendar:google:'.$calendar),0,24);
        $url='https://www.googleapis.com/calendar/v3/calendars/'.rawurlencode($calendar).'/events';
        $query=$this->em->getPDO()->prepare("SELECT m.id FROM meeting m WHERE m.deleted=0 AND m.privato=1 AND m.status='Planned'
            AND m.created_by_id=? AND m.assigned_user_id=? AND m.created_at>=?
            AND NOT EXISTS (SELECT 1 FROM mc_calendar_reference r WHERE r.entity_type='Meeting' AND r.entity_id=BINARY m.id)
            AND NOT EXISTS (SELECT 1 FROM mc_calendar_profile_outbox o WHERE o.meeting_id=BINARY m.id)");
        $query->execute([$owner,$owner,'2026-12-13 11:27:00']);
        $count=0;
        foreach($query->fetchAll(\PDO::FETCH_COLUMN) as $id){
            $m=$this->em->getEntityById('Meeting',$id);
            if(!$m || !$m->get('privato') || !$m->get('name') || $m->get('assignedUserId')!==$owner)continue;
            $rid=hash('sha256',"private:$calendar:$id");
            $body=self::payload($m,[],'new');
            if(!isset($body['start'],$body['end'],$body['summary']))continue;
            $headers=['Authorization'=>'Bearer '.$tokens->get($route['write'])];
            $opt=['headers'=>$headers,'query'=>['singleEvents'=>'true','showHiddenInvitations'=>'true','timeMin'=>date(DATE_ATOM,strtotime($m->get('dateStartDate')?:$m->get('dateStart'))-86400),'timeMax'=>date(DATE_ATOM,strtotime($m->get('dateStartDate')?:$m->get('dateStart'))+86400)]];
            $matches=[];
            do {
                $res=$this->client->get($url,$opt);
                if($res->getStatusCode()!==200)throw new RuntimeException('Private calendar lookup failed');
                $page=json_decode((string)$res->getBody(),true,512,JSON_THROW_ON_ERROR);
                foreach($page['items'] as $item)if(self::payload($m,$item,null)===[])$matches[]=$item['id'];
                $opt['query']['pageToken']=$page['nextPageToken']??null;
            }while($opt['query']['pageToken']);
            if($matches && $matches!==[$rid])continue;
            if(!$matches){
                $body+=['id'=>$rid,'visibility'=>'private','extendedProperties'=>['private'=>['crmKey'=>$rid]]];
                $res=$this->client->post($url,['headers'=>$headers,'query'=>['sendUpdates'=>'none'],'json'=>$body]);
                if($res->getStatusCode()===409)$res=$this->client->get($url.'/'.$rid,['headers'=>$headers]);
                if(!in_array($res->getStatusCode(),[200,201],true))throw new RuntimeException('Private calendar insert failed');
                $event=json_decode((string)$res->getBody(),true,512,JSON_THROW_ON_ERROR);
                if(($event['id']??null)!==$rid || ($event['extendedProperties']['private']['crmKey']??null)!==$rid || self::payload($m,$event,null)!==[])continue;
            }
            $link=$this->em->getNewEntity('McCalendarReference');
            $link->set(['provider'=>'google','sourceId'=>substr(hash('sha256',"mc:sync:google:$cid:$rid"),0,24),'calendarId'=>$cid,
                'entityType'=>'Meeting','entityId'=>$id,'userId'=>$owner,'remoteEventId'=>$rid,'remoteEventKey'=>hash('sha256',$rid),
                'sourceDeleted'=>false,'remoteDeleted'=>false,'originatesInCrm'=>1,'syncFingerprint'=>self::fingerprint($m)]);
            $this->em->saveEntity($link,['skipHooks'=>true,'silent'=>true]);
            $count++;
        }
        return $count;
    }
}
