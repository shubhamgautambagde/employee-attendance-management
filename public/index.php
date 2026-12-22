<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
startSession();
$db = db(); $route = $_GET['r'] ?? 'dashboard'; $user = currentUser();
$appName = setting($db,'app_name','AttendanceDesk');

function layout(string $title, ?array $user, string $body): void {
    global $appName, $route;
    $nav = '';
    if ($user) {
        $items = [['dashboard','Dashboard'],['attendance','Attendance'],['corrections','Corrections'],['leave','Leave'],
                  ['exceptions','Exceptions'],['employees','Employees'],['shifts','Shifts'],['holidays','Holidays'],['reports','Reports']];
        if ($user['role']==='admin') $items = array_merge($items,[['departments','Departments'],['users','Users'],['settings','Settings'],['audit','Audit log']]);
        $items[]=['profile','Profile'];
        foreach ($items as [$r,$label]) $nav .= '<a class="'.($route===$r?'active':'').'" href="?r='.$r.'">'.e($label).'</a>';
        $nav .= '<form method="post" action="?r=logout" class="inline">'.csrfField().'<button class="linkbtn">Logout ('.e($user['role']).')</button></form>';
    } else {
        $nav = '<a href="?r=login">Login</a><a href="?r=help">Help</a><a href="?r=privacy">Privacy</a><a href="?r=terms">Terms</a>';
    }
    $flash=''; foreach (flashes() as [$t,$m]) $flash.='<div class="alert '.e($t).'" role="status">'.e($m).'</div>';
    $demo = isDemo() ? '<div class="demobar">DEMO MODE — SQLite fallback with fictional sample data. Production uses MySQL (see README / install.php). Sample logins are in the README; change/remove them before real use.</div>' : '';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        .'<meta name="robots" content="noindex,nofollow"><title>'.e($title).' · '.e($appName).'</title>'
        .'<link rel="stylesheet" href="assets/css/app.css"></head><body>'
        .'<header><a class="brand" href="?r=dashboard">'.e($appName).'</a><button id="navToggle" aria-label="Menu">☰</button><nav id="mainNav">'.$nav.'</nav></header>'
        .$demo.'<main>'.$flash.$body.'</main>'
        .'<footer>Times stored in UTC, shown in '.e(tz()).'. Biometric devices, email/SMS and payroll payout are <strong>not connected</strong> in this build.</footer>'
        .'<script src="assets/js/app.js" defer></script></body></html>';
}
function badge(string $s): string { return '<span class="badge b-'.e($s).'">'.e(str_replace('_',' ',$s)).'</span>'; }
function pager(int $page,int $pages,string $base): string {
    if ($pages<=1) return '';
    $h='<nav class="pager" aria-label="Pagination">';
    if ($page>1) $h.='<a href="'.$base.'&page='.($page-1).'">← Prev</a>';
    $h.='<span>Page '.$page.' of '.$pages.'</span>';
    if ($page<$pages) $h.='<a href="'.$base.'&page='.($page+1).'">Next →</a>';
    return $h.'</nav>';
}
function pageParams(): array { return [max(1,(int)($_GET['page']??1)), 20]; }
function forbidden(): void { http_response_code(403); layout('Forbidden',$GLOBALS['user'],'<h1>403 — Not allowed</h1><p>You do not have access to this record.</p>'); exit; }

/* ---------- public ---------- */
if ($route==='privacy'||$route==='terms'||$route==='help') {
    $b = $route==='help'
      ? '<h1>Help</h1><div class="card"><p>Employees check in/out from the dashboard, take breaks, apply for leave and request corrections. Managers approve corrections and leave for their direct reports; original punches are never rewritten. Admins manage employees, departments, shifts, holidays, users and settings.</p><p>Location is only read when you tick the consent box on check-in/out; it is browser-reported and can be inaccurate or spoofed, so treat geofence flags as a signal, not proof.</p></div>'
      : '<h1>'.ucfirst($route).'</h1><div class="card"><p><strong>Placeholder for owner review.</strong> Replace with your organization\'s '.($route==='privacy'?'privacy policy (what attendance/location data is collected, retention, employee rights)':'terms of use').' before production use. This template makes no legal-compliance claim.</p></div>';
    layout(ucfirst($route),$user,$b); exit;
}
if ($route==='login') {
    if ($user) redirect('dashboard');
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        checkCsrf(); $email=strtolower(trim($_POST['email']??'')); $pass=$_POST['password']??'';
        $recent=one($db,'SELECT COUNT(*) c FROM login_attempts WHERE email=? AND attempted_at>=?',[$email,gmdate('Y-m-d H:i:s',time()-900)]);
        if ((int)$recent['c']>=10) { flash('Too many failed attempts. Try again in 15 minutes.','err'); redirect('login'); }
        $u=one($db,'SELECT * FROM users WHERE email=? AND is_active=1',[$email]);
        if ($u && password_verify($pass,$u['password_hash'])) {
            q($db,'DELETE FROM login_attempts WHERE email=?',[$email]);
            session_regenerate_id(true); $_SESSION['uid']=(int)$u['id'];
            audit($db,(int)$u['id'],'login','users',(int)$u['id']);
            redirect('dashboard');
        }
        q($db,'INSERT INTO login_attempts(email,ip,attempted_at) VALUES(?,?,?)',[$email,$_SERVER['REMOTE_ADDR']??null,nowUtc()]);
        flash('Invalid email or password.','err'); redirect('login');
    }
    $demoHint = isDemo() ? '<p class="muted">Demo (sample data): admin@demo.local / Admin@123 · manager@demo.local / Manager@123 · employee@demo.local / Employee@123</p>' : '';
    layout('Login',null,'<section class="hero"><h1>Employee attendance, without the register book.</h1>'
      .'<p>Check in/out, breaks, shifts (incl. overnight), corrections with manager approval and audit history, leave, holidays and monthly CSV reports.</p></section>'
      .'<form class="card narrow" method="post">'.csrfField()
      .'<label>Email<input type="email" name="email" required autocomplete="username"></label>'
      .'<label>Password<input type="password" name="password" required autocomplete="current-password"></label>'
      .'<button class="btn">Login</button>'.$demoHint
      .'<p class="muted">Accounts are created by your admin (no public sign-up for HR data).</p></form>');
    exit;
}
if ($route==='logout' && $_SERVER['REQUEST_METHOD']==='POST') { checkCsrf(); session_destroy(); header('Location: ?r=login'); exit; }

$user = requireLogin();
$myEmpId = !empty($user['employee_id']) ? (int)$user['employee_id'] : null;
[$scopeSql,$scopeParams] = employeeScope($user);
$todayLocal = (new DateTimeImmutable('now',new DateTimeZone(tz())))->format('Y-m-d');

/* ---------- punch actions ---------- */
if ($route==='punch' && $_SERVER['REQUEST_METHOD']==='POST') {
    checkCsrf();
    if (!$myEmpId) { flash('Your login is not linked to an employee record. Ask an admin.','err'); redirect('dashboard'); }
    $lat = isset($_POST['lat']) && $_POST['lat']!=='' ? (float)$_POST['lat'] : null;
    $lng = isset($_POST['lng']) && $_POST['lng']!=='' ? (float)$_POST['lng'] : null;
    if (($lat!==null && ($lat<-90||$lat>90)) || ($lng!==null && ($lng<-180||$lng>180))) { flash('Invalid location values.','err'); redirect('dashboard'); }
    try {
        $action=$_POST['action']??'';
        $day = match($action) {
            'in'=>punchIn($db,$myEmpId,tz(),null,$lat,$lng),
            'out'=>punchOut($db,$myEmpId,tz(),null,$lat,$lng),
            'break_start'=>breakStart($db,$myEmpId),
            'break_end'=>breakEnd($db,$myEmpId),
            default=>throw new DomainException('Unknown action.'),
        };
        audit($db,(int)$user['id'],'punch_'.$action,'attendance_days',(int)$day['id']);
        flash(match($action){'in'=>'Checked in at '.fmtLocal($day['check_in_utc'],'h:i A').'.','out'=>'Checked out. Worked '.fmtMinutes((int)$day['worked_minutes']).', overtime '.fmtMinutes((int)$day['overtime_minutes']).'.','break_start'=>'Break started.','break_end'=>'Break ended. Total break '.fmtMinutes((int)$day['break_minutes']).'.'});
    } catch (DomainException $ex) { flash($ex->getMessage(),'err'); }
    redirect('dashboard');
}

