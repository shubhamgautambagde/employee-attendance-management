<?php
declare(strict_types=1);
/** Pure attendance math. All instants are UTC strings 'Y-m-d H:i:s'; shift wall-clock times are in $tz. */

function utcToLocal(string $utc, string $tz): DateTimeImmutable {
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($tz));
}
function localToUtc(string $local, string $tz): string {
    return (new DateTimeImmutable($local, new DateTimeZone($tz)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function nowUtc(): string { return gmdate('Y-m-d H:i:s'); }

/** Shift window [startUtc,endUtc,scheduledNetMinutes] for a local work date. end<=start means overnight. */
function shiftWindow(string $workDate, string $startTime, string $endTime, int $unpaidBreak, string $tz): array {
    $zone = new DateTimeZone($tz);
    $start = new DateTimeImmutable("$workDate $startTime", $zone);
    $end = new DateTimeImmutable("$workDate $endTime", $zone);
    if ($end <= $start) $end = $end->modify('+1 day');
    $gross = intdiv($end->getTimestamp() - $start->getTimestamp(), 60); // real elapsed minutes: DST-correct
    return [
        'start_utc' => $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'end_utc' => $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'gross_minutes' => $gross,
        'scheduled_net_minutes' => max(0, $gross - max(0, $unpaidBreak)),
        'overnight' => $end->format('Y-m-d') !== $workDate,
    ];
}

/**
 * Compute a day. $shift may be null (no assignment): then late/overtime are 0 and scheduled is 0.
 * late = minutes past (shift start + grace), 0 inside grace. worked = out-in-breaks (floor, never negative).
 * overtime = max(0, worked - scheduled net). early = minutes checked out before shift end.
 */
function computeDay(string $workDate, ?array $shift, string $inUtc, ?string $outUtc, int $breakMinutes, string $tz): array {
    $inTs = (new DateTimeImmutable($inUtc, new DateTimeZone('UTC')))->getTimestamp();
    $late = 0; $scheduled = 0; $early = 0; $window = null;
    if ($shift) {
        $window = shiftWindow($workDate, $shift['start_time'], $shift['end_time'], (int)$shift['unpaid_break_minutes'], $tz);
        $scheduled = $window['scheduled_net_minutes'];
        $startTs = (new DateTimeImmutable($window['start_utc'], new DateTimeZone('UTC')))->getTimestamp();
        $late = max(0, intdiv($inTs - $startTs, 60) - (int)$shift['grace_minutes']);
        if ($outUtc) {
            $endTs = (new DateTimeImmutable($window['end_utc'], new DateTimeZone('UTC')))->getTimestamp();
            $outTs = (new DateTimeImmutable($outUtc, new DateTimeZone('UTC')))->getTimestamp();
            $early = max(0, intdiv($endTs - $outTs, 60));
        }
    }
    $worked = 0;
    if ($outUtc) {
        $outTs = (new DateTimeImmutable($outUtc, new DateTimeZone('UTC')))->getTimestamp();
        $worked = max(0, intdiv($outTs - $inTs, 60) - max(0, $breakMinutes));
    }
    $overtime = $scheduled > 0 ? max(0, $worked - $scheduled) : 0;
    $status = !$outUtc ? 'open' : ($late > 0 ? 'late' : 'present');
    return ['worked_minutes'=>$worked,'late_minutes'=>$late,'overtime_minutes'=>$overtime,
            'early_minutes'=>$early,'scheduled_net_minutes'=>$scheduled,'status'=>$status,'window'=>$window];
}

function haversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $r = 6371000.0; $p1 = deg2rad($lat1); $p2 = deg2rad($lat2);
    $dp = deg2rad($lat2-$lat1); $dl = deg2rad($lng2-$lng1);
    $a = sin($dp/2)**2 + cos($p1)*cos($p2)*sin($dl/2)**2;
    return 2*$r*asin(min(1.0, sqrt($a)));
}
function fmtMinutes(int $m): string { return sprintf('%dh %02dm', intdiv($m,60), $m%60); }
function leaveDays(string $start, string $end): int {
    $s = new DateTimeImmutable($start); $e = new DateTimeImmutable($end);
    if ($e < $s) return 0;
    return (int)$s->diff($e)->days + 1;
}
