<?php
// Logs the admin out. POST only (the Log out button in the admin menu), so a stray link can't log you out.
require __DIR__ . '/_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_ok()) {
    unset($_SESSION['uid'], $_SESSION['uname'], $_SESSION['uemail'], $_SESSION['codes'], $_SESSION['admin_flash'], $_SESSION['admin_lock']);
    session_regenerate_id(true);
}
header('Location: login.php');
exit;