/* ---------- dashboard ---------- */
if ($route==='dashboard') {
    $present=one($db,"SELECT COUNT(*) c FROM attendance_days d JOIN employees e ON e.id=d.employee_id WHERE $scopeSql AND d.work_date=?",[...$scopeParams,$todayLocal]);
    $late=one($db,"SELECT COUNT(*) c FROM attendance_days d JOIN employees e ON e.id=d.employee_id WHERE $scopeSql AND d.work_date=? AND d.late_minutes>0",[...$scopeParams,$todayLocal]);
    $open=one($db,"SELECT COUNT(*) c FROM attendance_days d JOIN employees e ON e.id=d.employee_id WHERE $scopeSql AND d.status='open'", $scopeParams);
    $active=one($db,"SELECT COUNT(*) c FROM employees e WHERE $scopeSql AND e.status='active'",$scopeParams);
    $pendC=one($db,"SELECT COUNT(*) c FROM correction_requests cr JOIN employees e ON e.id=cr.employee_id WHERE $scopeSql AND cr.status='pending'",$scopeParams);
    $pendL=one($db,"SELECT COUNT(*) c FROM leave_requests lr JOIN employees e ON e.id=lr.employee_id WHERE $scopeSql AND lr.status='pending'",$scopeParams);
    $hol=one($db,'SELECT * FROM holidays WHERE holiday_date>=? ORDER BY holiday_date LIMIT 1',[$todayLocal]);
    $b='<h1>Dashboard</h1><p class="muted">'.e($todayLocal).' · '.e(tz()).($user['role']==='employee'?' · showing your records only':($user['role']==='manager'?' · you + your direct reports':' · all employees')).'</p>';
    $b.='<section class="grid cards">'
      .'<div class="card stat"><span>'.(int)$present['c'].'</span>Present today</div>'
      .'<div class="card stat"><span>'.(int)$late['c'].'</span>Late today</div>'
      .'<div class="card stat"><span>'.(int)$open['c'].'</span>Currently checked in</div>'
      .'<div class="card stat"><span>'.(int)$active['c'].'</span>Active employees in scope</div>'
      .'<div class="card stat"><span>'.((int)$pendC['c']+(int)$pendL['c']).'</span>Pending corrections + leave</div>'
      .'<div class="card stat"><span>'.e($hol?substr($hol['holiday_date'],5):'—').'</span>Next holiday'.($hol?' · '.e($hol['name']):'').'</div></section>';
    if ($myEmpId) {
        $day=openDay($db,$myEmpId);
        $todayDay=one($db,'SELECT * FROM attendance_days WHERE employee_id=? AND work_date=?',[$myEmpId,$todayLocal]);
        $shift=assignedShift($db,$myEmpId,$todayLocal);
        $onBreak=$day && one($db,'SELECT id FROM break_entries WHERE attendance_day_id=? AND ended_at_utc IS NULL',[$day['id']]);
        $b.='<section class="card punch"><h2>My attendance</h2>';
        $b.=$shift?'<p>Shift: <strong>'.e($shift['name']).'</strong> '.e(substr($shift['start_time'],0,5)).'–'.e(substr($shift['end_time'],0,5)).' (grace '.(int)$shift['grace_minutes'].'m, unpaid break '.(int)$shift['unpaid_break_minutes'].'m)</p>':'<p class="muted">No shift assigned — check-in still works; late/overtime stay 0 until a shift is assigned.</p>';
        if ($day) $b.='<p>Checked in <strong>'.fmtLocal($day['check_in_utc']).'</strong> · late '.fmtMinutes((int)$day['late_minutes']).' · break so far '.fmtMinutes((int)$day['break_minutes']).($onBreak?' · <strong>on break</strong>':'').'</p>';
        elseif ($todayDay) $b.='<p>Today completed: '.fmtLocal($todayDay['corrected_in_utc']??$todayDay['check_in_utc'],'h:i A').' – '.fmtLocal($todayDay['corrected_out_utc']??$todayDay['check_out_utc'],'h:i A').' · worked '.fmtMinutes((int)$todayDay['worked_minutes']).' · overtime '.fmtMinutes((int)$todayDay['overtime_minutes']).' '.badge($todayDay['status']).'</p>';
        else $b.='<p>Not checked in yet today.</p>';
        $geoOn=setting($db,'geofence_enabled','0')==='1';
        $b.='<form method="post" action="?r=punch" id="punchForm">'.csrfField()
           .'<input type="hidden" name="lat" id="lat"><input type="hidden" name="lng" id="lng">'
           .'<label class="check"><input type="checkbox" id="shareLoc"> Share my browser location with this punch (optional consent'.($geoOn?', site geofence is enabled':'').'; browser-reported only)</label><div class="row">';
        if (!$day && !$todayDay) $b.='<button class="btn big" name="action" value="in">Check in</button>';
        if ($day && !$onBreak) $b.='<button class="btn" name="action" value="break_start">Start break</button><button class="btn big" name="action" value="out">Check out</button>';
        if ($day && $onBreak) $b.='<button class="btn big" name="action" value="break_end">End break</button>';
        $b.='</div></form></section>';
    }
    $recent=allRows($db,"SELECT d.*,e.name,e.code FROM attendance_days d JOIN employees e ON e.id=d.employee_id WHERE $scopeSql ORDER BY d.work_date DESC,d.id DESC LIMIT 8",$scopeParams);
    $b.='<section class="card"><h2>Recent attendance</h2>'.attendanceTable($recent).'<p><a href="?r=attendance">View all →</a></p></section>';
    layout('Dashboard',$user,$b); exit;
}
function attendanceTable(array $rows): string {
    if (!$rows) return '<p class="muted">No attendance records yet.</p>';
    $h='<div class="tablewrap"><table><thead><tr><th>Date</th><th>Employee</th><th>In</th><th>Out</th><th>Break</th><th>Worked</th><th>Late</th><th>Overtime</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $h.='<tr><td>'.e($r['work_date']).'</td><td>'.e($r['name']).' <span class="muted">'.e($r['code']).'</span></td>'
          .'<td>'.fmtLocal($r['corrected_in_utc']??$r['check_in_utc'],'h:i A').($r['corrected_in_utc']?' *':'').'</td>'
          .'<td>'.fmtLocal($r['corrected_out_utc']??$r['check_out_utc'],'h:i A').($r['corrected_out_utc']?' *':'').'</td>'
          .'<td>'.fmtMinutes((int)$r['break_minutes']).'</td><td>'.fmtMinutes((int)$r['worked_minutes']).'</td>'
          .'<td>'.((int)$r['late_minutes']?fmtMinutes((int)$r['late_minutes']):'—').'</td>'
          .'<td>'.((int)$r['overtime_minutes']?fmtMinutes((int)$r['overtime_minutes']):'—').'</td>'
          .'<td>'.badge($r['status']).'</td><td><a href="?r=day&id='.(int)$r['id'].'">Detail</a></td></tr>';
    }
    return $h.'</tbody></table></div><p class="muted">* corrected time (original punches preserved in Detail).</p>';
}

