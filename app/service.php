<?php
declare(strict_types=1);
require_once __DIR__ . '/math.php';

function q(PDO $db, string $sql, array $p = []): PDOStatement { $s=$db->prepare($sql); $s->execute($p); return $s; }
function one(PDO $db, string $sql, array $p = []): ?array { $r=q($db,$sql,$p)->fetch(PDO::FETCH_ASSOC); return $r===false?null:$r; }
function allRows(PDO $db, string $sql, array $p = []): array { return q($db,$sql,$p)->fetchAll(PDO::FETCH_ASSOC); }
function setting(PDO $db, string $k, string $default=''): string { $r=one($db,'SELECT v FROM settings WHERE k=?',[$k]); return $r===null||$r['v']===null?$default:(string)$r['v']; }
function setSetting(PDO $db, string $k, string $v): void {
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') q($db,'INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v',[$k,$v]);
    else q($db,'INSERT INTO settings(k,v) VALUES(?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)',[$k,$v]);
}
function audit(PDO $db, ?int $actor, string $action, ?string $entity=null, ?int $id=null, ?string $details=null): void {
    q($db,'INSERT INTO audit_logs(actor_user_id,action,entity,entity_id,details,ip,created_at) VALUES(?,?,?,?,?,?,?)',
      [$actor,$action,$entity,$id,$details,$_SERVER['REMOTE_ADDR']??null,nowUtc()]);
}
/** Ownership: admin=all; manager=self+direct reports; employee=self only. */
function canAccessEmployee(array $user, array $employee): bool {
    if ($user['role']==='admin') return true;
    if (!empty($user['employee_id']) && (int)$user['employee_id']===(int)$employee['id']) return true;
    if ($user['role']==='manager' && !empty($user['employee_id']) && (int)($employee['manager_id']??0)===(int)$user['employee_id']) return true;
    return false;
}
/** SQL scope fragment for employee lists. Returns [sql, params] referencing alias e. */
function employeeScope(array $user): array {
    if ($user['role']==='admin') return ['1=1',[]];
    if ($user['role']==='manager') return ['(e.id=? OR e.manager_id=?)',[(int)$user['employee_id'],(int)$user['employee_id']]];
    return ['e.id=?',[(int)($user['employee_id']??0)]];
}
function assignedShift(PDO $db, int $employeeId, string $workDate): ?array {
    return one($db,'SELECT s.* FROM shift_assignments a JOIN shifts s ON s.id=a.shift_id WHERE a.employee_id=? AND a.effective_from<=? ORDER BY a.effective_from DESC LIMIT 1',[$employeeId,$workDate]);
}
function geofenceCheck(PDO $db, ?float $lat, ?float $lng): string {
    if (setting($db,'geofence_enabled','0')!=='1') return 'not_checked';
    if ($lat===null||$lng===null) return 'no_location';
    $slat=setting($db,'geofence_lat'); $slng=setting($db,'geofence_lng');
    if ($slat===''||$slng==='') return 'not_configured';
    $d=haversineMeters($lat,$lng,(float)$slat,(float)$slng);
    return $d <= (float)setting($db,'geofence_radius_m','300') ? 'inside' : 'outside';
}

