<?php
declare(strict_types=1);
// One-time installer: creates MySQL schema + first admin, writes config/config.php, then locks itself.
// Delete this file after installation.
$root = dirname(__DIR__);
$lock = $root . '/storage/install.lock';
$cfgFile = $root . '/config/config.php';
function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
if (is_file($lock) || is_file($cfgFile)) {
    http_response_code(403);
    exit('Installer is locked (config already exists). Delete public/install.php. To reinstall, remove config/config.php and storage/install.lock yourself.');
}
$errors = []; $done = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $host = trim($_POST['db_host'] ?? 'localhost'); $port = (int)($_POST['db_port'] ?? 3306);
    $name = trim($_POST['db_name'] ?? ''); $user = trim($_POST['db_user'] ?? ''); $pass = $_POST['db_pass'] ?? '';
    $adminName = trim($_POST['admin_name'] ?? ''); $adminEmail = strtolower(trim($_POST['admin_email'] ?? ''));
    $adminPass = $_POST['admin_pass'] ?? ''; $tz = $_POST['timezone'] ?? 'Asia/Kolkata';
    if ($name===''||$user===''||$adminName===''||!filter_var($adminEmail,FILTER_VALIDATE_EMAIL)) $errors[]='Fill database name/user and a valid admin name/email.';
    if (strlen($adminPass) < 10) $errors[]='Admin password must be at least 10 characters.';
    if (!in_array($tz, timezone_identifiers_list(), true)) $errors[]='Invalid timezone.';
    if (!$errors) {
        try {
            $pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass,
                [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
            if ((int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn() > 0
                && $pdo->query("SHOW TABLES LIKE 'users'")->fetch()) {
                throw new RuntimeException('Database already contains a users table — refusing to overwrite. Use an empty database.');
            }
            $sql = file_get_contents($root . '/database/schema.sql');
            foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', $sql))) as $stmt) {
                $stmt = preg_replace('/^--.*$/m', '', $stmt);
                if (trim($stmt) !== '') $pdo->exec($stmt);
            }
            $now = gmdate('Y-m-d H:i:s');
            $pdo->prepare('INSERT INTO users(name,email,password_hash,role,created_at) VALUES(?,?,?,?,?)')
                ->execute([$adminName,$adminEmail,password_hash($adminPass,PASSWORD_DEFAULT),'admin',$now]);
            $pdo->prepare("INSERT INTO settings(k,v) VALUES('timezone',?) ON DUPLICATE KEY UPDATE v=VALUES(v)")->execute([$tz]);
            @mkdir($root.'/storage',0775,true); @mkdir($root.'/config',0775,true);
            $cfg = "<?php\nreturn ".var_export(['db_host'=>$host,'db_port'=>$port,'db_name'=>$name,'db_user'=>$user,'db_pass'=>$pass],true).";\n";
            if (file_put_contents($cfgFile,$cfg)===false) throw new RuntimeException('Could not write config/config.php — check folder permissions.');
            @chmod($cfgFile,0640);
            file_put_contents($lock, $now);
            $done = true;
        } catch (Throwable $e) { $errors[] = $e->getMessage(); }
    }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Install · Attendance</title><link rel="stylesheet" href="assets/css/app.css"></head><body><main>
<h1>Install Employee Attendance</h1>
<?php if ($done): ?><div class="card"><h2>✅ Installed</h2><p>Admin created. <strong>Delete public/install.php now</strong>, then <a href="index.php?r=login">login</a>.</p></div>
<?php else: ?>
<?php foreach($errors as $e): ?><div class="alert err"><?=h($e)?></div><?php endforeach; ?>
<p>Requires PHP 8.3+ with pdo_mysql, and an <strong>empty</strong> MySQL 8 database. Nothing is wiped.</p>
<form class="card" method="post">
<label>DB host<input name="db_host" value="localhost" required></label>
<label>DB port<input name="db_port" type="number" value="3306" required></label>
<label>DB name<input name="db_name" required></label>
<label>DB user<input name="db_user" required></label>
<label>DB password<input name="db_pass" type="password"></label>
<label>Admin name<input name="admin_name" required></label>
<label>Admin email<input name="admin_email" type="email" required></label>
<label>Admin password (min 10 — you choose it)<input name="admin_pass" type="password" required autocomplete="new-password"></label>
<label>Timezone<select name="timezone"><option>Asia/Kolkata</option><option>Asia/Dubai</option><option>Europe/London</option><option>America/New_York</option><option>UTC</option></select></label>
<button class="btn">Install</button></form>
<?php endif; ?></main></body></html>
