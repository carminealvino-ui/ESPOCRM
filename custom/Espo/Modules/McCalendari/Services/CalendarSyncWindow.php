<?php
namespace Espo\Modules\McCalendari\Services;
final class CalendarSyncWindow
{
    public static function bounds(?\DateTimeImmutable $now=null): array
    {
        $now ??= new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        return [$now->modify('-1 year'),$now->modify('+5 years')];
    }
    public static function chunks(string $provider,\DateTimeImmutable $from,\DateTimeImmutable $to): array
    {
        if($provider!=='outlook')return [[$from,$to]];
        $out=[];for($start=$from;$start<$to;$start=$end){$end=$start->modify('+1 year');if($end>$to)$end=$to;$out[]=[$start,$end];}return $out;
    }
}
