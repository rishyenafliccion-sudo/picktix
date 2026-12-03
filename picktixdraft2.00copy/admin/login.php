<?php
// PickTix Admin login. Only accounts whose role is 'admin' (users.role) can sign in here.
// Any other account (a customer, or the other staff role) is refused with the same message as a wrong password.
require __DIR__ . '/_bootstrap.php';

const MAX_TRIES    = 5;     // wrong attempts allowed...
const LOCK_SECONDS = 300;   // ...then locked out for this long (5 minutes)

// Where to go after logging in: only these pages, never an address taken from the URL.
$allowedNext = ['movies.php', 'users.php'];
$next = (string)($_GET['next'] ?? $_POST['next'] ?? DEFAULT_PAGE);
if (!in_array($next, $allowedNext, true)) $next = DEFAULT_PAGE;

try {
    if (isset($_SESSION['uid']) && is_role_session()) { header('Location: ' . $next); exit; }   // already signed in
} catch (PDOException $e) { /* shown below if it matters */ }

$error = '';
$lock  = $_SESSION['admin_lock'] ?? ['n' => 0, 'until' => 0];
$lockedFor = max(0, (int)$lock['until'] - time());

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        $error = 'Your session expired. Please try again.';
    } elseif ($lockedFor > 0) {
        $error = 'Too many wrong attempts. Try again in ' . max(1, (int)ceil($lockedFor / 60)) . ' minute(s).';
    } else {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pass  = (string)($_POST['password'] ?? '');
        try {
            $st = db()->prepare('SELECT id, email, first_name, middle_name, last_name, password_hash, role FROM users WHERE email = ?');
            $st->execute([$email]);
            $u = $st->fetch();

            // Always check a password so the response time doesn't reveal whether the email exists.
            $passOk = password_verify($pass, $u ? $u['password_hash'] : '$2y$10$Spaj6aOmD2VgvkOoLPJv9.IS.SIi.XwZ8Uy06R9UkQGIFs.wkiPzq');

            if ($u && $passOk && $u['role'] === ROLE) {
                session_regenerate_id(true);                     // new session id on login
                $_SESSION['csrf']   = bin2hex(random_bytes(32));
                $_SESSION['uid']    = (int)$u['id'];
                $_SESSION['uname']  = trim(implode(' ', array_filter([$u['first_name'], $u['middle_name'], $u['last_name']])));
                $_SESSION['uemail'] = $u['email'];
                unset($_SESSION['admin_lock']);
                try { db()->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')->execute([(int)$u['id']]); } catch (PDOException $e) {}
                header('Location: ' . $next);
                exit;
            }

            // Wrong email, password or role: count it, slow the attempt down, and lock after too many.
            $lock['n'] = (int)$lock['n'] + 1;
            if ($lock['n'] >= MAX_TRIES) { $lock = ['n' => 0, 'until' => time() + LOCK_SECONDS]; }
            $_SESSION['admin_lock'] = $lock;
            usleep(600000);
            $error = $lock['until'] > time()
                ? 'Too many wrong attempts. Try again in ' . (int)ceil(LOCK_SECONDS / 60) . ' minutes.'
                : 'Incorrect email or password.';
        } catch (PDOException $e) {
            $error = ($e->getCode() === '42S22')
                ? 'The database needs an update: run roles-migration.sql in phpMyAdmin.'
                : 'Could not reach the database. Is MySQL running in XAMPP?';
        }
    }
}

admin_head(ROLE_LABEL . ' login', '', false);
?>
  <div class="auth-wrap">
    <form class="auth-card" method="post" action="login.php" autocomplete="on">
      <h1>Admin login</h1>
      <p class="sub">For PickTix admin accounts only.</p>

      <?php if ($error): ?><div class="notice err" role="alert"><?= h($error) ?></div><?php endif; ?>

      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <input type="hidden" name="next" value="<?= h($next) ?>">

      <div class="field">
        <label for="a-email">Email</label>
        <input id="a-email" name="email" type="email" required autocomplete="username" autofocus value="<?= h($_POST['email'] ?? '') ?>">
      </div>
      <div class="field">
        <label for="a-pass">Password</label>
        <input id="a-pass" name="password" type="password" required autocomplete="current-password">
      </div>
      <button type="submit" class="btn primary">Log in</button>
      <p class="foot"><a href="<?= h(SITE_HOME) ?>">Back to PickTix</a></p>
    </form>
  </div>
<?php admin_foot(); ?>