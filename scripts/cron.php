<?php
declare(strict_types=1);
// Daily cron (CLI only): flag stale open shifts in the audit log. Never fabricates a check-out.
// cPanel example: 30 23 * * * php /home/USER/app/scripts/cron.php >> /home/USER/app/storage/cron.log 2>&1
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require_once dirname(__DIR__) . '/app/bootstrap.php';
$db = db();
$cutoff = gmdate('Y-m-d H:i:s', time() - 18*3600);
$rows = allRows($db, "SELECT d.id,d.employee_id,d.work_date,e.name FROM attendance_days d JOIN employees e ON e.id=d.employee_id
                       WHERE d.status='open' AND d.check_in_utc < ?", [$cutoff]);
foreach ($rows as $r) {
    audit($db, null, 'missing_checkout_flagged', 'attendance_days', (int)$r['id'],
          $r['name'].' open since '.$r['work_date'].' — employee/manager must resolve via correction.');
    echo "Flagged day {$r['id']} ({$r['name']}, {$r['work_date']})\n";
}
echo count($rows) . " stale open shift(s) flagged at " . nowUtc() . " UTC\n";