/* ---------- attendance list + detail ---------- */
if ($route==='attendance') {
    [$page,$per]=pageParams();
    $where=[$scopeSql]; $params=$scopeParams;
    $from=$_GET['from']??''; $to=$_GET['to']??''; $status=$_GET['status']??''; $q=trim($_GET['q']??'');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/',$from)){$where[]='d.work_date>=?';$params[]=$from;}
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/',$to)){$where[]='d.work_date<=?';$params[]=$to;}
    if (in_array($status,['open','present','late','corrected'],true)){$where[]='d.status=?';$params[]=$status;}
    if ($q!==''){$where[]='(e.name LIKE ? OR e.code LIKE ?)';$params[]='%'.$q.'%';$params[]='%'.$q.'%';}
    $w=implode(' AND ',$where);
    $total=(int)one($db,"SELECT COUNT(*) c FROM attendance_days d JOIN employees e ON e.id=d.employee_id WHERE $w",$params)['c'];
    $rows=allRows($db,"SELECT d.*,e.name,e.code FROM attendance_days d JOIN employees e ON e.id=d.employee_id WHERE $w ORDER BY d.work_date DESC,d.id DESC LIMIT $per OFFSET ".(($page-1)*$per),$params);
    $b='<h1>Attendance</h1><form class="card filters" method="get"><input type="hidden" name="r" value="attendance">'
      .'<label>Search name/code<input name="q" value="'.e($q).'"></label>'
      .'<label>From<input type="date" name="from" value="'.e($from).'"></label>'
      .'<label>To<input type="date" name="to" value="'.e($to).'"></label>'
      .'<label>Status<select name="status"><option value="">All</option>';
    foreach (['open','present','late','corrected'] as $s) $b.='<option '.($status===$s?'selected':'').' value="'.$s.'">'.$s.'</option>';
    $b.='</select></label><button class="btn">Filter</button> <a class="btn ghost" href="?r=export_csv&from='.e($from).'&to='.e($to).'">Export CSV</a></form>'
      .'<section class="card">'.attendanceTable($rows).pager($page,(int)ceil($total/$per),'?r=attendance&q='.urlencode($q).'&from='.e($from).'&to='.e($to).'&status='.e($status)).'</section>';
    layout('Attendance',$user,$b); exit;
}
if ($route==='day') {
    $day=one($db,'SELECT d.*,e.name,e.code,e.manager_id FROM attendance_days d JOIN employees e ON e.id=d.employee_id WHERE d.id=?',[(int)($_GET['id']??0)]);
    if (!$day) { http_response_code(404); layout('Not found',$user,'<h1>Record not found</h1>'); exit; }
    if (!canAccessEmployee($user,['id'=>$day['employee_id'],'manager_id'=>$day['manager_id']])) forbidden();
    $punches=allRows($db,'SELECT * FROM punches WHERE attendance_day_id=? ORDER BY punched_at_utc,id',[$day['id']]);
    $breaks=allRows($db,'SELECT * FROM break_entries WHERE attendance_day_id=? ORDER BY started_at_utc',[$day['id']]);
    $corrs=allRows($db,'SELECT * FROM correction_requests WHERE attendance_day_id=? ORDER BY id DESC',[$day['id']]);
    $b='<h1>'.e($day['name']).' · '.e($day['work_date']).' '.badge($day['status']).'</h1>'
      .'<section class="card"><p>In: <strong>'.fmtLocal($day['check_in_utc']).'</strong> · Out: <strong>'.fmtLocal($day['check_out_utc']).'</strong>'
      .($day['corrected_in_utc']?'<br>Corrected: <strong>'.fmtLocal($day['corrected_in_utc']).' – '.fmtLocal($day['corrected_out_utc']).'</strong> (originals above are unchanged)':'')
      .'<br>Worked '.fmtMinutes((int)$day['worked_minutes']).' · Break '.fmtMinutes((int)$day['break_minutes']).' · Late '.fmtMinutes((int)$day['late_minutes']).' · Overtime '.fmtMinutes((int)$day['overtime_minutes']).' · Early '.fmtMinutes((int)$day['early_minutes']).'</p></section>'
      .'<section class="card"><h2>Original punches (immutable)</h2><div class="tablewrap"><table><thead><tr><th>Type</th><th>Time ('.e(tz()).')</th><th>Geofence</th><th>Location</th></tr></thead><tbody>';
    foreach ($punches as $p) $b.='<tr><td>'.e($p['type']).'</td><td>'.fmtLocal($p['punched_at_utc']).'</td><td>'.e($p['geofence_status']).'</td><td>'.($p['latitude']!==null?e($p['latitude']).', '.e($p['longitude']):'—').'</td></tr>';
    if (!$punches) $b.='<tr><td colspan="4" class="muted">No raw punches (day created by an approved correction).</td></tr>';
    $b.='</tbody></table></div><h3>Breaks</h3>';
    if (!$breaks) $b.='<p class="muted">No breaks recorded.</p>';
    foreach ($breaks as $br) $b.='<p>'.fmtLocal($br['started_at_utc'],'h:i A').' – '.fmtLocal($br['ended_at_utc'],'h:i A').' ('.($br['minutes']!==null?fmtMinutes((int)$br['minutes']):'running').')</p>';
    $b.='</section>';
    if ($corrs) { $b.='<section class="card"><h2>Corrections</h2>'; foreach($corrs as $c) $b.='<p>'.badge($c['status']).' Proposed '.fmtLocal($c['proposed_in_utc']).' – '.fmtLocal($c['proposed_out_utc']).' · '.e($c['reason']).($c['decision_note']?' · Decision: '.e($c['decision_note']):'').'</p>'; $b.='</section>'; }
    if ($myEmpId===(int)$day['employee_id'] && $day['status']!=='open') {
        $b.='<section class="card"><h2>Request correction</h2><form method="post" action="?r=correction_create">'.csrfField()
          .'<input type="hidden" name="work_date" value="'.e($day['work_date']).'">'
          .'<label>Correct check-in ('.e(tz()).')<input type="datetime-local" name="proposed_in" required></label>'
          .'<label>Correct check-out<input type="datetime-local" name="proposed_out" required></label>'
          .'<label>Reason<textarea name="reason" required maxlength="500"></textarea></label>'
          .'<button class="btn">Send to manager</button></form></section>';
    }
    layout('Attendance detail',$user,$b); exit;
}
if ($route==='correction_create' && $_SERVER['REQUEST_METHOD']==='POST') {
    checkCsrf();
    if (!$myEmpId) { flash('No employee record linked.','err'); redirect('dashboard'); }
    $date=$_POST['work_date']??''; $in=$_POST['proposed_in']??''; $out=$_POST['proposed_out']??''; $reason=trim($_POST['reason']??'');
    try {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date) || !$in || !$out || $reason==='') throw new DomainException('Fill date, both times and a reason.');
        $inUtc=localToUtc(str_replace('T',' ',$in).':00',tz()); $outUtc=localToUtc(str_replace('T',' ',$out).':00',tz());
        if (strtotime($outUtc)<=strtotime($inUtc)) throw new DomainException('Check-out must be after check-in.');
        if (strtotime($outUtc)-strtotime($inUtc)>86400) throw new DomainException('Corrected span cannot exceed 24 hours.');
        if (strtotime($outUtc.' UTC')>time()+300) throw new DomainException('Corrected times cannot be in the future.');
        $day=one($db,'SELECT id FROM attendance_days WHERE employee_id=? AND work_date=?',[$myEmpId,$date]);
        q($db,'INSERT INTO correction_requests(attendance_day_id,employee_id,work_date,proposed_in_utc,proposed_out_utc,reason,status,created_at) VALUES(?,?,?,?,?,?,?,?)',
          [$day['id']??null,$myEmpId,$date,$inUtc,$outUtc,$reason,'pending',nowUtc()]);
        audit($db,(int)$user['id'],'correction_requested','correction_requests',(int)$db->lastInsertId());
        flash('Correction sent for approval. Original punches stay unchanged.');
    } catch (DomainException $ex) { flash($ex->getMessage(),'err'); }
    redirect('corrections');
}
if ($route==='corrections') {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        checkCsrf();
        try { decideCorrection($db,(int)$_POST['id'],$user,($_POST['decision']??'')==='approve',trim($_POST['note']??''),tz());
              audit($db,(int)$user['id'],'correction_'.($_POST['decision']??''),'correction_requests',(int)$_POST['id']);
              flash('Correction decided.'); }
        catch (DomainException $ex) { flash($ex->getMessage(),'err'); }
        redirect('corrections');
    }
    $rows=allRows($db,"SELECT cr.*,e.name,e.code FROM correction_requests cr JOIN employees e ON e.id=cr.employee_id WHERE $scopeSql ORDER BY (cr.status='pending') DESC,cr.id DESC LIMIT 100",$scopeParams);
    $b='<h1>Correction requests</h1>';
    if ($myEmpId) $b.='<section class="card"><h2>Request a correction (e.g. missed punch)</h2><form method="post" action="?r=correction_create">'.csrfField()
      .'<label>Work date<input type="date" name="work_date" required max="'.e($todayLocal).'"></label>'
      .'<label>Correct check-in ('.e(tz()).')<input type="datetime-local" name="proposed_in" required></label>'
      .'<label>Correct check-out<input type="datetime-local" name="proposed_out" required></label>'
      .'<label>Reason<textarea name="reason" required maxlength="500"></textarea></label><button class="btn">Submit</button></form></section>';
    $b.='<section class="card">';
    if (!$rows) $b.='<p class="muted">No correction requests.</p>';
    foreach ($rows as $r) {
        $b.='<div class="item"><strong>'.e($r['name']).'</strong> '.e($r['work_date']).' '.badge($r['status'])
           .'<br>Proposed '.fmtLocal($r['proposed_in_utc']).' – '.fmtLocal($r['proposed_out_utc']).'<br>'.e($r['reason'])
           .($r['decision_note']?'<br><span class="muted">Decision note: '.e($r['decision_note']).'</span>':'');
        $canDecide=$r['status']==='pending' && $user['role']!=='employee' && ($user['role']==='admin'||(int)$r['employee_id']!==$myEmpId);
        if ($canDecide) $b.='<form method="post" class="row">'.csrfField().'<input type="hidden" name="id" value="'.(int)$r['id'].'">'
           .'<input name="note" placeholder="Decision note (optional)" maxlength="500">'
           .'<button class="btn" name="decision" value="approve">Approve</button><button class="btn danger" name="decision" value="reject">Reject</button></form>';
        $b.='</div>';
    }
    layout('Corrections',$user,$b.'</section>'); exit;
}

