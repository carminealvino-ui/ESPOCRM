<?php
declare(strict_types=1);
namespace Espo\Custom\Services;

/** Calendar and monetary rules, independent of persistence and server timezone. */
final class ArielInvoicePolicy
{
    public const MATURITY_CUTOVER = '2026-06-01';
    public static function date(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) return null;
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $d && $d->format('Y-m-d') === $value ? $value : null;
    }
    public static function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Rome')))->format('Y-m-d');
    }
    public static function blocked(array $q): bool
    {
        return !empty($q['bloccoOrdineAriel']) || ($q['status'] ?? '') === 'Invalido'
            || in_array($q['statoContratto'] ?? '', ['Sospeso','Annullato','Recesso'], true)
            || (!empty($q['finanziamento']) && in_array($q['statoFinanziamento'] ?? '', ['Respinto','Annullato'], true));
    }
    public static function maturity(array $q, ?string $today = null): ?string
    {
        if (self::blocked($q)) return null;
        $today ??= self::today();
        $cession=self::date($q['dataAccettazioneCessione']??null);
        if ($cession) return $cession <= $today ? $cession : null;
        $signed = self::date($q['dateQuoted'] ?? null);
        // Historical contracts belong to the sale month; calendar() schedules
        // liquidation in the following month, regardless of deposit/installation.
        if ($signed && $signed < ProvvigioneAccrual::ARIEL_2026_CUTOVER) {
            return $signed <= $today && ($q['status'] ?? '') !== 'Bozza' ? $signed : null;
        }
        $events = [];
        $installation = self::date($q['dataInstallazione'] ?? null) ?: self::date($q['dataAttivazione'] ?? null);
        $installed = ($q['status'] ?? '') === 'Installato' || in_array($q['statoContratto'] ?? '', ['Installato','Chiuso'], true);
        $scheduled = ($q['status'] ?? '') === 'Appuntamento fissato' || in_array($q['statoContratto'] ?? '', ['Appuntamento fissato','Appuntamento Fissato'], true);
        if ($installation && $installation <= $today && ($installed || $scheduled)) $events[] = $installation;
        // User instruction: the contract date is always the reference for deposits.
        $total = $q['importoContratto'] ?? $q['grandTotalAmount'] ?? null;
        $deposit = $q['importoCaparra'] ?? null;
        if ($signed && $signed <= $today && is_numeric($total) && is_numeric($deposit)) {
            $totalCents = (int) round((float)$total * 100);
            $depositCents = (int) round((float)$deposit * 100);
            if ($totalCents > 0 && $depositCents * 100 >= $totalCents * 15) $events[] = $signed;
        }
        sort($events);
        return $events[0] ?? null;
    }
    public static function calendar(string $month): array
    {
        if (!self::date($month)) throw new \InvalidArgumentException('Mese non valido');
        $d = (new \DateTimeImmutable($month))->modify('first day of next month');
        return ['meseLiquidazione'=>$d->format('Y-m-01'), 'arielDataCaricamento'=>$d->format('Y-m-01'),
            'arielDataConfermaPrevista'=>$d->format('Y-m-01'), 'arielDataPagamentoPrevista'=>self::paymentDay($d->format('Y-m-01'))];
    }
    public static function paymentDay(string $liquidationMonth): string
    {
        if (!self::date($liquidationMonth)) throw new \InvalidArgumentException('Mese non valido');
        $d = new \DateTimeImmutable(substr($liquidationMonth,0,7).'-15');
        $year = (int)$d->format('Y');
        // Gregorian computus, without requiring the optional calendar extension.
        $a = $year % 19; $b = intdiv($year,100); $c = $year % 100;
        $h = (19*$a+$b-intdiv($b,4)-intdiv($b-intdiv($b+8,25)+1,3)+15)%30;
        $l = (32+2*($b%4)+2*intdiv($c,4)-$h-($c%4))%7;
        $m = intdiv($a+11*$h+22*$l,451);
        $easter = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year,
            intdiv($h+$l-7*$m+114,31), ($h+$l-7*$m+114)%31+1));
        $easterMonday = $easter->modify('+1 day')->format('Y-m-d');
        $holidays = ['01-01','01-06','04-25','05-01','06-02','08-15','11-01','12-08','12-25','12-26'];
        while ((int)$d->format('N') >= 6 || in_array($d->format('m-d'),$holidays,true)
            || $d->format('Y-m-d') === $easterMonday) $d = $d->modify('+1 day');
        return $d->format('Y-m-d');
    }
    public static function settlement(int $grossPlus, int $grossMinus): array
    {
        if ($grossPlus < 0 || $grossMinus < 0) throw new \InvalidArgumentException('Contatori non validi');
        $net = $grossPlus - $grossMinus;
        $positive = max(0,$net);
        // Tier awards are cumulative with commissions, not with lower tiers.
        $award = $positive >= 500000 ? 50000 : ($positive >= 350000 ? 35000 : ($positive >= 250000 ? 25000 : 0));
        return ['arielPlusLordo'=>$grossPlus/100, 'arielMinusLordo'=>$grossMinus/100,
            'arielCompensato'=>min($grossPlus,$grossMinus)/100, 'arielSaldoMinusPlus'=>$net/100,
            'arielProvvigionePlus'=>round($positive*35/100)/100,
            'arielAddebitoMinus'=>-round(max(0,-$net)*35/100)/100, 'arielPremioProduzione'=>$award/100];
    }
}
