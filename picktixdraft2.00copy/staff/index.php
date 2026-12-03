<?php
require __DIR__ . '/_bootstrap.php';
require_role();   // only accounts with the staff role get past this line

const PER_PAGE  = 50;
const SHOW_AT   = "TIMESTAMP(r.show_date, STR_TO_DATE(r.show_time, '%h:%i %p'))";   // showtime as a date+time
const ACTIVE    = "r.status IN ('reserved', 'confirmed')";                           // tickets that can still be used
const ISSUE_EXPR = '(t.f_dup OR t.f_format OR t.f_repeat OR t.f_stale OR t.f_noshowtime OR t.f_seats OR t.f_total)';

// The automatic checks: column => [short label, how serious, what it means]
const FLAGS = [
    'f_dup'        => ['Duplicate code',       'bad',  'Another reservation has the same ticket code.'],
    'f_noshowtime' => ['Showtime removed',     'bad',  'The showtime this ticket was booked for no longer exists in the schedule.'],
    'f_seats'      => ['Seat count mismatch',  'bad',  'The number of seats on record does not match the number the customer booked.'],
    'f_total'      => ['Price mismatch',       'bad',  'The total does not equal price per ticket x number of seats.'],
    'f_repeat'     => ['Repeat booking',       'warn', 'The same email has more than one active reservation for this exact showtime.'],
    'f_stale'      => ['Unconfirmed, show over', 'warn', 'The showtime has passed and the reservation was never confirmed (paid).'],
    'f_format'     => ['Odd code format',      'warn', 'Real ticket codes look like PT-3F9A2C. This one does not, so it may have been edited by hand.'],
];