/* ---------- leave ---------- */
if ($route==='leave') {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        checkCsrf(); $act=$_POST['act']??'';
        try {
            if ($act==='apply') {
                if (!$myEmpId) throw new DomainException('No employee record linked.');
                $s=$_POST['start_date']??''; $en=$_POST['end_date']??''; $type=$_POST['leave_type']??''; $reason=trim($_POST['reason']??'');
                if (!in_array($type,['Casual','Sick','Earned','Unpaid','Other'],true)||$reason===''||leaveDays($s,$en)===0||leaveDays($s,$en)>90)
                    throw new DomainException('Check leave type, dates (max 90 days) and reason.');
                $overlap=one($db,"SELECT id FROM leave_requests WHERE employee_id=? AND status IN ('pending','approved') AND start_date<=? AND end_date>=?",[$myEmpId,$en,$s]);
                if ($overlap) throw new DomainException('Overlaps an existing pending/approved leave.');
                q($db,'INSERT INTO leave_requests(employee_id,leave_type,start_date,end_date,reason,status,created_at) VALUES(?,?,?,?,?,?,?)',[$myEmpId,$type,$s,$en,$reason,'pending',nowUtc()]);
                flash('Leave requested.');
            } elseif ($act==='decide') {
                decideLeave($db,(int)$_POST['id'],$user,($_POST['decision']??'')==='approve',trim($_POST['note']??''));
                audit($db,(int)$user['id'],'leave_'.($_POST['decision']??''),'leave_requests',(int)$_POST['id']);
                flash('Leave decided.');
            } elseif ($act==='cancel') {
                q($db,"UPDATE leave_requests SET status='cancelled' WHERE id=? AND employee_id=? AND status='pending'",[(int)$_POST['id'],$myEmpId]);
                flash('Leave cancelled.');
            }
        } catch (DomainException $ex) { flash($ex->getMessage(),'err'); }
        redirect('leave');
    }
    $rows=allRows($db,"SELECT lr.*,e.name FROM leave_requests lr JOIN employees e ON e.id=lr.employee_id WHERE $scopeSql ORDER BY (lr.status='pending') DESC,lr.start_date DESC LIMIT 100",$scopeParams);
    $b='<h1>Leave</h1>';
    if ($myEmpId) $b.='<section class="card"><h2>Apply</h2><form method="post">'.csrfField().'<input type="hidden" name="act" value="apply">'
      .'<label>Type<select name="leave_type"><option>Casual</option><option>Sick</option><option>Earned</option><option>Unpaid</option><option>Other</option></select></label>'
      .'<label>From<input type="date" name="start_date" required></label><label>To<input type="date" name="end_date" required></label>'
      .'<label>Reason<textarea name="reason" required maxlength="500"></textarea></label><button class="btn">Apply</button></form></section>';
    $b.='<section class="card">';
    if (!$rows) $b.='<p class="muted">No leave requests.</p>';
    foreach ($rows as $r) {
        $b.='<div class="item"><strong>'.e($r['name']).'</strong> '.e($r['leave_type']).' '.e($r['start_date']).' → '.e($r['end_date'])
           .' ('.leaveDays($r['start_date'],$r['end_date']).'d) '.badge($r['status']).'<br>'.e($r['reason'])
           .($r['decision_note']?'<br><span class="muted">'.e($r['decision_note']).'</span>':'');
        if ($r['status']==='pending' && (int)$r['employee_id']===$myEmpId)
            $b.='<form method="post" class="inline">'.csrfField().'<input type="hidden" name="act" value="cancel"><input type="hidden" name="id" value="'.(int)$r['id'].'"><button class="btn ghost">Cancel</button></form>';
        if ($r['status']==='pending' && $user['role']!=='employee' && ($user['role']==='admin'||(int)$r['employee_id']!==$myEmpId))
            $b.='<form method="post" class="row">'.csrfField().'<input type="hidden" name="act" value="decide"><input type="hidden" name="id" value="'.(int)$r['id'].'">'
               .'<input name="note" placeholder="Decision note" maxlength="500"><button class="btn" name="decision" value="approve">Approve</button><button class="btn danger" name="decision" value="reject">Reject</button></form>';
        $b.='</div>';
    }
    layout('Leave',$user,$b.'</section>'); exit;
}

/* ---------- exceptions ---------- */
if ($route==='exceptions') {
    $since=(new DateTimeImmutable($todayLocal))->modify('-30 days')->format('Y-m-d');
    $rows=allRows($db,"SELECT d.*,e.name,e.code FROM attendance_days d JOIN employees e ON e.id=d.employee_id WHERE $scopeSql AND d.work_date>=?
        AND (d.late_minutes>0 OR (d.status='open' AND d.work_date<?) OR d.early_minutes>30) ORDER BY d.work_date DESC LIMIT 100",
        [...$scopeParams,$since,$todayLocal]);
    $geo=allRows($db,"SELECT p.*,e.name FROM punches p JOIN employees e ON e.id=p.employee_id WHERE $scopeSql AND p.geofence_status='outside' ORDER BY p.id DESC LIMIT 50",$scopeParams);
    $b='<h1>Attendance exceptions <span class="muted">(last 30 days)</span></h1><section class="card">';
    if (!$rows && !$geo) $b.='<p class="muted">No exceptions. 🎉</p>';
    foreach ($rows as $r) {
        $kinds=[]; if((int)$r['late_minutes']>0)$kinds[]='Late '.fmtMinutes((int)$r['late_minutes']);
        if($r['status']==='open'&&$r['work_date']<$todayLocal)$kinds[]='Missing check-out';
        if((int)$r['early_minutes']>30)$kinds[]='Left early '.fmtMinutes((int)$r['early_minutes']);
        $b.='<div class="item"><strong>'.e($r['name']).'</strong> '.e($r['work_date']).' — '.e(implode(', ',$kinds)).' <a href="?r=day&id='.(int)$r['id'].'">Detail</a></div>';
    }
    foreach ($geo as $p) $b.='<div class="item"><strong>'.e($p['name']).'</strong> punch '.e($p['type']).' '.fmtLocal($p['punched_at_utc']).' — browser-reported location outside geofence (signal only, not proof).</div>';
    layout('Exceptions',$user,$b.'</section>'); exit;
}