function punchIn(PDO $db, int $employeeId, string $tz, ?string $atUtc=null, ?float $lat=null, ?float $lng=null): array {
    $atUtc ??= nowUtc();
    $open = one($db,"SELECT * FROM attendance_days WHERE employee_id=? AND status='open' ORDER BY work_date DESC LIMIT 1",[$employeeId]);
    if ($open) throw new DomainException('Already checked in (open shift from '.$open['work_date'].'). Check out first.');
    $workDate = utcToLocal($atUtc,$tz)->format('Y-m-d');
    $existing = one($db,'SELECT * FROM attendance_days WHERE employee_id=? AND work_date=?',[$employeeId,$workDate]);
    if ($existing) throw new DomainException('Attendance for '.$workDate.' is already completed. Request a correction instead.');
    $geo = geofenceCheck($db,$lat,$lng);
    if ($geo==='outside' && setting($db,'geofence_enforce','0')==='1')
        throw new DomainException('Browser-reported location is outside the configured site geofence.');
    $shift = assignedShift($db,$employeeId,$workDate);
    $c = computeDay($workDate,$shift,$atUtc,null,0,$tz);
    $db->beginTransaction();
    try {
        q($db,'INSERT INTO attendance_days(employee_id,work_date,shift_id,check_in_utc,break_minutes,worked_minutes,late_minutes,overtime_minutes,early_minutes,status,source,created_at,updated_at) VALUES(?,?,?,?,0,0,?,0,0,?,?,?,?)',
          [$employeeId,$workDate,$shift['id']??null,$atUtc,$c['late_minutes'],'open','web',nowUtc(),nowUtc()]);
        $dayId=(int)$db->lastInsertId();
        q($db,'INSERT INTO punches(attendance_day_id,employee_id,type,punched_at_utc,latitude,longitude,geofence_status,created_at) VALUES(?,?,?,?,?,?,?,?)',
          [$dayId,$employeeId,'in',$atUtc,$lat,$lng,$geo,nowUtc()]);
        $db->commit();
    } catch (Throwable $e) { if($db->inTransaction())$db->rollBack(); throw $e; }
    return one($db,'SELECT * FROM attendance_days WHERE id=?',[$dayId]);
}
function openDay(PDO $db, int $employeeId): ?array {
    return one($db,"SELECT * FROM attendance_days WHERE employee_id=? AND status='open' ORDER BY work_date DESC LIMIT 1",[$employeeId]);
}
function breakStart(PDO $db, int $employeeId, ?string $atUtc=null): array {
    $atUtc ??= nowUtc(); $day=openDay($db,$employeeId);
    if (!$day) throw new DomainException('Check in before starting a break.');
    if (one($db,'SELECT id FROM break_entries WHERE attendance_day_id=? AND ended_at_utc IS NULL',[$day['id']]))
        throw new DomainException('A break is already running.');
    q($db,'INSERT INTO break_entries(attendance_day_id,employee_id,started_at_utc,created_at) VALUES(?,?,?,?)',[$day['id'],$employeeId,$atUtc,nowUtc()]);
    q($db,'INSERT INTO punches(attendance_day_id,employee_id,type,punched_at_utc,created_at) VALUES(?,?,?,?,?)',[$day['id'],$employeeId,'break_start',$atUtc,nowUtc()]);
    return $day;
}
function breakEnd(PDO $db, int $employeeId, ?string $atUtc=null): array {
    $atUtc ??= nowUtc(); $day=openDay($db,$employeeId);
    if (!$day) throw new DomainException('No open shift.');
    $b=one($db,'SELECT * FROM break_entries WHERE attendance_day_id=? AND ended_at_utc IS NULL ORDER BY id DESC LIMIT 1',[$day['id']]);
    if (!$b) throw new DomainException('No break is running.');
    $mins=max(0,intdiv(strtotime($atUtc.' UTC')-strtotime($b['started_at_utc'].' UTC'),60));
    q($db,'UPDATE break_entries SET ended_at_utc=?,minutes=? WHERE id=?',[$atUtc,$mins,$b['id']]);
    q($db,'UPDATE attendance_days SET break_minutes=break_minutes+?,updated_at=? WHERE id=?',[$mins,nowUtc(),$day['id']]);
    q($db,'INSERT INTO punches(attendance_day_id,employee_id,type,punched_at_utc,created_at) VALUES(?,?,?,?,?)',[$day['id'],$employeeId,'break_end',$atUtc,nowUtc()]);
    return one($db,'SELECT * FROM attendance_days WHERE id=?',[$day['id']]);
}
function punchOut(PDO $db, int $employeeId, string $tz, ?string $atUtc=null, ?float $lat=null, ?float $lng=null): array {
    $atUtc ??= nowUtc(); $day=openDay($db,$employeeId);
    if (!$day) throw new DomainException('No open shift to check out from.');
    if (one($db,'SELECT id FROM break_entries WHERE attendance_day_id=? AND ended_at_utc IS NULL',[$day['id']]))
        throw new DomainException('End your break before checking out.');
    if (strtotime($atUtc.' UTC') <= strtotime($day['check_in_utc'].' UTC'))
        throw new DomainException('Check-out must be after check-in.');
    $shift = $day['shift_id'] ? one($db,'SELECT * FROM shifts WHERE id=?',[$day['shift_id']]) : null;
    $c = computeDay($day['work_date'],$shift,$day['check_in_utc'],$atUtc,(int)$day['break_minutes'],$tz);
    $geo = geofenceCheck($db,$lat,$lng);
    $db->beginTransaction();
    try {
        q($db,'UPDATE attendance_days SET check_out_utc=?,worked_minutes=?,late_minutes=?,overtime_minutes=?,early_minutes=?,status=?,updated_at=? WHERE id=?',
          [$atUtc,$c['worked_minutes'],$c['late_minutes'],$c['overtime_minutes'],$c['early_minutes'],$c['status'],nowUtc(),$day['id']]);
        q($db,'INSERT INTO punches(attendance_day_id,employee_id,type,punched_at_utc,latitude,longitude,geofence_status,created_at) VALUES(?,?,?,?,?,?,?,?)',
          [$day['id'],$employeeId,'out',$atUtc,$lat,$lng,$geo,nowUtc()]);
        $db->commit();
    } catch (Throwable $e) { if($db->inTransaction())$db->rollBack(); throw $e; }
    return one($db,'SELECT * FROM attendance_days WHERE id=?',[$day['id']]);
}
/** Approve/reject correction. Original punches are NEVER modified; corrected times live on attendance_days. */
function decideCorrection(PDO $db, int $requestId, array $actor, bool $approve, string $note, string $tz): array {
    $req=one($db,'SELECT * FROM correction_requests WHERE id=?',[$requestId]);
    if (!$req) throw new DomainException('Correction not found.');
    if ($req['status']!=='pending') throw new DomainException('Correction already decided.');
    $emp=one($db,'SELECT * FROM employees WHERE id=?',[$req['employee_id']]);
    if (!canAccessEmployee($actor,$emp)) throw new DomainException('You cannot decide corrections for this employee.');
    if ($actor['role']!=='admin' && (int)($actor['employee_id']??0)===(int)$req['employee_id'])
        throw new DomainException('You cannot approve your own correction.');
    $db->beginTransaction();
    try {
        q($db,'UPDATE correction_requests SET status=?,decided_by=?,decided_at_utc=?,decision_note=? WHERE id=?',
          [$approve?'approved':'rejected',$actor['id'],nowUtc(),$note,$requestId]);
        q($db,'INSERT INTO approval_events(entity_type,entity_id,actor_user_id,action,note,created_at) VALUES(?,?,?,?,?,?)',
          ['correction',$requestId,$actor['id'],$approve?'approved':'rejected',$note,nowUtc()]);
        if ($approve) {
            $day = $req['attendance_day_id'] ? one($db,'SELECT * FROM attendance_days WHERE id=?',[$req['attendance_day_id']])
                 : one($db,'SELECT * FROM attendance_days WHERE employee_id=? AND work_date=?',[$req['employee_id'],$req['work_date']]);
            $shift = $day && $day['shift_id'] ? one($db,'SELECT * FROM shifts WHERE id=?',[$day['shift_id']])
                   : assignedShift($db,(int)$req['employee_id'],$req['work_date']);
            $breakMins = $day ? (int)$day['break_minutes'] : 0;
            $c=computeDay($req['work_date'],$shift,$req['proposed_in_utc'],$req['proposed_out_utc'],$breakMins,$tz);
            if ($day) {
                q($db,'UPDATE attendance_days SET corrected_in_utc=?,corrected_out_utc=?,worked_minutes=?,late_minutes=?,overtime_minutes=?,early_minutes=?,status=?,updated_at=? WHERE id=?',
                  [$req['proposed_in_utc'],$req['proposed_out_utc'],$c['worked_minutes'],$c['late_minutes'],$c['overtime_minutes'],$c['early_minutes'],'corrected',nowUtc(),$day['id']]);
            } else {
                q($db,'INSERT INTO attendance_days(employee_id,work_date,shift_id,corrected_in_utc,corrected_out_utc,break_minutes,worked_minutes,late_minutes,overtime_minutes,early_minutes,status,source,created_at,updated_at) VALUES(?,?,?,?,?,0,?,?,?,?,?,?,?,?)',
                  [$req['employee_id'],$req['work_date'],$shift['id']??null,$req['proposed_in_utc'],$req['proposed_out_utc'],
                   $c['worked_minutes'],$c['late_minutes'],$c['overtime_minutes'],$c['early_minutes'],'corrected','correction',nowUtc(),nowUtc()]);
            }
        }
        $db->commit();
    } catch (Throwable $e) { if($db->inTransaction())$db->rollBack(); throw $e; }
    return one($db,'SELECT * FROM correction_requests WHERE id=?',[$requestId]);
}
function decideLeave(PDO $db, int $id, array $actor, bool $approve, string $note): array {
    $req=one($db,'SELECT * FROM leave_requests WHERE id=?',[$id]);
    if (!$req) throw new DomainException('Leave request not found.');
    if ($req['status']!=='pending') throw new DomainException('Leave already decided.');
    $emp=one($db,'SELECT * FROM employees WHERE id=?',[$req['employee_id']]);
    if (!canAccessEmployee($actor,$emp)) throw new DomainException('You cannot decide leave for this employee.');
    if ($actor['role']!=='admin' && (int)($actor['employee_id']??0)===(int)$req['employee_id'])
        throw new DomainException('You cannot approve your own leave.');
    q($db,'UPDATE leave_requests SET status=?,decided_by=?,decided_at_utc=?,decision_note=? WHERE id=?',
      [$approve?'approved':'rejected',$actor['id'],nowUtc(),$note,$id]);
    q($db,'INSERT INTO approval_events(entity_type,entity_id,actor_user_id,action,note,created_at) VALUES(?,?,?,?,?,?)',
      ['leave',$id,$actor['id'],$approve?'approved':'rejected',$note,nowUtc()]);
    return one($db,'SELECT * FROM leave_requests WHERE id=?',[$id]);
}
