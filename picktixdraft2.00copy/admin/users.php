<?php
require __DIR__ . '/_bootstrap.php';
require_role();   // only accounts with the admin role get past this line

const PER_PAGE = 25;

// Sort options (a whitelist: the chosen key picks one of these fixed ORDER BY strings, user input never goes into SQL).
$SORTS = [
    'joined' => ['Newest sign-ups', 'u.created_at DESC, u.id DESC'],
    'login'  => ['Latest login',    'u.last_login IS NULL, u.last_login DESC, u.id DESC'],   // people who never logged in go last
    'name'   => ['Name A to Z',     'u.last_name, u.first_name, u.id'],
];

$q    = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)($_GET['q'] ?? ''))), 0, 100);
$sort = (string)($_GET['sort'] ?? 'joined');
if (!isset($SORTS[$sort])) $sort = 'joined';
$page = max(1, (int)($_GET['page'] ?? 1));

// Search by name or email. % and _ typed by the admin are treated as plain characters.
$where = ''; $args = [];
if ($q !== '') {
    $like  = '%' . addcslashes($q, '\\%_') . '%';
    $where = ' WHERE (u.email LIKE ? OR u.last_name LIKE ? OR u.first_name LIKE ? OR u.middle_name LIKE ?)';
    $args  = [$like, $like, $like, $like];
}

try {
    // Headline numbers (always for everyone, not just the current search)
    $stats = db()->query(
        'SELECT COUNT(*) AS total,
                COALESCE(SUM(created_at >= NOW() - INTERVAL 7 DAY), 0) AS new7,
                COALESCE(SUM(last_login >= NOW() - INTERVAL 7 DAY), 0) AS active7,
                COALESCE(SUM(role = \'admin\'), 0) AS admins
           FROM users'
    )->fetch();

    $st = db()->prepare('SELECT COUNT(*) FROM users u' . $where);
    $st->execute($args);
    $matching = (int)$st->fetchColumn();

    $pages = max(1, (int)ceil($matching / PER_PAGE));
    $page  = min($page, $pages);
    $offset = ($page - 1) * PER_PAGE;

    $st = db()->prepare(
        'SELECT u.id, u.last_name, u.first_name, u.middle_name, u.email, u.role, u.created_at, u.last_login,
                (SELECT COUNT(*) FROM reservations r WHERE r.user_id = u.id) AS reservations
           FROM users u' . $where . '
          ORDER BY ' . $SORTS[$sort][1] . '
          LIMIT ' . PER_PAGE . ' OFFSET ' . $offset
    );
    $st->execute($args);
    $users = $st->fetchAll();
} catch (PDOException $e) {
    if ($e->getCode() === '42S22') {   // last_login column missing
        page_message(500, 'Database needs an update', 'Run <code>roles-migration.sql</code> in phpMyAdmin to add the <code>role</code> and <code>last_login</code> columns.');
    }
    page_message(500, 'Database error', 'Could not read the users. Is MySQL running in XAMPP?');
}

function fmt_dt($s) { return $s ? date('M j, Y, g:i A', strtotime($s)) : null; }
function person_name($u) {
    $given = trim($u['first_name'] . ' ' . (string)$u['middle_name']);
    return $u['last_name'] !== '' ? $u['last_name'] . ', ' . $given : $given;   // "Santos, Maria Cruz"
}
function page_url($page, $q, $sort) {
    $p = array_filter(['q' => $q, 'sort' => $sort === 'joined' ? '' : $sort, 'page' => $page > 1 ? $page : ''], fn($v) => $v !== '');
    return 'users.php' . ($p ? '?' . http_build_query($p) : '');
}

admin_head('Users', 'users');
?>
  <h1>Users</h1>
  <p class="sub">Who is signing up and logging in. Times are Philippine time.</p>

  <div class="stats">
    <div class="stat"><b><?= (int)$stats['total'] ?></b><span>Registered users</span></div>
    <div class="stat"><b><?= (int)$stats['new7'] ?></b><span>New in the last 7 days</span></div>
    <div class="stat"><b><?= (int)$stats['active7'] ?></b><span>Logged in during the last 7 days</span></div>
    <div class="stat"><b><?= (int)$stats['admins'] ?></b><span>Admin<?= (int)$stats['admins'] === 1 ? '' : 's' ?></span></div>
  </div>

  <form class="toolbar" method="get" action="users.php" role="search">
    <div class="grow">
      <label for="u-q">Search name or email</label>
      <input id="u-q" name="q" type="search" maxlength="100" value="<?= h($q) ?>" placeholder="e.g. santos or name@example.com">
    </div>
    <div>
      <label for="u-sort">Sort by</label>
      <select id="u-sort" name="sort" onchange="this.form.submit()">
        <?php foreach ($SORTS as $key => [$label]): ?>
          <option value="<?= h($key) ?>" <?= $key === $sort ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button type="submit" class="btn primary">Search</button>
    <?php if ($q !== ''): ?><a class="btn" href="<?= h(page_url(1, '', $sort)) ?>">Clear</a><?php endif; ?>
  </form>

  <div class="table-wrap">
    <?php if (!$users): ?>
      <div class="empty"><?= $q !== '' ? 'No users match "' . h($q) . '".' : 'No one has signed up yet.' ?></div>
    <?php else: ?>
    <table>
      <thead>
        <tr><th>Name</th><th>Email</th><th>Role</th><th>Signed up</th><th>Last login</th><th>Reservations</th></tr>
      </thead>
      <tbody>
      <?php foreach ($users as $u): ?>
        <tr>
          <td data-label="Name"><span class="title"><?= h(person_name($u)) ?></span></td>
          <td data-label="Email"><?= h($u['email']) ?></td>
          <td data-label="Role">
            <?php if ($u['role'] === 'admin'): ?><span class="pill admin">Admin</span><?php elseif ($u['role'] === 'staff'): ?><span class="pill staff">Staff</span><?php else: ?><span class="pill">Customer</span><?php endif; ?>
          </td>
          <td data-label="Signed up"><?= h(fmt_dt($u['created_at'])) ?></td>
          <td data-label="Last login">
            <?php if ($u['last_login']): ?>
              <?= h(fmt_dt($u['last_login'])) ?>
            <?php else: ?>
              <span class="muted" title="No login recorded yet. Accounts made before login tracking was added show this until they next log in.">None recorded</span>
            <?php endif; ?>
          </td>
          <td data-label="Reservations"><?= (int)$u['reservations'] ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>

  <?php if ($matching > 0): ?>
  <div class="pager">
    <span>
      <?= $offset + 1 ?>&ndash;<?= $offset + count($users) ?> of <?= $matching ?>
      <?= $q !== '' ? 'matching user' . ($matching === 1 ? '' : 's') : 'user' . ($matching === 1 ? '' : 's') ?>
    </span>
    <span>
      <?php if ($page > 1): ?><a class="btn" href="<?= h(page_url($page - 1, $q, $sort)) ?>">Previous</a><?php endif; ?>
      <?php if ($page < $pages): ?><a class="btn" href="<?= h(page_url($page + 1, $q, $sort)) ?>">Next</a><?php endif; ?>
    </span>
  </div>
  <?php endif; ?>
<?php admin_foot(); ?>