/* ---------- employees ---------- */
if ($route==='employees') {
    [$page,$per]=pageParams(); $q=trim($_GET['q']??''); $dept=(int)($_GET['dept']??0); $status=$_GET['status']??'';
    $where=[$scopeSql]; $params=$scopeParams;
    if ($q!==''){$where[]='(e.name LIKE ? OR e.code LIKE ? OR e.email LIKE ?)';array_push($params,"%$q%","%$q%","%$q%");}
    if ($dept){$where[]='e.department_id=?';$params[]=$dept;}
    if (in_array($status,['active','inactive'],true)){$where[]='e.status=?';$params[]=$status;}
    $w=implode(' AND ',$where);
    $total=(int)one($db,"SELECT COUNT(*) c FROM employees e WHERE $w",$params)['c'];
    $rows=allRows($db,"SELECT e.*,d.name dept,m.name manager FROM employees e LEFT JOIN departments d ON d.id=e.department_id LEFT JOIN employees m ON m.id=e.manager_id WHERE $w ORDER BY e.name LIMIT $per OFFSET ".(($page-1)*$per),$params);
    $depts=allRows($db,'SELECT * FROM departments ORDER BY name');
    $b='<h1>Employees</h1>'.($user['role']==='admin'?'<p><a class="btn" href="?r=employee_edit">+ Add employee</a></p>':'')
      .'<form class="card filters" method="get"><input type="hidden" name="r" value="employees"><label>Search<input name="q" value="'.e($q).'"></label>'
      .'<label>Department<select name="dept"><option value="0">All</option>';
    foreach($depts as $d)$b.='<option value="'.(int)$d['id'].'" '.($dept==(int)$d['id']?'selected':'').'>'.e($d['name']).'</option>';
    $b.='</select></label><label>Status<select name="status"><option value="">All</option><option '.($status==='active'?'selected':'').'>active</option><option '.($status==='inactive'?'selected':'').'>inactive</option></select></label><button class="btn">Filter</button></form>'
      .'<section class="card"><div class="tablewrap"><table><thead><tr><th>Code</th><th>Name</th><th>Department</th><th>Manager</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach($rows as $r)$b.='<tr><td>'.e($r['code']).'</td><td>'.e($r['name']).'<br><span class="muted">'.e($r['designation']).' · '.e($r['email']).'</span></td><td>'.e($r['dept']??'—').'</td><td>'.e($r['manager']??'—').'</td><td>'.badge($r['status']).'</td><td>'.($user['role']==='admin'?'<a href="?r=employee_edit&id='.(int)$r['id'].'">Edit</a>':'').'</td></tr>';
    if(!$rows)$b.='<tr><td colspan="6" class="muted">No employees match.</td></tr>';
    $b.='</tbody></table></div>'.pager($page,(int)ceil($total/$per),'?r=employees&q='.urlencode($q).'&dept='.$dept.'&status='.e($status)).'</section>';
    layout('Employees',$user,$b); exit;
}
if ($route==='employee_edit') {
    if ($user['role']!=='admin') forbidden();
    $id=(int)($_GET['id']??$_POST['id']??0);
    $emp=$id?one($db,'SELECT * FROM employees WHERE id=?',[$id]):null;
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        checkCsrf();
        $f=['code'=>trim($_POST['code']??''),'name'=>trim($_POST['name']??''),'email'=>strtolower(trim($_POST['email']??'')),
            'phone'=>trim($_POST['phone']??''),'designation'=>trim($_POST['designation']??''),
            'department_id'=>($_POST['department_id']??'')!==''?(int)$_POST['department_id']:null,
            'manager_id'=>($_POST['manager_id']??'')!==''?(int)$_POST['manager_id']:null,
            'join_date'=>($_POST['join_date']??'')?:null,'status'=>in_array($_POST['status']??'',['active','inactive'],true)?$_POST['status']:'active'];
        try {
            if ($f['code']===''||$f['name']===''||!filter_var($f['email'],FILTER_VALIDATE_EMAIL)) throw new DomainException('Code, name and a valid email are required.');
            if ($f['manager_id']!==null && $f['manager_id']===$id) throw new DomainException('An employee cannot manage themselves.');
            if ($id) { q($db,'UPDATE employees SET code=?,name=?,email=?,phone=?,designation=?,department_id=?,manager_id=?,join_date=?,status=? WHERE id=?',
                [$f['code'],$f['name'],$f['email'],$f['phone'],$f['designation'],$f['department_id'],$f['manager_id'],$f['join_date'],$f['status'],$id]); }
            else { q($db,'INSERT INTO employees(code,name,email,phone,designation,department_id,manager_id,join_date,status,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)',
                [$f['code'],$f['name'],$f['email'],$f['phone'],$f['designation'],$f['department_id'],$f['manager_id'],$f['join_date'],$f['status'],nowUtc()]); $id=(int)$db->lastInsertId(); }
            if (!empty($_POST['create_login'])) {
                $role=in_array($_POST['role']??'',['admin','manager','employee'],true)?$_POST['role']:'employee';
                $pw=$_POST['password']??'';
                if (strlen($pw)<8) throw new DomainException('Login password must be at least 8 characters (employee saved; login not created).');
                q($db,'INSERT INTO users(name,email,password_hash,role,employee_id,created_at) VALUES(?,?,?,?,?,?)',
                  [$f['name'],$f['email'],password_hash($pw,PASSWORD_DEFAULT),$role,$id,nowUtc()]);
            }
            audit($db,(int)$user['id'],'employee_saved','employees',$id);
            flash('Employee saved.'); redirect('employees');
        } catch (DomainException|PDOException $ex) { flash($ex instanceof PDOException?'Could not save — code/email may already exist.':$ex->getMessage(),'err'); }
    }
    $depts=allRows($db,'SELECT * FROM departments ORDER BY name');
    $mgrs=allRows($db,"SELECT id,name FROM employees WHERE status='active' ORDER BY name");
    $v=fn($k)=>e($emp[$k]??'');
    $b='<h1>'.($id?'Edit':'Add').' employee</h1><form class="card" method="post">'.csrfField().'<input type="hidden" name="id" value="'.$id.'">'
      .'<label>Code*<input name="code" required value="'.$v('code').'"></label><label>Name*<input name="name" required value="'.$v('name').'"></label>'
      .'<label>Email*<input type="email" name="email" required value="'.$v('email').'"></label><label>Phone<input name="phone" value="'.$v('phone').'"></label>'
      .'<label>Designation<input name="designation" value="'.$v('designation').'"></label>'
      .'<label>Department<select name="department_id"><option value="">—</option>';
    foreach($depts as $d)$b.='<option value="'.(int)$d['id'].'" '.(($emp['department_id']??null)==$d['id']?'selected':'').'>'.e($d['name']).'</option>';
    $b.='</select></label><label>Manager<select name="manager_id"><option value="">—</option>';
    foreach($mgrs as $m) if((int)$m['id']!==$id)$b.='<option value="'.(int)$m['id'].'" '.(($emp['manager_id']??null)==$m['id']?'selected':'').'>'.e($m['name']).'</option>';
    $b.='</select></label><label>Join date<input type="date" name="join_date" value="'.$v('join_date').'"></label>'
      .'<label>Status<select name="status"><option '.(($emp['status']??'')==='active'?'selected':'').'>active</option><option '.(($emp['status']??'')==='inactive'?'selected':'').'>inactive</option></select></label>';
    if (!$id) $b.='<fieldset><legend>Login (optional)</legend><label class="check"><input type="checkbox" name="create_login" value="1"> Create login with this email</label>'
      .'<label>Role<select name="role"><option>employee</option><option>manager</option><option>admin</option></select></label>'
      .'<label>Initial password (min 8, share securely)<input type="password" name="password" autocomplete="new-password"></label></fieldset>';
    $b.='<button class="btn">Save</button></form>';
    layout('Employee',$user,$b); exit;
}

