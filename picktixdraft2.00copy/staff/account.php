<?php
// Change the admin password. Needs the current password, so a left-open browser can't be used to lock you out.
require __DIR__ . '/_bootstrap.php';
require_role();

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        page_message(400, 'Session expired', 'That request could not be verified. Go back, reload the page and try again.', 'account.php', 'Back');
    }
    $current = (string)($_POST['current'] ?? '');
    $new     = (string)($_POST['new'] ?? '');
    $confirm = (string)($_POST['confirm'] ?? '');

    try {
        $st = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
        $st->execute([(int)$_SESSION['uid']]);
        $hash = (string)$st->fetchColumn();

        if (!password_verify($current, $hash))      $errors[] = 'Your current password is not correct.';
        if (strlen($new) < 8)                       $errors[] = 'The new password must be at least 8 characters.';
        if (strlen($new) > 72)                      $errors[] = 'The new password can be at most 72 characters.';   // bcrypt limit
        if ($new !== $confirm)                      $errors[] = 'The new password and its confirmation do not match.';
        if ($new !== '' && $new === $current)       $errors[] = 'Choose a password different from the current one.';

        if (!$errors) {
            db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($new, PASSWORD_DEFAULT), (int)$_SESSION['uid']]);
            session_regenerate_id(true);
            flash('ok', 'Password changed.');
            header('Location: account.php');
            exit;
        }
    } catch (PDOException $e) {
        $errors[] = 'Could not save. Please try again.';
    }
}

$flash = $_SESSION['admin_flash'] ?? null;
unset($_SESSION['admin_flash']);

admin_head('Account', 'account');
?>
  <h1>Account</h1>
  <p class="sub">You are signed in as <b><?= h($_SESSION['uemail'] ?? '') ?></b> (<?= h(ROLE_LABEL) ?> account).</p>

  <?php if ($flash): ?><div class="notice <?= $flash[0] === 'ok' ? 'ok' : 'err' ?>" role="status"><?= h($flash[1]) ?></div><?php endif; ?>

  <section class="card narrow">
    <h2>Change password</h2>
    <?php if ($errors): ?>
      <div class="notice err" role="alert">Please fix the following:
        <ul><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul>
      </div>
    <?php endif; ?>
    <form method="post" action="account.php" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <div class="grid" style="grid-template-columns:1fr; gap:14px;">
        <div>
          <label for="p-cur">Current password</label>
          <input id="p-cur" name="current" type="password" required autocomplete="current-password">
        </div>
        <div>
          <label for="p-new">New password</label>
          <input id="p-new" name="new" type="password" required minlength="8" maxlength="72" autocomplete="new-password">
          <p class="hint">At least 8 characters.</p>
        </div>
        <div>
          <label for="p-conf">Confirm new password</label>
          <input id="p-conf" name="confirm" type="password" required minlength="8" maxlength="72" autocomplete="new-password">
        </div>
      </div>
      <div class="actions"><button type="submit" class="btn primary">Change password</button></div>
    </form>
  </section>
<?php admin_foot(); ?>