<?php
declare(strict_types=1);
require_once __DIR__ . '/service.php';
define('APP_ROOT', dirname(__DIR__));

function e($v): string { return htmlspecialchars((string)($v??''), ENT_QUOTES, 'UTF-8'); }
function db(): PDO {
    static $pdo=null; if ($pdo) return $pdo;
    $cfgFile = APP_ROOT.'/config/config.php';
    if (is_file($cfgFile)) {
        $c = require $cfgFile;
        $pdo = new PDO('mysql:host='.$c['db_host'].';port='.($c['db_port']??3306).';dbname='.$c['db_name'].';charset=utf8mb4',
            $c['db_user'], $c['db_pass'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
        $GLOBALS['DEMO_MODE']=false;
    } else {
        // Labeled SQLite demo fallback so the app runs before MySQL is configured.
        @mkdir(APP_ROOT.'/storage',0775,true);
        $pdo = new PDO('sqlite:'.APP_ROOT.'/storage/demo.sqlite', null, null,
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA foreign_keys=ON');
        $pdo->exec(file_get_contents(APP_ROOT.'/database/schema_sqlite.sql'));
        $GLOBALS['DEMO_MODE']=true;
        seedDemo($pdo);
    }
    return $pdo;
}
function isDemo(): bool { db(); return !empty($GLOBALS['DEMO_MODE']); }
function tz(): string { $t=setting(db(),'timezone','Asia/Kolkata'); return in_array($t,timezone_identifiers_list(),true)?$t:'Asia/Kolkata'; }
function fmtLocal(?string $utc, string $format='d M Y, h:i A'): string {
    if (!$utc) return '—'; return utcToLocal($utc,tz())->format($format);
}
function startSession(): void {
    if (session_status()===PHP_SESSION_ACTIVE) return;
    session_set_cookie_params(['lifetime'=>0,'path'=>'/','httponly'=>true,'samesite'=>'Lax',
        'secure'=>(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off')]);
    session_start();
}
function csrf(): string { startSession(); if(empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32)); return $_SESSION['csrf']; }
function csrfField(): string { return '<input type="hidden" name="csrf" value="'.e(csrf()).'">'; }
function checkCsrf(): void {
    startSession();
    if (!hash_equals($_SESSION['csrf']??'', $_POST['csrf']??'')) { http_response_code(419); exit('Invalid CSRF token. Go back and retry.'); }
}
function currentUser(): ?array {
    startSession(); if (empty($_SESSION['uid'])) return null;
    $u=one(db(),'SELECT * FROM users WHERE id=? AND is_active=1',[$_SESSION['uid']]);
    return $u ?: null;
}
function requireLogin(): array { $u=currentUser(); if(!$u){ header('Location: ?r=login'); exit; } return $u; }
function flash(string $msg, string $type='ok'): void { startSession(); $_SESSION['flash'][]=[$type,$msg]; }
function flashes(): array { startSession(); $f=$_SESSION['flash']??[]; unset($_SESSION['flash']); return $f; }
function redirect(string $r): void { header('Location: ?r='.$r); exit; }

/** Fictional SAMPLE data for the SQLite demo only. Passwords are demo-only; never use in production. */
function seedDemo(PDO $db): void {
    if (one($db,'SELECT id FROM users LIMIT 1')) return;
    $now=nowUtc(); $tz='Asia/Kolkata';
    foreach ([['Operations','Sample department'],['Sales','Sample department'],['Engineering','Sample department']] as $d)
        q($db,'INSERT INTO departments(name,description,created_at) VALUES(?,?,?)',[$d[0],$d[1],$now]);
    q($db,"INSERT INTO shifts(name,start_time,end_time,unpaid_break_minutes,grace_minutes,weekdays,created_at) VALUES('General 9-6','09:00:00','18:00:00',60,10,'1,2,3,4,5',?)",[$now]);
    $general=(int)$db->lastInsertId();
    q($db,"INSERT INTO shifts(name,start_time,end_time,unpaid_break_minutes,grace_minutes,weekdays,created_at) VALUES('Night 10-6 (overnight)','22:00:00','06:00:00',45,10,'1,2,3,4,5',?)",[$now]);
    $night=(int)$db->lastInsertId();
    // name, code, dept, designation, managerIndex|null, shift
    $people=[
        ['Asha Verma (Sample)','EMP001',1,'HR Admin',null,$general,'admin','admin@demo.local','Admin@123'],
        ['Rohan Mehta (Sample)','EMP002',1,'Team Manager',null,$general,'manager','manager@demo.local','Manager@123'],
        ['Priya Nair (Sample)','EMP003',3,'Engineer',1,$general,'employee','employee@demo.local','Employee@123'],
        ['Kiran Patil (Sample)','EMP004',2,'Sales Executive',1,$general,'employee','kiran@demo.local','Employee@123'],
        ['Dev Singh (Sample)','EMP005',1,'Night Support',1,$night,'employee','dev@demo.local','Employee@123'],
    ];
    $ids=[];
    foreach ($people as $i=>$p) {
        q($db,'INSERT INTO employees(code,name,email,phone,designation,department_id,manager_id,join_date,status,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)',
          [$p[1],$p[0],$p[7],'', $p[3],$p[2],$p[4]!==null?$ids[$p[4]]:null,'2025-01-06','active',$now]);
        $ids[$i]=(int)$db->lastInsertId();
        q($db,'INSERT INTO users(name,email,password_hash,role,employee_id,created_at) VALUES(?,?,?,?,?,?)',
          [$p[0],$p[7],password_hash($p[8],PASSWORD_DEFAULT),$p[6],$ids[$i],$now]);
        q($db,'INSERT INTO shift_assignments(employee_id,shift_id,effective_from,created_at) VALUES(?,?,?,?)',
          [$ids[$i],$p[5],'2025-01-01',$now]);
    }
    $today=new DateTimeImmutable('now',new DateTimeZone($tz));
    q($db,'INSERT INTO holidays(holiday_date,name,created_at) VALUES(?,?,?)',[$today->modify('+12 days')->format('Y-m-d'),'Sample Holiday (demo)',$now]);
    // Sample attendance for the previous 6 weekdays (Priya + Kiran), one late, one overtime.
    $shift=one($db,'SELECT * FROM shifts WHERE id=?',[$general]);
    $made=0; $d=$today->modify('-1 day');
    while ($made<6) {
        if ((int)$d->format('N')<=5) {
            foreach ([2,3] as $idx) {
                $inLocal=$d->format('Y-m-d').($made===1&&$idx===2?' 09:32:00':' 08:58:00');
                $outLocal=$d->format('Y-m-d').($made===2&&$idx===2?' 19:30:00':' 18:05:00');
                $in=localToUtc($inLocal,$tz); $out=localToUtc($outLocal,$tz);
                $c=computeDay($d->format('Y-m-d'),$shift,$in,$out,60,$tz);
                q($db,'INSERT INTO attendance_days(employee_id,work_date,shift_id,check_in_utc,check_out_utc,break_minutes,worked_minutes,late_minutes,overtime_minutes,early_minutes,status,source,created_at,updated_at) VALUES(?,?,?,?,?,60,?,?,?,?,?,?,?,?)',
                  [$ids[$idx],$d->format('Y-m-d'),$general,$in,$out,$c['worked_minutes'],$c['late_minutes'],$c['overtime_minutes'],$c['early_minutes'],$c['status'],'web',$now,$now]);
                $dayId=(int)$db->lastInsertId();
                q($db,'INSERT INTO punches(attendance_day_id,employee_id,type,punched_at_utc,created_at) VALUES(?,?,?,?,?),(?,?,?,?,?)',
                  [$dayId,$ids[$idx],'in',$in,$now,$dayId,$ids[$idx],'out',$out,$now]);
                if ($made===1 && $idx===2) { // pending correction demo
                    q($db,'INSERT INTO correction_requests(attendance_day_id,employee_id,work_date,proposed_in_utc,proposed_out_utc,reason,status,created_at) VALUES(?,?,?,?,?,?,?,?)',
                      [$dayId,$ids[$idx],$d->format('Y-m-d'),localToUtc($d->format('Y-m-d').' 09:02:00',$tz),$out,'Sample: badge reader delay at entry.','pending',$now]);
                }
            }
            $made++;
        }
        $d=$d->modify('-1 day');
    }
    q($db,'INSERT INTO leave_requests(employee_id,leave_type,start_date,end_date,reason,status,created_at) VALUES(?,?,?,?,?,?,?)',
      [$ids[3],'Casual',$today->modify('+5 days')->format('Y-m-d'),$today->modify('+6 days')->format('Y-m-d'),'Sample family trip.','pending',$now]);
    audit($db,null,'demo_seeded',null,null,'Fictional sample data seeded for SQLite demo.');
}