/* ---------- departments / shifts / holidays ---------- */
if ($route==='departments') {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        checkCsrf(); if ($user['role']!=='admin') forbidden();
        try {
            if (($_POST['act']??'')==='delete') { q($db,'DELETE FROM departments WHERE id=?',[(int)$_POST['id']]); flash('Department deleted (employees kept, unassigned).'); }
            else { $name=trim($_POST['name']??''); if($name==='')throw new DomainException('Name required.');
                   q($db,'INSERT INTO departments(name,description,created_at) VALUES(?,?,?)',[$name,trim($_POST['description']??''),nowUtc()]); flash('Department added.'); }
        } catch (DomainException|PDOException $ex) { flash($ex instanceof PDOException?'Name already exists.':$ex->getMessage(),'err'); }
        redirect('departments');
    }
    $rows=allRows($db,'SELECT d.*,COUNT(e.id) n FROM departments d LEFT JOIN employees e ON e.department_id=d.id GROUP BY d.id ORDER BY d.name');
    $b='<h1>Departments</h1>';
    if ($user['role']==='admin') $b.='<form class="card" method="post">'.csrfField().'<label>Name<input name="name" required></label><label>Description<input name="description"></label><button class="btn">Add</button></form>';
    $b.='<section class="card">';
    foreach($rows as $r){ $b.='<div class="item"><strong>'.e($r['name']).'</strong> · '.(int)$r['n'].' employees <span class="muted">'.e($r['description']).'</span>';
        if($user['role']==='admin')$b.=' <form method="post" class="inline" onsubmit="return confirm(\'Delete department?\')">'.csrfField().'<input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="'.(int)$r['id'].'"><button class="btn danger">Delete</button></form>';
        $b.='</div>'; }
    layout('Departments',$user,$b.'</section>'); exit;
}
if ($route==='shifts') {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        checkCsrf(); if ($user['role']!=='admin') forbidden();
        try {
            $act=$_POST['act']??'';
            if ($act==='add_shift') {
                $name=trim($_POST['name']??''); $st=$_POST['start_time']??''; $en=$_POST['end_time']??'';
                if($name===''||!preg_match('/^\d{2}:\d{2}$/',$st)||!preg_match('/^\d{2}:\d{2}$/',$en)) throw new DomainException('Name and HH:MM times required.');
                $wd=implode(',',array_filter(array_map('intval',$_POST['weekdays']??[]),fn($x)=>$x>=1&&$x<=7));
                if($wd==='') throw new DomainException('Pick at least one weekday.');
                q($db,'INSERT INTO shifts(name,start_time,end_time,unpaid_break_minutes,grace_minutes,weekdays,created_at) VALUES(?,?,?,?,?,?,?)',
                  [$name,$st.':00',$en.':00',max(0,(int)$_POST['unpaid_break_minutes']),max(0,(int)$_POST['grace_minutes']),$wd,nowUtc()]);
                flash('Shift added. End ≤ start = overnight shift.');
            } elseif ($act==='assign') {
                q($db,'INSERT INTO shift_assignments(employee_id,shift_id,effective_from,created_at) VALUES(?,?,?,?)',
                  [(int)$_POST['employee_id'],(int)$_POST['shift_id'],$_POST['effective_from'],nowUtc()]);
                flash('Shift assigned.');
            } elseif ($act==='unassign') { q($db,'DELETE FROM shift_assignments WHERE id=?',[(int)$_POST['id']]); flash('Assignment removed.'); }
            elseif ($act==='toggle_shift') { q($db,'UPDATE shifts SET is_active=1-is_active WHERE id=?',[(int)$_POST['id']]); flash('Shift updated.'); }
            audit($db,(int)$user['id'],'shift_'.$act);
        } catch (DomainException|PDOException $ex) { flash($ex instanceof PDOException?'Could not save (duplicate assignment date?).':$ex->getMessage(),'err'); }
        redirect('shifts');
    }
    $shifts=allRows($db,'SELECT * FROM shifts ORDER BY start_time');
    $assigns=allRows($db,"SELECT a.*,e.name emp,s.name shift FROM shift_assignments a JOIN employees e ON e.id=a.employee_id JOIN shifts s ON s.id=a.shift_id WHERE $scopeSql ORDER BY a.effective_from DESC LIMIT 100",$scopeParams);
    $dayNames=[1=>'Mon',2=>'Tue',3=>'Wed',4=>'Thu',5=>'Fri',6=>'Sat',7=>'Sun'];
    $b='<h1>Shifts & schedules</h1><section class="card">';
    foreach($shifts as $s){ $w=shiftWindow($todayLocal,$s['start_time'],$s['end_time'],(int)$s['unpaid_break_minutes'],tz());
        $b.='<div class="item"><strong>'.e($s['name']).'</strong> '.e(substr($s['start_time'],0,5)).'–'.e(substr($s['end_time'],0,5))
           .($w['overnight']?' (overnight)':'').' · net '.fmtMinutes($w['scheduled_net_minutes']).' · grace '.(int)$s['grace_minutes'].'m · '
           .e(implode(' ',array_map(fn($x)=>$dayNames[(int)$x]??'',explode(',',$s['weekdays'])))).' '.($s['is_active']?'':'<span class="badge">inactive</span>');
        if($user['role']==='admin')$b.=' <form method="post" class="inline">'.csrfField().'<input type="hidden" name="act" value="toggle_shift"><input type="hidden" name="id" value="'.(int)$s['id'].'"><button class="btn ghost">'.($s['is_active']?'Deactivate':'Activate').'</button></form>';
        $b.='</div>'; }
    $b.='</section>';
    if ($user['role']==='admin') {
        $emps=allRows($db,"SELECT id,name FROM employees WHERE status='active' ORDER BY name");
        $b.='<form class="card" method="post"><h2>Add shift</h2>'.csrfField().'<input type="hidden" name="act" value="add_shift">'
          .'<label>Name<input name="name" required placeholder="General 9-6"></label><label>Start<input type="time" name="start_time" required></label>'
          .'<label>End (≤ start = overnight)<input type="time" name="end_time" required></label>'
          .'<label>Unpaid break minutes<input type="number" name="unpaid_break_minutes" value="60" min="0" max="480"></label>'
          .'<label>Grace minutes<input type="number" name="grace_minutes" value="10" min="0" max="120"></label><fieldset><legend>Weekdays</legend>';
        foreach($dayNames as $n=>$label)$b.='<label class="check"><input type="checkbox" name="weekdays[]" value="'.$n.'" '.($n<=5?'checked':'').'> '.$label.'</label> ';
        $b.='</fieldset><button class="btn">Add shift</button></form>'
          .'<form class="card" method="post"><h2>Assign shift</h2>'.csrfField().'<input type="hidden" name="act" value="assign"><label>Employee<select name="employee_id">';
        foreach($emps as $e2)$b.='<option value="'.(int)$e2['id'].'">'.e($e2['name']).'</option>';
        $b.='</select></label><label>Shift<select name="shift_id">';
        foreach($shifts as $s)if($s['is_active'])$b.='<option value="'.(int)$s['id'].'">'.e($s['name']).'</option>';
        $b.='</select></label><label>Effective from<input type="date" name="effective_from" required value="'.e($todayLocal).'"></label><button class="btn">Assign</button></form>';
    }
    $b.='<section class="card"><h2>Assignments</h2>';
    if(!$assigns)$b.='<p class="muted">None.</p>';
    foreach($assigns as $a){ $b.='<div class="item">'.e($a['emp']).' → '.e($a['shift']).' from '.e($a['effective_from']);
        if($user['role']==='admin')$b.=' <form method="post" class="inline">'.csrfField().'<input type="hidden" name="act" value="unassign"><input type="hidden" name="id" value="'.(int)$a['id'].'"><button class="btn ghost">Remove</button></form>';
        $b.='</div>'; }
    layout('Shifts',$user,$b.'</section>'); exit;
}
if ($route==='holidays') {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        checkCsrf(); if ($user['role']!=='admin') forbidden();
        try {
            if(($_POST['act']??'')==='delete'){q($db,'DELETE FROM holidays WHERE id=?',[(int)$_POST['id']]);flash('Holiday deleted.');}
            else { $d=$_POST['holiday_date']??''; $n=trim($_POST['name']??'');
                   if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$d)||$n==='')throw new DomainException('Date and name required.');
                   q($db,'INSERT INTO holidays(holiday_date,name,created_at) VALUES(?,?,?)',[$d,$n,nowUtc()]); flash('Holiday added.'); }
        } catch (DomainException|PDOException $ex) { flash($ex instanceof PDOException?'That date already has a holiday.':$ex->getMessage(),'err'); }
        redirect('holidays');
    }
    $rows=allRows($db,'SELECT * FROM holidays ORDER BY holiday_date');
    $b='<h1>Holidays</h1>';
    if($user['role']==='admin')$b.='<form class="card" method="post">'.csrfField().'<label>Date<input type="date" name="holiday_date" required></label><label>Name<input name="name" required></label><button class="btn">Add</button></form>';
    $b.='<section class="card">';
    if(!$rows)$b.='<p class="muted">No holidays configured.</p>';
    foreach($rows as $r){$b.='<div class="item"><strong>'.e($r['holiday_date']).'</strong> '.e($r['name']);
        if($user['role']==='admin')$b.=' <form method="post" class="inline">'.csrfField().'<input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="'.(int)$r['id'].'"><button class="btn ghost">Delete</button></form>';
        $b.='</div>';}
    layout('Holidays',$user,$b.'</section>'); exit;
}

