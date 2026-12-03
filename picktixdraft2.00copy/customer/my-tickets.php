<?php
// PickTix "My tickets": every reservation on the logged-in account, upcoming and past.
// Open it at http://localhost/picktix/my-tickets.php (there's a "My tickets" link in the site menu once you log in).
// It uses the same login session as the main site, so there is nothing separate to sign in to.

date_default_timezone_set('Asia/Manila');
session_start();
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

// ---- Settings (keep in sync with api.php) ----
const DB_HOST      = '127.0.0.1';
const DB_NAME      = 'picktix';
const DB_USER      = 'root';
const DB_PASS      = '';
const DB_TZ_OFFSET = '+08:00';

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
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function money($n) { return '₱' . rtrim(rtrim(number_format((float)$n, 2), '0'), '.'); }
function initials($t) {
    $out = '';
    foreach (array_slice(preg_split('/\s+/u', trim($t)), 0, 2) as $w) $out .= mb_substr($w, 0, 1);
    return mb_strtoupper($out);
}
// Posters are checked again here even though the admin page validates them: only a link or a file in posters/.
function poster_src($p) {
    if (!is_string($p) || $p === '') return null;
    return preg_match('#^(https?://[^\s\'"()<>\\\\]+|posters/[A-Za-z0-9._-]+)$#i', $p) ? $p : null;
}

function message_page($code, $title, $text, $linkHref, $linkText) {
    http_response_code($code);
    page_top('My tickets');
    echo '<div class="empty big"><h1>' . h($title) . '</h1><p>' . h($text) . '</p><a class="btn" href="' . h($linkHref) . '">' . h($linkText) . '</a></div>';
    page_bottom();
    exit;
}

