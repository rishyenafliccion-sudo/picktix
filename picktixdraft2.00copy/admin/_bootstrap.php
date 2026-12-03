<?php
// Shared by the admin pages: settings, database, the role check, CSRF token and page layout.
// This file is not a page. Opening it directly shows nothing.
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) { http_response_code(404); exit; }

date_default_timezone_set('Asia/Manila');
session_start();
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

// ---- Settings (keep in sync with customer/api.php and the other role folder) ----
const DB_HOST      = '127.0.0.1';
const DB_NAME      = 'picktix';
const DB_USER      = 'root';
const DB_PASS      = '';
const DB_TZ_OFFSET = '+08:00';   // Philippine time, so dates shown here match the site

// Which role this folder is for. Only accounts whose users.role equals ROLE can get in.
// Roles: customer (customer/ folder), staff (staff/ folder), admin (admin/ folder).
const ROLE         = 'admin';
const ROLE_LABEL   = 'Admin';
const DEFAULT_PAGE = 'movies.php';   // first page after logging in
const SITE_HOME    = '../customer/index.html';

function db() {
    static $pdo = null;
    if (!$pdo) {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '" . DB_TZ_OFFSET . "'",
        ]);
    }
    return $pdo;
}

// Escape for HTML output. Everything that came from the database or the user goes through this.
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function page_message($code, $title, $text, $linkHref = SITE_HOME, $linkText = 'Back to PickTix') {
    http_response_code($code);
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>' . h($title) . '</title>'
       . '<body style="font-family:system-ui,sans-serif; background:#F7F2E9; color:#241B14; display:grid; place-items:center; min-height:100vh; margin:0;">'
       . '<div style="max-width:420px; padding:24px; text-align:center;"><h1 style="font-size:22px; margin:0 0 8px;">' . h($title) . '</h1>'
       . '<p style="color:#6E5F52; line-height:1.5; margin:0 0 18px;">' . $text . '</p>'
       . '<a href="' . h($linkHref) . '" style="color:#8C1F28; font-weight:600;">' . h($linkText) . '</a></div></body></html>';
    exit;
}

// ---- CSRF token: every form carries it, every POST must return it ----
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf'];
function csrf_ok() { return hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? '')); }

function flash($type, $msg) { $_SESSION['admin_flash'] = [$type, $msg]; }

// =====================================================================
//  Access control: the logged-in account's role must be exactly ROLE.
//  Re-read from the database on EVERY request, so a role change takes effect immediately.
//  (An admin is NOT let into the staff folder or the other way round: each role only does its own job.)
// =====================================================================
function is_role_session() {
    $uid = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    if ($uid <= 0) return false;
    $st = db()->prepare('SELECT role FROM users WHERE id = ?');
    $st->execute([$uid]);
    $u = $st->fetch();
    return $u && $u['role'] === ROLE;
}

// Call at the top of every page in this folder (not login.php).
function require_role() {
    try {
        if (isset($_SESSION['uid']) && is_role_session()) return;
    } catch (PDOException $e) {
        if ($e->getCode() === '42S22') {   // unknown column: roles-migration.sql hasn't been run yet
            page_message(500, 'Database needs an update', 'Run <code>roles-migration.sql</code> in phpMyAdmin to add the <code>role</code> column.');
        }
        page_message(500, 'Database error', 'Could not reach the database. Is MySQL running in XAMPP?');
    }
    if (empty($_SESSION['uid'])) {
        header('Location: login.php?next=' . urlencode(basename($_SERVER['SCRIPT_NAME'])));
        exit;
    }
    page_message(403, ROLE_LABEL . ' only', 'This area is only for PickTix ' . strtolower(ROLE_LABEL) . ' accounts.', 'login.php', 'Log in as ' . strtolower(ROLE_LABEL));
}

// ---- Page layout shared by every page in this folder ----
function admin_head($title, $active, $showNav = true) {
    $links = ['movies' => ['Movies', 'movies.php'], 'users' => ['Users', 'users.php']];
    global $csrf;
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= h($title) ?> · PickTix <?= h(ROLE_LABEL) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= h(ROLE) ?>.css">
</head>
<body>
<header class="top">
  <div class="brand">Pick<em>Tix</em><small><?= h(ROLE_LABEL) ?></small></div>
  <?php if ($showNav): ?>
  <nav aria-label="<?= h(ROLE_LABEL) ?>">
    <?php foreach ($links as $key => [$label, $href]): ?>
      <a href="<?= h($href) ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>><?= h($label) ?></a>
    <?php endforeach; ?>
    <span class="sep" aria-hidden="true"></span>
    <a href="<?= h(SITE_HOME) ?>">View site</a>
    <form method="post" action="logout.php" class="inline">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <button type="submit" class="navbtn">Log out</button>
    </form>
  </nav>
  <?php endif; ?>
</header>
<main>
<?php
}
function admin_foot() {
    ?>
</main>
</body>
</html>
<?php
}