/* ---------- reports + CSV ---------- */
function reportRows(PDO $db, array $user, string $month, int $dept): array {
    [$scopeSql,$scopeParams]=employeeScope($user);
    $where=[$scopeSql]; $params=$scopeParams;
    if($dept){$where[]='e.department_id=?';$params[]=$dept;}
    $emps=allRows($db,'SELECT e.*,d.name dept FROM employees e LEFT JOIN departments d ON d.id=e.department_id WHERE '.implode(' AND ',$where).' ORDER BY e.name',$params);
    $start=$month.'-01'; $end=date('Y-m-t',strtotime($start));
    $holidayCount=(int)one($db,'SELECT COUNT(*) c FROM holidays WHERE holiday_date BETWEEN ? AND ?',[$start,$end])['c'];
    // Weekdays (Mon-Fri) in month up to today = scheduled-day estimate.
    $sched=0; for($t=strtotime($start);$t<=strtotime(min($end,date('Y-m-d')));$t+=86400) if((int)date('N',$t)<=5)$sched++;
    $out=[];
    foreach($emps as $e2){
        $a=one($db,"SELECT COUNT(*) present, SUM(late_minutes>0) late_days, COALESCE(SUM(worked_minutes),0) worked, COALESCE(SUM(overtime_minutes),0) overtime
                    FROM attendance_days WHERE employee_id=? AND work_date BETWEEN ? AND ? AND status<>'open'",[$e2['id'],$start,$end]);
        $lv=allRows($db,"SELECT start_date,end_date FROM leave_requests WHERE employee_id=? AND status='approved' AND start_date<=? AND end_date>=?",[$e2['id'],$end,$start]);
        $leaveDays=0; foreach($lv as $l)$leaveDays+=leaveDays(max($l['start_date'],$start),min($l['end_date'],$end));
        $out[]=['code'=>$e2['code'],'name'=>$e2['name'],'dept'=>$e2['dept']??'','present'=>(int)$a['present'],
                'late_days'=>(int)($a['late_days']??0),'worked'=>(int)$a['worked'],'overtime'=>(int)$a['overtime'],
                'leave_days'=>$leaveDays,'absent_est'=>max(0,$sched-$holidayCount-(int)$a['present']-$leaveDays)];
    }
    return $out;
}
if ($route==='reports' || $route==='export_csv') {
    $month=preg_match('/^\d{4}-\d{2}$/',$_GET['month']??'')?$_GET['month']:substr($todayLocal,0,7);
    $dept=(int)($_GET['dept']??0);
    if ($route==='export_csv') {
        $from=$_GET['from']??''; $to=$_GET['to']??'';
        header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename="attendance-'.date('Ymd').'.csv"');
        $out=fopen('php://output','w');
        if ($from||$to) { // raw attendance export
            $where=[$scopeSql]; $params=$scopeParams;
            if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$from)){$where[]='d.work_date>=?';$params[]=$from;}
            if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$to)){$where[]='d.work_date<=?';$params[]=$to;}
            fputcsv($out,['work_date','code','employee','check_in_local','check_out_local','break_min','worked_min','late_min','overtime_min','status','timezone']);
            foreach(allRows($db,'SELECT d.*,e.name,e.code FROM attendance_days d JOIN employees e ON e.id=d.employee_id WHERE '.implode(' AND ',$where).' ORDER BY d.work_date,e.name LIMIT 5000',$params) as $r)
                fputcsv($out,[$r['work_date'],$r['code'],$r['name'],
                    ($r['corrected_in_utc']??$r['check_in_utc'])?utcToLocal($r['corrected_in_utc']??$r['check_in_utc'],tz())->format('Y-m-d H:i'):'',
                    ($r['corrected_out_utc']??$r['check_out_utc'])?utcToLocal($r['corrected_out_utc']??$r['check_out_utc'],tz())->format('Y-m-d H:i'):'',
                    $r['break_minutes'],$r['worked_minutes'],$r['late_minutes'],$r['overtime_minutes'],$r['status'],tz()]);
        } else {
            fputcsv($out,['month','code','employee','department','present_days','late_days','worked_hours','overtime_hours','approved_leave_days','absent_estimate']);
            foreach(reportRows($db,$user,$month,$dept) as $r)
                fputcsv($out,[$month,$r['code'],$r['name'],$r['dept'],$r['present'],$r['late_days'],round($r['worked']/60,2),round($r['overtime']/60,2),$r['leave_days'],$r['absent_est']]);
        }
        fclose($out); exit;
    }
    $rows=reportRows($db,$user,$month,$dept);
    $depts=allRows($db,'SELECT * FROM departments ORDER BY name');
    $b='<h1>Monthly report</h1><form class="card filters" method="get"><input type="hidden" name="r" value="reports">'
      .'<label>Month<input type="month" name="month" value="'.e($month).'"></label><label>Department<select name="dept"><option value="0">All</option>';
    foreach($depts as $d)$b.='<option value="'.(int)$d['id'].'" '.($dept==(int)$d['id']?'selected':'').'>'.e($d['name']).'</option>';
    $b.='</select></label><button class="btn">Run</button> <a class="btn ghost" href="?r=export_csv&month='.e($month).'&dept='.$dept.'">Export CSV</a></form>'
      .'<section class="card"><div class="tablewrap"><table><thead><tr><th>Employee</th><th>Dept</th><th>Present</th><th>Late days</th><th>Worked</th><th>Overtime</th><th>Leave</th><th>Absent (est.)</th></tr></thead><tbody>';
    foreach($rows as $r)$b.='<tr><td>'.e($r['name']).' <span class="muted">'.e($r['code']).'</span></td><td>'.e($r['dept']).'</td><td>'.$r['present'].'</td><td>'.$r['late_days'].'</td><td>'.fmtMinutes($r['worked']).'</td><td>'.fmtMinutes($r['overtime']).'</td><td>'.$r['leave_days'].'</td><td>'.$r['absent_est'].'</td></tr>';
    if(!$rows)$b.='<tr><td colspan="8" class="muted">No employees in scope.</td></tr>';
    $b.='</tbody></table></div><p class="muted">Absent estimate = Mon–Fri days so far this month − holidays − present − approved leave. Verify before payroll; payroll payout is not connected.</p></section>';
    layout('Reports',$user,$b); exit;
}