function page_top($title) { ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= h($title) ?> · PickTix</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
  :root{ --paper:#F7F2E9; --paper-2:#EFE7D8; --ink:#241B14; --ink-soft:#6E5F52; --marquee:#8C1F28; --marquee-dark:#6B171E;
         --gold:#B8862E; --ok:#2F6B3A; --line:rgba(36,27,20,0.14); }
  *{box-sizing:border-box;}
  body{margin:0; background:var(--paper); color:var(--ink); font-family:'Inter',sans-serif; -webkit-font-smoothing:antialiased;}
  h1,h2,.display{font-family:'Fraunces',serif; font-weight:600;}
  a{color:var(--marquee);}
  :focus-visible{outline:2px solid var(--marquee); outline-offset:2px;}
  header.top{display:flex; align-items:center; justify-content:space-between; gap:12px; padding:14px 20px; border-bottom:1px solid var(--line);}
  header.top .brand{font-family:'Fraunces',serif; font-weight:600; font-size:20px; color:var(--ink); text-decoration:none;}
  header.top .brand em{font-style:italic; color:var(--marquee);}
  header.top a.back{font-size:14px; font-weight:600; text-decoration:none; padding:8px 12px; border-radius:20px;}
  header.top a.back:hover{background:var(--paper-2);}
  main{max-width:760px; margin:0 auto; padding:26px 20px 64px;}
  h1{font-size:clamp(26px,4vw,34px); margin:0 0 6px; line-height:1.1;}
  .sub{margin:0 0 26px; color:var(--ink-soft); font-size:15px; line-height:1.5;}
  h2{font-size:20px; margin:34px 0 14px;}
  h2 small{font-family:'Inter',sans-serif; font-size:13px; font-weight:500; color:var(--ink-soft); margin-left:6px;}

  .ticket{display:flex; gap:16px; background:var(--paper-2); border:1px solid var(--line); border-radius:14px; padding:16px; margin:0 0 14px;}
  .poster{flex:none; width:72px; height:100px; border-radius:6px; overflow:hidden; display:flex; align-items:center; justify-content:center; color:#fff; font-family:'Fraunces',serif; font-size:26px; font-weight:600; background-size:cover; background-position:center;}
  .poster img{width:100%; height:100%; object-fit:cover; display:block;}
  .body{flex:1; min-width:0;}
  .top-row{display:flex; justify-content:space-between; align-items:flex-start; gap:10px;}
  .body h3{font-family:'Fraunces',serif; font-size:19px; font-weight:600; margin:0 0 4px; line-height:1.2;}
  .when{margin:0 0 10px; font-size:14px; color:var(--ink-soft);}
  .seats{display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin:0 0 14px; font-size:13px; color:var(--ink-soft);}
  .seat{background:var(--paper); border:1px solid var(--line); border-radius:6px; padding:3px 9px; font-weight:600; font-size:13px; color:var(--ink);}
  .pill{flex:none; display:inline-block; font-size:12px; font-weight:600; padding:4px 10px; border-radius:12px; border:1px solid var(--line); background:var(--paper); white-space:nowrap;}
  .pill.reserved{color:#7A5614; background:#F6EBD3; border-color:#E4CF9F;}
  .pill.confirmed{color:var(--ok); background:#E8F1E9; border-color:#B9D4BD;}
  .pill.cancelled,.pill.expired{color:var(--marquee-dark); background:#F8E6E7; border-color:#E5B8BB;}
  .stub{display:flex; flex-wrap:wrap; gap:14px 28px; align-items:flex-end; border-top:2px dashed var(--line); padding-top:12px;}
  .stub .lbl{display:block; font-size:12px; color:var(--ink-soft); margin-bottom:3px;}
  .code{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:22px; font-weight:700; letter-spacing:.06em;}
  .stub b{font-weight:600; font-size:15px;}
  .copy{margin-left:8px; border:1px solid var(--line); background:var(--paper); color:var(--ink); border-radius:8px; padding:4px 10px; font:inherit; font-size:12px; font-weight:600; cursor:pointer; vertical-align:3px;}
  .copy:hover{background:#fff;}
  .note{margin:10px 0 0; font-size:13px; color:var(--ink-soft);}
  .ticket.closed{background:var(--paper); }
  .ticket.closed .code{text-decoration:line-through; color:var(--ink-soft);}
  .ticket.past .poster{filter:grayscale(.6); opacity:.85;}

  .empty{padding:28px 16px; text-align:center; color:var(--ink-soft); border:1px dashed var(--line); border-radius:12px; font-size:14px;}
  .empty.big{margin-top:48px; border:0;}
  .empty.big h1{color:var(--ink); font-size:26px;}
  .empty p{margin:0 0 16px; line-height:1.5;}
  .btn{display:inline-block; background:var(--marquee); color:#fff; border-radius:8px; padding:11px 18px; font-weight:600; font-size:14px; text-decoration:none;}
  .btn:hover{background:var(--marquee-dark);}
  .fine{margin-top:30px; font-size:13px; color:var(--ink-soft); line-height:1.5;}

  @media (max-width:520px){
    .ticket{padding:14px; gap:12px;}
    .poster{width:56px; height:78px; font-size:20px;}
    .top-row{flex-direction:column; gap:6px;}
    .code{font-size:20px;}
  }
</style>
</head>
<body>
<header class="top">
  <a class="brand" href="index.html">Pick <em>Tix</em></a>
  <a class="back" href="index.html">Back to PickTix</a>
</header>
<main>
<?php }
function page_bottom() { ?>
</main>
</body>
</html>
<?php }

// =====================================================================
//  Must be logged in. Guests have no account, so nothing is stored under one.
// =====================================================================
$uid = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
if ($uid <= 0) {
    message_page(401, 'Please log in', 'Log in to see the tickets on your account.', 'index.html', 'Go to PickTix');
}

try {
    $st = db()->prepare(
        "SELECT r.code, r.status, r.hall, r.show_date, r.show_time, r.total, r.created_at,
                m.title, m.poster, m.color1, m.color2,
                TIMESTAMP(r.show_date, STR_TO_DATE(r.show_time, '%h:%i %p')) AS show_at,
                (r.status IN ('reserved', 'confirmed')
                 AND TIMESTAMP(r.show_date, STR_TO_DATE(r.show_time, '%h:%i %p')) >= NOW()) AS upcoming,
                (SELECT GROUP_CONCAT(rs.seat_id) FROM reservation_seats rs WHERE rs.reservation_id = r.id) AS seats
           FROM reservations r
           JOIN movies m ON m.id = r.movie_id
          WHERE r.user_id = ?"
    );
    $st->execute([$uid]);
    $rows = $st->fetchAll();
} catch (PDOException $e) {
    message_page(500, 'Something went wrong', 'We could not load your tickets. Check that MySQL is running in XAMPP, then try again.', 'my-tickets.php', 'Try again');
}

$upcoming = array_values(array_filter($rows, fn($r) => (int)$r['upcoming'] === 1));
$past     = array_values(array_filter($rows, fn($r) => (int)$r['upcoming'] !== 1));
usort($upcoming, fn($a, $b) => strcmp($a['show_at'], $b['show_at']));   // soonest show first
usort($past,     fn($a, $b) => strcmp($b['show_at'], $a['show_at']));   // most recent first

function render_ticket($r, $isUpcoming) {
    $status = $r['status'];
    $closed = in_array($status, ['cancelled', 'expired'], true);
    $seats  = $r['seats'] !== null && $r['seats'] !== '' ? explode(',', $r['seats']) : [];
    usort($seats, 'strnatcasecmp');                       // A2 before A10

    if ($closed)             { $label = ucfirst($status); $cls = $status; }
    elseif (!$isUpcoming)    { $label = 'Past showing';   $cls = ''; }
    elseif ($status === 'confirmed') { $label = 'Confirmed'; $cls = 'confirmed'; }
    else                     { $label = 'Reserved';       $cls = 'reserved'; }

    $img = poster_src($r['poster']);
    $bg  = 'background:linear-gradient(160deg,' . h($r['color1']) . ',' . h($r['color2']) . ');';
    ?>
    <article class="ticket<?= $closed ? ' closed' : '' ?><?= $isUpcoming ? '' : ' past' ?>">
      <div class="poster" style="<?= $bg ?>">
        <?php if ($img): ?><img src="<?= h($img) ?>" alt="" loading="lazy" onerror="this.remove()"><?php else: ?><?= h(initials($r['title'])) ?><?php endif; ?>
      </div>
      <div class="body">
        <div class="top-row">
          <h3><?= h($r['title']) ?></h3>
          <span class="pill <?= h($cls) ?>"><?= h($label) ?></span>
        </div>
        <p class="when"><?= h(date('D, M j, Y', strtotime($r['show_date']))) ?> &middot; <?= h($r['show_time']) ?> &middot; <?= h($r['hall']) ?></p>
        <div class="seats">
          <?php if ($seats): ?>
            <?= count($seats) === 1 ? 'Seat' : 'Seats' ?>
            <?php foreach ($seats as $s): ?><span class="seat"><?= h($s) ?></span><?php endforeach; ?>
          <?php else: ?>
            <?= $closed ? 'Seats released' : 'No seats on record' ?>
          <?php endif; ?>
        </div>
        <div class="stub">
          <div>
            <span class="lbl">Ticket code</span>
            <span class="code"><?= h($r['code']) ?></span><?php if (!$closed): ?><button type="button" class="copy" data-code="<?= h($r['code']) ?>">Copy</button><?php endif; ?>
          </div>
          <div><span class="lbl">Total</span><b><?= h(money($r['total'])) ?></b></div>
          <div><span class="lbl">Booked</span><b><?= h(date('M j, Y, g:i A', strtotime($r['created_at']))) ?></b></div>
        </div>
        <?php if ($isUpcoming && $status === 'reserved'): ?>
          <p class="note">Show this code at the cinema counter and pay for your tickets there.</p>
        <?php elseif ($closed): ?>
          <p class="note">This ticket is no longer valid.</p>
        <?php endif; ?>
      </div>
    </article>
    <?php
}

page_top('My tickets');
?>
  <h1>My tickets</h1>
  <p class="sub">Show your ticket code at the cinema. Your reservations are listed here with their seats and showtimes.</p>

  <h2>Upcoming <small><?= count($upcoming) ?></small></h2>
  <?php if (!$upcoming): ?>
    <div class="empty">
      <p>You have no upcoming tickets.</p>
      <a class="btn" href="index.html">Browse films</a>
    </div>
  <?php else: foreach ($upcoming as $r) render_ticket($r, true); endif; ?>

  <?php if ($past): ?>
    <h2>Past and cancelled <small><?= count($past) ?></small></h2>
    <?php foreach ($past as $r) render_ticket($r, false); ?>
  <?php endif; ?>

  <p class="fine">Reservations made as a guest aren't linked to an account, so they don't appear here. Keep the code you were given.</p>

<script>
  // "Copy" button next to each active ticket code
  document.addEventListener('click', function (e) {
    var b = e.target.closest('.copy');
    if (!b) return;
    var code = b.getAttribute('data-code');
    function done(ok) { b.textContent = ok ? 'Copied' : 'Press Ctrl+C'; setTimeout(function () { b.textContent = 'Copy'; }, 1600); }
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(code).then(function () { done(true); }, function () { done(false); });
    } else {
      var t = document.createElement('textarea'); t.value = code; document.body.appendChild(t); t.select();
      try { done(document.execCommand('copy')); } catch (err) { done(false); }
      document.body.removeChild(t);
    }
  });
</script>
<?php page_bottom(); ?>