<?php
declare(strict_types=1);
// Run: php tests/run.php   (exit 0 = all pass)
require_once dirname(__DIR__) . '/app/service.php';
$pass=0; $fail=0;
function check(string $name, $cond): void { global $pass,$fail;
    if ($cond) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name\n"; } }
function throws(callable $fn): bool { try { $fn(); return false; } catch (DomainException) { return true; } }

$tz='Asia/Kolkata';
$general=['start_time'=>'09:00:00','end_time'=>'18:00:00','unpaid_break_minutes'=>60,'grace_minutes'=>10];
$night=['start_time'=>'22:00:00','end_time'=>'06:00:00','unpaid_break_minutes'=>45,'grace_minutes'=>10];

// --- math: normal / late / grace / overtime / early ---
$c=computeDay('2026-01-05',$general,localToUtc('2026-01-05 09:05:00',$tz),localToUtc('2026-01-05 18:00:00',$tz),60,$tz);
check('inside grace: late=0', $c['late_minutes']===0);
check('worked 9h-60m break... in 09:05 out 18:00 = 475', $c['worked_minutes']===475);
check('no overtime below scheduled 480', $c['overtime_minutes']===0 && $c['scheduled_net_minutes']===480);
$c=computeDay('2026-01-05',$general,localToUtc('2026-01-05 09:32:00',$tz),localToUtc('2026-01-05 19:32:00',$tz),60,$tz);
check('late 32-10 grace = 22', $c['late_minutes']===22 && $c['status']==='late');
check('worked 540, overtime 60', $c['worked_minutes']===540 && $c['overtime_minutes']===60);
$c=computeDay('2026-01-05',$general,localToUtc('2026-01-05 09:00:00',$tz),localToUtc('2026-01-05 16:30:00',$tz),30,$tz);
check('early 90m', $c['early_minutes']===90);
check('UTC storage: 09:00 IST = 03:30 UTC', localToUtc('2026-01-05 09:00:00',$tz)==='2026-01-05 03:30:00');
$c=computeDay('2026-01-05',null,localToUtc('2026-01-05 10:00:00',$tz),localToUtc('2026-01-05 12:00:00',$tz),0,$tz);
check('no shift: late/overtime 0, worked 120', $c['late_minutes']===0&&$c['overtime_minutes']===0&&$c['worked_minutes']===120);

// --- overnight ---
$w=shiftWindow('2026-01-05','22:00:00','06:00:00',45,$tz);
check('overnight window crosses date, gross 480', $w['overnight']===true && $w['gross_minutes']===480 && $w['scheduled_net_minutes']===435);
$c=computeDay('2026-01-05',$night,localToUtc('2026-01-05 21:58:00',$tz),localToUtc('2026-01-06 06:10:00',$tz),45,$tz);
check('overnight worked 447, overtime 12, late 0', $c['worked_minutes']===447&&$c['overtime_minutes']===12&&$c['late_minutes']===0);

// --- DST (America/New_York spring forward 2026-03-08: 02:00 -> 03:00) ---
$ny='America/New_York';
$w=shiftWindow('2026-03-08','00:00:00','08:00:00',0,$ny);
check('DST spring: 8h wall shift = 420 real minutes', $w['gross_minutes']===420);
$w=shiftWindow('2026-11-01','00:00:00','08:00:00',0,$ny); // fall back
check('DST fall: 8h wall shift = 540 real minutes', $w['gross_minutes']===540);
check('haversine ~111km per degree lat', abs(haversineMeters(0,0,1,0)-111195)<200);
check('leaveDays inclusive', leaveDays('2026-01-05','2026-01-07')===3 && leaveDays('2026-01-07','2026-01-05')===0);

// --- service state machine on in-memory SQLite ---
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec(file_get_contents(dirname(__DIR__).'/database/schema_sqlite.sql'));
$now=nowUtc();
q($db,"INSERT INTO departments(name,created_at) VALUES('Ops',?)",[$now]);
q($db,"INSERT INTO shifts(name,start_time,end_time,unpaid_break_minutes,grace_minutes,weekdays,created_at) VALUES('General','09:00:00','18:00:00',60,10,'1,2,3,4,5',?)",[$now]);
$shiftId=(int)$db->lastInsertId();
$mk=function(string $code,string $name,?int $mgr) use($db,$now,$shiftId){
    q($db,'INSERT INTO employees(code,name,email,manager_id,status,created_at) VALUES(?,?,?,?,?,?)',[$code,$name,strtolower($code).'@t.local',$mgr,'active',$now]);
    $id=(int)$db->lastInsertId();
    q($db,'INSERT INTO shift_assignments(employee_id,shift_id,effective_from,created_at) VALUES(?,?,?,?)',[$id,$shiftId,'2025-01-01',$now]);
    return $id;
};
$mgrId=$mk('M1','Manager',null); $empId=$mk('E1','Employee',$mgrId); $otherId=$mk('E2','Other',null);
$mgrUser=['id'=>2,'role'=>'manager','employee_id'=>$mgrId];
$empUser=['id'=>3,'role'=>'employee','employee_id'=>$empId];
$adminUser=['id'=>1,'role'=>'admin','employee_id'=>null];

$day=punchIn($db,$empId,$tz,localToUtc('2026-01-05 09:20:00',$tz));
check('check-in late = 10 (20-10 grace)', (int)$day['late_minutes']===10 && $day['status']==='open');
check('duplicate open shift prevented', throws(fn()=>punchIn($db,$empId,$tz,localToUtc('2026-01-05 10:00:00',$tz))));
breakStart($db,$empId,localToUtc('2026-01-05 13:00:00',$tz));
check('double break prevented', throws(fn()=>breakStart($db,$empId,localToUtc('2026-01-05 13:05:00',$tz))));
check('checkout during break prevented', throws(fn()=>punchOut($db,$empId,$tz,localToUtc('2026-01-05 14:00:00',$tz))));
$day=breakEnd($db,$empId,localToUtc('2026-01-05 13:45:00',$tz));
check('break minutes = 45', (int)$day['break_minutes']===45);
$day=punchOut($db,$empId,$tz,localToUtc('2026-01-05 19:20:00',$tz));
check('worked = 600-45=555, overtime=75', (int)$day['worked_minutes']===555&&(int)$day['overtime_minutes']===75);
check('second check-in same day prevented', throws(fn()=>punchIn($db,$empId,$tz,localToUtc('2026-01-05 20:00:00',$tz))));
check('checkout with no open shift prevented', throws(fn()=>punchOut($db,$empId,$tz,localToUtc('2026-01-05 21:00:00',$tz))));

// correction: manager approves, original punches preserved
$punchesBefore=allRows($db,'SELECT type,punched_at_utc FROM punches WHERE attendance_day_id=? ORDER BY id',[$day['id']]);
q($db,'INSERT INTO correction_requests(attendance_day_id,employee_id,work_date,proposed_in_utc,proposed_out_utc,reason,status,created_at) VALUES(?,?,?,?,?,?,?,?)',
  [$day['id'],$empId,'2026-01-05',localToUtc('2026-01-05 09:02:00',$tz),localToUtc('2026-01-05 18:02:00',$tz),'badge delay','pending',$now]);
$corrId=(int)$db->lastInsertId();
check('employee cannot approve own correction', throws(fn()=>decideCorrection($db,$corrId,$empUser,true,'',$tz)));
check('unrelated manager cannot approve', throws(fn()=>decideCorrection($db,$corrId,['id'=>9,'role'=>'manager','employee_id'=>$otherId],true,'',$tz)));
decideCorrection($db,$corrId,$mgrUser,true,'verified',$tz);
$day2=one($db,'SELECT * FROM attendance_days WHERE id=?',[$day['id']]);
check('approved: status corrected, late recomputed 0, worked 495', $day2['status']==='corrected'&&(int)$day2['late_minutes']===0&&(int)$day2['worked_minutes']===495);
check('original check_in unchanged', $day2['check_in_utc']===localToUtc('2026-01-05 09:20:00',$tz));
$punchesAfter=allRows($db,'SELECT type,punched_at_utc FROM punches WHERE attendance_day_id=? ORDER BY id',[$day['id']]);
check('original punches preserved exactly', $punchesBefore===$punchesAfter);
check('double decision prevented', throws(fn()=>decideCorrection($db,$corrId,$mgrUser,true,'',$tz)));
check('approval event recorded', one($db,"SELECT id FROM approval_events WHERE entity_type='correction' AND entity_id=?",[$corrId])!==null);

// correction for a missed day creates corrected day, no fake punches
q($db,'INSERT INTO correction_requests(employee_id,work_date,proposed_in_utc,proposed_out_utc,reason,status,created_at) VALUES(?,?,?,?,?,?,?)',
  [$empId,'2026-01-06',localToUtc('2026-01-06 09:00:00',$tz),localToUtc('2026-01-06 18:00:00',$tz),'forgot phone','pending',$now]);
decideCorrection($db,(int)$db->lastInsertId(),$adminUser,true,'ok',$tz);
$missed=one($db,"SELECT * FROM attendance_days WHERE employee_id=? AND work_date='2026-01-06'",[$empId]);
check('missed-day correction creates day, worked 540 (no break recorded)', $missed!==null&&(int)$missed['worked_minutes']===540);
check('no fake punches for corrected day', (int)one($db,'SELECT COUNT(*) c FROM punches WHERE attendance_day_id=?',[$missed['id']])['c']===0);

// ownership
check('employee sees own only', canAccessEmployee($empUser,['id'=>$empId,'manager_id'=>$mgrId])===true
    && canAccessEmployee($empUser,['id'=>$otherId,'manager_id'=>null])===false);
check('manager sees report, not unrelated', canAccessEmployee($mgrUser,['id'=>$empId,'manager_id'=>$mgrId])===true
    && canAccessEmployee($mgrUser,['id'=>$otherId,'manager_id'=>null])===false);
check('admin sees all', canAccessEmployee($adminUser,['id'=>$otherId,'manager_id'=>null])===true);
[$sql,$p]=employeeScope($empUser); check('employee SQL scope pinned to self', $sql==='e.id=?'&&$p===[$empId]);

// leave decision rules
q($db,'INSERT INTO leave_requests(employee_id,leave_type,start_date,end_date,reason,status,created_at) VALUES(?,?,?,?,?,?,?)',
  [$empId,'Casual','2026-02-02','2026-02-03','trip','pending',$now]);
$leaveId=(int)$db->lastInsertId();
check('self leave approval blocked', throws(fn()=>decideLeave($db,$leaveId,$empUser,true,'')));
decideLeave($db,$leaveId,$mgrUser,true,'enjoy');
check('manager approves leave', one($db,'SELECT status FROM leave_requests WHERE id=?',[$leaveId])['status']==='approved');

// geofence flagging (browser-reported)
setSetting($db,'geofence_enabled','1'); setSetting($db,'geofence_lat','21.1458'); setSetting($db,'geofence_lng','79.0882'); setSetting($db,'geofence_radius_m','300');
check('geofence inside', geofenceCheck($db,21.1460,79.0885)==='inside');
check('geofence outside', geofenceCheck($db,21.2000,79.1000)==='outside');
check('geofence no location', geofenceCheck($db,null,null)==='no_location');

echo "\n$pass passed, $fail failed\n";
exit($fail?1:0);