/* ---------- admin: users, settings, audit ---------- */
if ($route==='users') {
    if ($user['role']!=='admin') forbidden();
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        checkCsrf();
        try {
            $act=$_POST['act']??'';
            if ($act==='create') {
                $email=strtolower(trim($_POST['email']??'')); $pw=$_POST['password']??'';
                if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($pw)<8) throw new DomainException('Valid email and password ≥ 8 chars required.');
                q($db,'INSERT INTO users(name,email,password_hash,role,employee_id,created_at) VALUES(?,?,?,?,?,?)',
                  [trim($_POST['name']??''),$email,password_hash($pw,PASSWORD_DEFAULT),
                   in_array($_POST['role']??'',['admin','manager','employee'],true)?$_POST['role']:'employee',
                   ($_POST['employee_id']??'')!==''?(int)$_POST['employee_id']:null,nowUtc()]);
                flash('User created.');
            } elseif ($act==='update') {
                $id=(int)$_POST['id'];
                if ($id===(int)$user['id'] && (($_POST['role']??'')!=='admin' || empty($_POST['is_active'])))
                    throw new DomainException('You cannot demote/deactivate yourself.');
                q($db,'UPDATE users SET role=?,is_active=? WHERE id=?',
                  [in_array($_POST['role']??'',['admin','manager','employee'],true)?$_POST['role']:'employee',!empty($_POST['is_active'])?1:0,$id]);
                if (!empty($_POST['password'])) {
                    if (strlen($_POST['password'])<8) throw new DomainException('Password ≥ 8 chars.');
                    q($db,'UPDATE users SET password_hash=? WHERE id=?',[password_hash($_POST['password'],PASSWORD_DEFAULT),$id]);
                }
                flash('User updated.');
            }
            audit($db,(int)$user['id'],'user_'.$act);
        } catch (DomainException|PDOException $ex) { flash($ex instanceof PDOException?'Email/employee already has a login.':$ex->getMessage(),'err'); }
        redirect('users');
    }
    $rows=allRows($db,'SELECT u.*,e.name emp FROM users u LEFT JOIN employees e ON e.id=u.employee_id ORDER BY u.role,u.name');
    $emps=allRows($db,'SELECT e.id,e.name FROM employees e LEFT JOIN users u ON u.employee_id=e.id WHERE u.id IS NULL ORDER BY e.name');
    $b='<h1>Users & roles</h1><form class="card" method="post"><h2>Create login</h2>'.csrfField().'<input type="hidden" name="act" value="create">'
      .'<label>Name<input name="name" required></label><label>Email<input type="email" name="email" required></label>'
      .'<label>Password (min 8)<input type="password" name="password" required autocomplete="new-password"></label>'
      .'<label>Role<select name="role"><option>employee</option><option>manager</option><option>admin</option></select></label>'
      .'<label>Linked employee<select name="employee_id"><option value="">— none (admin only) —</option>';
    foreach($emps as $e2)$b.='<option value="'.(int)$e2['id'].'">'.e($e2['name']).'</option>';
    $b.='</select></label><button class="btn">Create</button></form><section class="card">';
    foreach($rows as $r){
        $b.='<form method="post" class="item row">'.csrfField().'<input type="hidden" name="act" value="update"><input type="hidden" name="id" value="'.(int)$r['id'].'">'
           .'<span><strong>'.e($r['name']).'</strong><br><span class="muted">'.e($r['email']).($r['emp']?' · '.e($r['emp']):'').'</span></span>'
           .'<select name="role">'; foreach(['admin','manager','employee'] as $role)$b.='<option '.($r['role']===$role?'selected':'').'>'.$role.'</option>';
        $b.='</select><label class="check"><input type="checkbox" name="is_active" value="1" '.($r['is_active']?'checked':'').'> active</label>'
           .'<input type="password" name="password" placeholder="New password (optional)" autocomplete="new-password"><button class="btn ghost">Save</button></form>';
    }
    layout('Users',$user,$b.'</section>'); exit;
}
if ($route==='settings') {
    if ($user['role']!=='admin') forbidden();
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        checkCsrf();
        $tzIn=$_POST['timezone']??'';
        if (!in_array($tzIn,timezone_identifiers_list(),true)) { flash('Invalid timezone.','err'); redirect('settings'); }
        setSetting($db,'app_name',trim($_POST['app_name']??'AttendanceDesk')?:'AttendanceDesk');
        setSetting($db,'timezone',$tzIn);
        setSetting($db,'geofence_enabled',!empty($_POST['geofence_enabled'])?'1':'0');
        setSetting($db,'geofence_enforce',!empty($_POST['geofence_enforce'])?'1':'0');
        setSetting($db,'geofence_lat',trim($_POST['geofence_lat']??''));
        setSetting($db,'geofence_lng',trim($_POST['geofence_lng']??''));
        setSetting($db,'geofence_radius_m',(string)max(10,(int)($_POST['geofence_radius_m']??300)));
        audit($db,(int)$user['id'],'settings_updated');
        flash('Settings saved.'); redirect('settings');
    }
    $tzs=['Asia/Kolkata','Asia/Dubai','Asia/Singapore','Europe/London','America/New_York','America/Chicago','America/Los_Angeles','Australia/Sydney','UTC'];
    $b='<h1>Settings</h1><form class="card" method="post">'.csrfField()
      .'<label>App name<input name="app_name" value="'.e(setting($db,'app_name','AttendanceDesk')).'"></label>'
      .'<label>Display / shift timezone<select name="timezone">';
    foreach($tzs as $t)$b.='<option '.(tz()===$t?'selected':'').'>'.$t.'</option>';
    $b.='</select></label><p class="muted">All timestamps are stored in UTC and converted to this timezone for display, work-date and shift windows (DST handled by PHP timezone rules).</p>'
      .'<fieldset><legend>Optional site geofence (browser-reported location, consent required)</legend>'
      .'<label class="check"><input type="checkbox" name="geofence_enabled" value="1" '.(setting($db,'geofence_enabled')==='1'?'checked':'').'> Enable geofence flagging</label>'
      .'<label class="check"><input type="checkbox" name="geofence_enforce" value="1" '.(setting($db,'geofence_enforce')==='1'?'checked':'').'> Block check-in when reported location is outside (spoofable — use with care)</label>'
      .'<label>Site latitude<input name="geofence_lat" value="'.e(setting($db,'geofence_lat')).'" placeholder="e.g. 21.145800"></label>'
      .'<label>Site longitude<input name="geofence_lng" value="'.e(setting($db,'geofence_lng')).'" placeholder="e.g. 79.088200"></label>'
      .'<label>Radius (metres)<input type="number" name="geofence_radius_m" min="10" value="'.e(setting($db,'geofence_radius_m','300')).'"></label></fieldset>'
      .'<button class="btn">Save</button></form>'
      .'<section class="card"><h2>Not connected in this build</h2><ul>'
      .'<li>Biometric / RFID devices — <strong>not connected</strong>; no device sync is faked. Punches are web-only.</li>'
      .'<li>Email / SMS notifications — <strong>not connected</strong> (no provider configured).</li>'
      .'<li>Payroll payout / payroll API — <strong>not connected</strong>; use CSV export.</li>'
      .'<li>Continuous GPS tracking — not implemented; location is a one-off, consented, browser-reported point per punch.</li></ul></section>';
    layout('Settings',$user,$b); exit;
}
if ($route==='audit') {
    if ($user['role']!=='admin') forbidden();
    [$page,$per]=pageParams();
    $total=(int)one($db,'SELECT COUNT(*) c FROM audit_logs')['c'];
    $rows=allRows($db,"SELECT a.*,u.name actor FROM audit_logs a LEFT JOIN users u ON u.id=a.actor_user_id ORDER BY a.id DESC LIMIT $per OFFSET ".(($page-1)*$per));
    $b='<h1>Audit log</h1><section class="card"><div class="tablewrap"><table><thead><tr><th>When</th><th>Actor</th><th>Action</th><th>Entity</th><th>Details</th></tr></thead><tbody>';
    foreach($rows as $r)$b.='<tr><td>'.fmtLocal($r['created_at']).'</td><td>'.e($r['actor']??'system').'</td><td>'.e($r['action']).'</td><td>'.e($r['entity']).' '.e($r['entity_id']).'</td><td>'.e($r['details']).'</td></tr>';
    $b.='</tbody></table></div>'.pager($page,(int)ceil($total/$per),'?r=audit').'</section>';
    layout('Audit log',$user,$b); exit;
}
if ($route==='profile') {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        checkCsrf();
        if (!password_verify($_POST['current']??'',$user['password_hash'])) flash('Current password is wrong.','err');
        elseif (strlen($_POST['new']??'')<8) flash('New password must be at least 8 characters.','err');
        else { q($db,'UPDATE users SET password_hash=? WHERE id=?',[password_hash($_POST['new'],PASSWORD_DEFAULT),$user['id']]);
               audit($db,(int)$user['id'],'password_changed'); flash('Password changed.'); }
        redirect('profile');
    }
    $emp=$myEmpId?one($db,'SELECT e.*,d.name dept,m.name manager FROM employees e LEFT JOIN departments d ON d.id=e.department_id LEFT JOIN employees m ON m.id=e.manager_id WHERE e.id=?',[$myEmpId]):null;
    $b='<h1>Profile</h1><section class="card"><p><strong>'.e($user['name']).'</strong> · '.e($user['email']).' · role '.badge($user['role']).'</p>'
      .($emp?'<p>'.e($emp['code']).' · '.e($emp['designation']).' · '.e($emp['dept']??'No department').' · Manager: '.e($emp['manager']??'—').'</p>':'<p class="muted">No employee record linked.</p>')
      .'</section><form class="card" method="post"><h2>Change password</h2>'.csrfField()
      .'<label>Current password<input type="password" name="current" required autocomplete="current-password"></label>'
      .'<label>New password (min 8)<input type="password" name="new" required autocomplete="new-password"></label>'
      .'<button class="btn">Change</button></form>';
    layout('Profile',$user,$b); exit;
}
http_response_code(404);
layout('Not found',$user,'<h1>404 — Page not found</h1><p><a href="?r=dashboard">Go to dashboard</a></p>');