// One row per reservation, with the checks computed as 0/1 columns (f_...).
function base_sql() {
    return
        'SELECT r.id, r.code, r.status, r.user_id, r.customer_name, r.customer_email, r.hall, r.show_date, r.show_time,
                r.seat_count, r.price_each, r.total, r.created_at,
                m.title, u.email AS account_email,
                ' . SHOW_AT . ' AS show_at,
                (SELECT GROUP_CONCAT(rs.seat_id) FROM reservation_seats rs WHERE rs.reservation_id = r.id) AS seats,
                ((SELECT COUNT(*) FROM reservations d WHERE d.code = r.code) > 1) AS f_dup,
                (r.code NOT REGEXP \'^PT-[0-9A-F]{6}$\') AS f_format,
                (' . ACTIVE . ' AND EXISTS (
                    SELECT 1 FROM reservations d
                     WHERE d.id <> r.id AND d.status IN (\'reserved\', \'confirmed\')
                       AND d.movie_id = r.movie_id AND d.show_date = r.show_date AND d.show_time = r.show_time
                       AND d.customer_email = r.customer_email)) AS f_repeat,
                (r.status = \'reserved\' AND ' . SHOW_AT . ' < NOW()) AS f_stale,
                (' . ACTIVE . ' AND s.id IS NULL) AS f_noshowtime,
                (' . ACTIVE . ' AND (SELECT COUNT(*) FROM reservation_seats rs WHERE rs.reservation_id = r.id) <> r.seat_count) AS f_seats,
                (ABS(r.total - r.price_each * r.seat_count) > 0.005) AS f_total
           FROM reservations r
           JOIN movies m          ON m.id = r.movie_id
           LEFT JOIN users u      ON u.id = r.user_id
           LEFT JOIN showtimes s  ON s.id = r.showtime_id';
}

function money($n) { return '₱' . rtrim(rtrim(number_format((float)$n, 2), '0'), '.'); }
function fmt_date($d) { return date('D, M j, Y', strtotime($d)); }
function fmt_dt($s)   { return date('M j, Y, g:i A', strtotime($s)); }
function seat_list($csv) {
    $seats = ($csv !== null && $csv !== '') ? explode(',', $csv) : [];
    usort($seats, 'strnatcasecmp');   // A2 before A10
    return $seats;
}
function active_flags($r) {
    $out = [];
    foreach (FLAGS as $col => [$label, $level, $tip]) if ((int)$r[$col] === 1) $out[] = [$label, $level, $tip];
    return $out;
}
// Staff may type the code with or without "PT-", with spaces, in any case.
function normalize_code($raw) {
    $c = strtoupper(preg_replace('/[\s\x00-\x1F]+/u', '', (string)$raw));
    if (preg_match('/^PT-?([0-9A-F]{6})$/', $c, $m)) return 'PT-' . $m[1];
    if (preg_match('/^[0-9A-F]{6}$/', $c))           return 'PT-' . $c;
    return mb_substr($c, 0, 30);
}
// The answer staff need at the door: [level ok|warn|bad, headline, detail]
function verdict($r, $today) {
    $st = $r['status'];
    if ((int)$r['f_dup'] === 1)                       return ['bad',  'Duplicate code', 'More than one reservation has this code. Check with a supervisor before admitting.'];
    if ($st === 'cancelled' || $st === 'expired')     return ['bad',  'Do not admit', 'This ticket was ' . $st . '.'];
    if ($r['show_date'] < $today)                     return ['bad',  'Showtime has passed', 'This ticket was for ' . fmt_date($r['show_date']) . ' at ' . $r['show_time'] . '.'];
    if ($r['show_date'] > $today)                     return ['warn', 'Not for today', 'Valid ticket, but the showing is on ' . fmt_date($r['show_date']) . ' at ' . $r['show_time'] . '.'];
    return ['ok', 'Valid: admit', 'Showing today at ' . $r['show_time'] . ' in ' . $r['hall'] . '.'];
}

$today = date('Y-m-d');

// ---------------------------------------------------------------------
//  Confirm payment: staff mark a reserved ticket as paid (reserved -> confirmed).
//  POST only, CSRF-checked, then redirect back to the ticket so a refresh never re-submits.
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        page_message(400, 'Session expired', 'That request could not be verified. Go back, reload the page and try again.', 'index.php', 'Back');
    }
    $code = normalize_code($_POST['code'] ?? '');
    if (($_POST['action'] ?? '') === 'confirm' && $code !== '') {
        try {
            // Only a still-reserved ticket whose showing is today or later can be confirmed.
            $st = db()->prepare("UPDATE reservations SET status = 'confirmed' WHERE code = ? AND status = 'reserved' AND show_date >= CURDATE()");
            $st->execute([$code]);
            if ($st->rowCount() === 1) flash('ok', 'Payment recorded: ' . $code . ' is now confirmed.');
            else flash('err', 'Could not confirm ' . $code . '. It may already be confirmed, cancelled, expired or for a past showing.');
        } catch (PDOException $e) {
            flash('err', 'Could not save. Please try again.');
        }
    }
    header('Location: index.php?verify=' . urlencode($code) . '#verify-h');
    exit;
}
$flash = $_SESSION['admin_flash'] ?? null;
unset($_SESSION['admin_flash']);

// ---------------------------------------------------------------------
//  Filters from the URL
// ---------------------------------------------------------------------
$VIEWS = [
    'all'    => 'All reservations',
    'active' => 'Active (reserved or confirmed)',
    'issues' => 'Needs attention',
    'closed' => 'Cancelled or expired',
];
$SORTS = [
    'booked'        => ['Newest bookings',        't.created_at DESC, t.id DESC'],
    'showtime'      => ['Showtime, soonest first', 't.show_at ASC, t.id ASC'],
    'showtime_desc' => ['Showtime, latest first',  't.show_at DESC, t.id DESC'],
];
$q    = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)($_GET['q'] ?? ''))), 0, 100);
$view = (string)($_GET['view'] ?? 'all');
if (!isset($VIEWS[$view])) $view = 'all';
$date = (string)($_GET['date'] ?? '');
if ($date === 'today') $date = $today;
if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $dm) || !checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1])) $date = '';
$sort = (string)($_GET['sort'] ?? '');
if (!isset($SORTS[$sort])) $sort = $date !== '' ? 'showtime' : 'booked';
$page = max(1, (int)($_GET['page'] ?? 1));
$verifyRaw = trim((string)($_GET['verify'] ?? ''));

$conds = []; $args = [];
if ($view === 'active') $conds[] = "t.status IN ('reserved', 'confirmed')";
if ($view === 'closed') $conds[] = "t.status IN ('cancelled', 'expired')";
if ($view === 'issues') $conds[] = ISSUE_EXPR;
if ($date !== '')       { $conds[] = 't.show_date = ?'; $args[] = $date; }
if ($q !== '') {
    $like = '%' . addcslashes($q, '\\%_') . '%';   // % and _ typed by staff are plain characters
    $conds[] = '(t.code LIKE ? OR t.customer_email LIKE ? OR t.customer_name LIKE ? OR t.title LIKE ?)';
    array_push($args, $like, $like, $like, $like);
}
$where = $conds ? ' WHERE ' . implode(' AND ', $conds) : '';

// ---------------------------------------------------------------------
//  Queries
// ---------------------------------------------------------------------
$verifyRows = null; $verifyCode = '';
try {
    $stats = db()->query(
        'SELECT COUNT(*) AS total,
                COALESCE(SUM(t.status IN (\'reserved\', \'confirmed\')), 0) AS active,
                COALESCE(SUM(t.status IN (\'reserved\', \'confirmed\') AND t.show_date = CURDATE()), 0) AS today,
                COALESCE(SUM(' . ISSUE_EXPR . '), 0) AS issues
           FROM (' . base_sql() . ') t'
    )->fetch();

    if ($verifyRaw !== '') {
        $verifyCode = normalize_code($verifyRaw);
        $st = db()->prepare('SELECT t.*, ' . ISSUE_EXPR . ' AS issue FROM (' . base_sql() . ') t WHERE t.code = ?');
        $st->execute([$verifyCode]);
        $verifyRows = $st->fetchAll();
    }

    $st = db()->prepare('SELECT COUNT(*) FROM (' . base_sql() . ') t' . $where);
    $st->execute($args);
    $matching = (int)$st->fetchColumn();

    $pages  = max(1, (int)ceil($matching / PER_PAGE));
    $page   = min($page, $pages);
    $offset = ($page - 1) * PER_PAGE;

    $st = db()->prepare(
        'SELECT t.*, ' . ISSUE_EXPR . ' AS issue FROM (' . base_sql() . ') t' . $where .
        ' ORDER BY ' . $SORTS[$sort][1] . ' LIMIT ' . PER_PAGE . ' OFFSET ' . $offset
    );
    $st->execute($args);
    $rows = $st->fetchAll();
} catch (PDOException $e) {
    if ($e->getCode() === '42S22') {   // showtime_id column missing: database.sql not re-imported yet
        page_message(500, 'Database needs an update', 'Re-import <code>database.sql</code> in phpMyAdmin to add the new reservation columns.');
    }
    page_message(500, 'Database error', 'Could not read the reservations. Is MySQL running in XAMPP?');
}

function page_url($over = []) {
    global $q, $view, $date, $sort, $page;
    $p = array_merge(['q' => $q, 'view' => $view === 'all' ? '' : $view, 'date' => $date, 'sort' => $sort, 'page' => $page > 1 ? $page : ''], $over);
    $p = array_filter($p, fn($v) => $v !== '' && $v !== null);
    return 'index.php' . ($p ? '?' . http_build_query($p) : '');
}

admin_head('Verify tickets', 'tickets');
?>
  <h1>Verify tickets</h1>
  <p class="sub">Check tickets at the door, confirm payment and spot problems. Times are Philippine time.</p>
  <?php if ($flash): ?><div class="notice <?= $flash[0] === 'ok' ? 'ok' : 'err' ?>" role="status"><?= h($flash[1]) ?></div><?php endif; ?>

  <!-- Check a ticket -->
  <section class="verify" aria-labelledby="verify-h">
    <h2 id="verify-h">Check a ticket</h2>
    <form method="get" action="index.php">
      <input id="verify-code" name="verify" type="text" maxlength="30" placeholder="PT-3F9A2C" autocomplete="off" autocapitalize="characters"
             spellcheck="false" aria-label="Ticket code" value="<?= h($verifyRaw) ?>" autofocus onfocus="this.select()">
      <button type="submit" class="btn primary">Check</button>
      <?php if ($verifyRaw !== ''): ?><a class="btn" href="<?= h(page_url(['verify' => ''])) ?>">Clear</a><?php endif; ?>
    </form>

    <?php if ($verifyRows !== null): ?>
      <?php if (!$verifyRows): ?>
        <div class="verdict bad" role="status">
          <p class="big">Not found</p>
          <p class="v-detail">There is no ticket with the code <b class="code"><?= h($verifyCode) ?></b>. Check the code, or search by the customer's email below.</p>
        </div>
      <?php else:
        $first = $verifyRows[0];
        [$level, $headline, $detail] = verdict($first, $today);
        $seats = seat_list($first['seats']);
      ?>
        <div class="verdict <?= h($level) ?>" role="status">
          <p class="big"><?= h($headline) ?></p>
          <p class="v-detail"><?= h($detail) ?></p>
        </div>
        <?php if (count($verifyRows) > 1): ?>
          <div class="verdict bad"><p class="big">Duplicate</p><p class="v-detail"><?= count($verifyRows) ?> reservations share this code. Check with a supervisor.</p></div>
        <?php endif; ?>
        <div class="detail-grid">
          <div><span>Ticket code</span><b class="code"><?= h($first['code']) ?></b></div>
          <div><span>Movie</span><b><?= h($first['title']) ?></b></div>
          <div><span>Showtime</span><b><?= h(fmt_date($first['show_date'])) ?>, <?= h($first['show_time']) ?></b> &middot; <?= h($first['hall']) ?></div>
          <div><span>Seats</span><b><?= $seats ? h(implode(', ', $seats)) : 'None on record' ?></b></div>
          <div><span>Customer</span><b><?= h($first['customer_name']) ?></b><br><?= h($first['customer_email']) ?></div>
          <div><span>Payment</span>
            <?php if ($first['status'] === 'confirmed'): ?><b>Confirmed</b><?php elseif ($first['status'] === 'reserved'): ?><b>Not paid yet</b>: collect <?= h(money($first['total'])) ?> at the counter<?php else: ?><b><?= h(ucfirst($first['status'])) ?></b><?php endif; ?>
          </div>
          <div><span>Total</span><b><?= h(money($first['total'])) ?></b> (<?= (int)$first['seat_count'] ?> &times; <?= h(money($first['price_each'])) ?>)</div>
          <div><span>Booked</span><b><?= h(fmt_dt($first['created_at'])) ?></b></div>
        </div>
        <?php if ($first['status'] === 'reserved' && $level !== 'bad' && count($verifyRows) === 1): ?>
          <form method="post" action="index.php" class="actions" onsubmit="return confirm('Mark this ticket as paid?');">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="confirm">
            <input type="hidden" name="code" value="<?= h($first['code']) ?>">
            <button type="submit" class="btn primary">Confirm payment received (<?= h(money($first['total'])) ?>)</button>
          </form>
        <?php endif; ?>
        <?php if ($fl = active_flags($first)): ?>
          <p class="v-flags"><?php foreach ($fl as [$label, $lv, $tip]): ?><span class="chip <?= h($lv) ?>" title="<?= h($tip) ?>"><?= h($label) ?></span> <?php endforeach; ?>
          <span class="muted small">Heads up: <?= h(implode(' ', array_map(fn($f) => $f[2], $fl))) ?></span></p>
        <?php endif; ?>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <!-- At a glance -->
  <div class="stats">
    <a class="stat" href="<?= h(page_url(['view' => '', 'date' => '', 'q' => '', 'page' => ''])) ?>"><b><?= (int)$stats['total'] ?></b><span>Reservations in total</span></a>
    <a class="stat" href="<?= h(page_url(['view' => 'active', 'date' => '', 'q' => '', 'page' => ''])) ?>"><b><?= (int)$stats['active'] ?></b><span>Active (reserved or confirmed)</span></a>
    <a class="stat" href="<?= h(page_url(['view' => 'active', 'date' => $today, 'q' => '', 'sort' => 'showtime', 'page' => ''])) ?>"><b><?= (int)$stats['today'] ?></b><span>Active tickets for today's shows</span></a>
    <a class="stat<?= (int)$stats['issues'] > 0 ? ' attn' : '' ?>" href="<?= h(page_url(['view' => 'issues', 'date' => '', 'q' => '', 'page' => ''])) ?>"><b><?= (int)$stats['issues'] ?></b><span>Need attention</span></a>
  </div>

  <!-- Filters -->
  <form class="toolbar" method="get" action="index.php" role="search">
    <div class="grow">
      <label for="r-q">Search code, email, name or movie</label>
      <input id="r-q" name="q" type="search" maxlength="100" value="<?= h($q) ?>" placeholder="e.g. santos@example.com">
    </div>
    <div>
      <label for="r-view">Show</label>
      <select id="r-view" name="view" onchange="this.form.submit()">
        <?php foreach ($VIEWS as $k => $label): ?><option value="<?= h($k) ?>" <?= $k === $view ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="r-date">Show date</label>
      <input id="r-date" name="date" type="date" value="<?= h($date) ?>" onchange="this.form.submit()">
    </div>
    <div>
      <label for="r-sort">Sort by</label>
      <select id="r-sort" name="sort" onchange="this.form.submit()">
        <?php foreach ($SORTS as $k => [$label]): ?><option value="<?= h($k) ?>" <?= $k === $sort ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
      </select>
    </div>
    <button type="submit" class="btn primary">Search</button>
    <a class="btn" href="<?= h(page_url(['date' => $today, 'sort' => 'showtime', 'page' => ''])) ?>">Today</a>
    <?php if ($q !== '' || $view !== 'all' || $date !== ''): ?><a class="btn" href="index.php">Clear</a><?php endif; ?>
  </form>

  <!-- Reservations -->
  <div class="table-wrap">
    <?php if (!$rows): ?>
      <div class="empty"><?= ($q !== '' || $view !== 'all' || $date !== '') ? 'No reservations match these filters.' : 'There are no reservations yet.' ?></div>
    <?php else: ?>
    <table>
      <thead>
        <tr><th>Ticket code</th><th>Customer email</th><th>Movie</th><th>Showtime</th><th>Booked</th><th>Seats</th><th>Total</th><th>Status and checks</th></tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $r):
        $closed = in_array($r['status'], ['cancelled', 'expired'], true);
        $flags  = active_flags($r);
        $cls = [];
        if ($closed) $cls[] = 'row-closed';
        if ((int)$r['f_dup'] === 1) $cls[] = 'row-dup';
        elseif ($flags && !$closed) $cls[] = 'row-issue';
        $isToday = $r['show_date'] === $today;
        $seats = seat_list($r['seats']);
      ?>
        <tr class="<?= h(implode(' ', $cls)) ?>">
          <td data-label="Ticket code"><a class="code" href="<?= h(page_url(['verify' => $r['code']]) . '#verify-h') ?>" title="Check this ticket"><?= h($r['code']) ?></a></td>
          <td data-label="Email">
            <?= h($r['customer_email']) ?>
            <div class="small muted"><?= h($r['customer_name']) ?><?= $r['user_id'] === null ? ' &middot; Guest' : '' ?></div>
            <?php if ($r['account_email'] !== null && strcasecmp($r['account_email'], $r['customer_email']) !== 0): ?>
              <div class="small muted">Account: <?= h($r['account_email']) ?></div>
            <?php endif; ?>
          </td>
          <td data-label="Movie"><span class="title"><?= h($r['title']) ?></span></td>
          <td data-label="Showtime">
            <?= h(fmt_date($r['show_date'])) ?><?= $isToday ? ' <span class="pill ok">Today</span>' : '' ?>
            <div class="small muted"><?= h($r['show_time']) ?> &middot; <?= h($r['hall']) ?></div>
          </td>
          <td data-label="Booked"><?= h(fmt_dt($r['created_at'])) ?></td>
          <td data-label="Seats"><?= $seats ? h(implode(', ', $seats)) : '<span class="muted">' . ($closed ? 'Released' : 'None') . '</span>' ?></td>
          <td data-label="Total"><?= h(money($r['total'])) ?></td>
          <td data-label="Status">
            <?php
              $pill = ['reserved' => ['Reserved', 'warn'], 'confirmed' => ['Confirmed', 'ok'], 'cancelled' => ['Cancelled', 'bad'], 'expired' => ['Expired', 'bad']][$r['status']] ?? [ucfirst($r['status']), ''];
            ?>
            <span class="pill <?= h($pill[1]) ?>"><?= h($pill[0]) ?></span>
            <?php foreach ($flags as [$label, $lv, $tip]): ?>
              <span class="chip <?= h($lv) ?>" title="<?= h($tip) ?>"><?= h($label) ?></span>
            <?php endforeach; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>

  <?php if ($matching > 0): ?>
  <div class="pager">
    <span><?= $offset + 1 ?>&ndash;<?= $offset + count($rows) ?> of <?= $matching ?> reservation<?= $matching === 1 ? '' : 's' ?></span>
    <span>
      <?php if ($page > 1): ?><a class="btn" href="<?= h(page_url(['page' => $page - 1])) ?>">Previous</a><?php endif; ?>
      <?php if ($page < $pages): ?><a class="btn" href="<?= h(page_url(['page' => $page + 1])) ?>">Next</a><?php endif; ?>
    </span>
  </div>
  <?php endif; ?>

  <details class="legend">
    <summary>What the checks mean</summary>
    <ul>
      <?php foreach (FLAGS as [$label, $lv, $tip]): ?>
        <li><span class="chip <?= h($lv) ?>"><?= h($label) ?></span> <?= h($tip) ?></li>
      <?php endforeach; ?>
    </ul>
    <p class="muted small">Red checks need action before admitting. Amber ones are worth a look. Cancelled and expired tickets are greyed out and are never valid.</p>
  </details>
<?php admin_foot(); ?>