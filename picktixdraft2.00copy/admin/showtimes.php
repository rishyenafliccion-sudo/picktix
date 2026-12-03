<?php
// Showtimes for ONE movie: add, list and delete. Open it from the "Showtimes" button on the Movies page.
// A film appears on the customer site only while it has at least one upcoming showtime.
require __DIR__ . '/_bootstrap.php';
require_role();   // only accounts with the admin role get past this line

// Halls that exist on the customer site (keep in sync with HALLS in customer/api.php).
const HALL_NAMES = ['Hall 1', 'Hall 2', 'Hall 3', 'Hall 4'];

$movieId = (int)($_GET['movie'] ?? $_POST['movie'] ?? 0);
function back_to_movie($movieId) { header('Location: showtimes.php?movie=' . (int)$movieId); exit; }

// ---- The movie these showtimes belong to ----
try {
    $st = db()->prepare('SELECT id, title, runtime FROM movies WHERE id = ?');
    $st->execute([$movieId]);
    $movie = $st->fetch();
} catch (PDOException $e) {
    page_message(500, 'Database error', 'Could not read the movie. Is MySQL running in XAMPP?', 'movies.php', 'Back to movies');
}
if (!$movie) {
    page_message(404, 'Movie not found', 'That film does not exist. It may have been deleted.', 'movies.php', 'Back to movies');
}

$errors = [];
$form   = ['date' => '', 'time' => '', 'hall' => 'Hall 1'];

// =====================================================================
//  Add / delete a showtime (POST only, CSRF-checked)
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        page_message(400, 'Session expired', 'That request could not be verified. Go back, reload the page and try again.', 'showtimes.php?movie=' . $movieId, 'Back');
    }
    $action = (string)($_POST['action'] ?? '');

    try {
        if ($action === 'add') {
            $form = [
                'date' => trim((string)($_POST['date'] ?? '')),
                'time' => trim((string)($_POST['time'] ?? '')),
                'hall' => (string)($_POST['hall'] ?? ''),
            ];
            $d = DateTime::createFromFormat('Y-m-d', $form['date']);
            $t = DateTime::createFromFormat('H:i', $form['time']);
            if (!$d || $d->format('Y-m-d') !== $form['date']) $errors[] = 'Choose a valid date.';
            if (!$t || $t->format('H:i') !== $form['time'])   $errors[] = 'Choose a valid time.';
            if (!in_array($form['hall'], HALL_NAMES, true))   $errors[] = 'Choose a hall.';

            if (!$errors) {
                $timeLabel = $t->format('g:i A');   // same style as the rest of the site, e.g. "2:00 PM"
                $when = DateTime::createFromFormat('Y-m-d H:i', $form['date'] . ' ' . $form['time']);
                if ($when <= new DateTime()) {
                    $errors[] = 'That showing has already started or passed. Pick a later date or time.';
                } else {
                    // The same film can't have two showings at the same date and time...
                    $st = db()->prepare('SELECT COUNT(*) FROM showtimes WHERE movie_id = ? AND show_date = ? AND show_time = ?');
                    $st->execute([$movieId, $form['date'], $timeLabel]);
                    if ((int)$st->fetchColumn() > 0) $errors[] = 'This film already has a showing at that date and time.';

                    // ...and one hall can't show two films at the same date and time.
                    $st = db()->prepare('SELECT COUNT(*) FROM showtimes WHERE hall = ? AND show_date = ? AND show_time = ?');
                    $st->execute([$form['hall'], $form['date'], $timeLabel]);
                    if ((int)$st->fetchColumn() > 0) $errors[] = $form['hall'] . ' is already used by a film at that date and time.';
                }
            }

            if (!$errors) {
                try {
                    db()->prepare('INSERT INTO showtimes (movie_id, show_date, show_time, hall) VALUES (?, ?, ?, ?)')
                        ->execute([$movieId, $form['date'], $timeLabel, $form['hall']]);
                } catch (PDOException $e) {
                    if ($e->getCode() === '23000') {   // the UNIQUE key caught a duplicate that slipped past the checks above
                        $errors[] = 'This film already has a showing at that date and time.';
                    } else {
                        throw $e;
                    }
                }
            }
            if (!$errors) {
                flash('ok', 'Added: ' . date('D, M j, Y', strtotime($form['date'])) . ' at ' . $timeLabel . ' in ' . $form['hall'] . '. The film is now visible on the site.');
                back_to_movie($movieId);
            }

        } elseif ($action === 'delete') {
            $sid = (int)($_POST['sid'] ?? 0);
            $st = db()->prepare('SELECT show_date, show_time FROM showtimes WHERE id = ? AND movie_id = ?');
            $st->execute([$sid, $movieId]);
            $row = $st->fetch();
            if (!$row) {
                flash('err', 'That showtime no longer exists.');
            } else {
                // Never remove a showing that still has live reservations on it.
                $st = db()->prepare("SELECT COUNT(*) FROM reservations WHERE movie_id = ? AND show_date = ? AND show_time = ? AND status IN ('reserved', 'confirmed')");
                $st->execute([$movieId, $row['show_date'], $row['show_time']]);
                $active = (int)$st->fetchColumn();
                if ($active > 0) {
                    flash('err', 'That showing has ' . $active . ' active reservation(s), so it can\'t be deleted.');
                } else {
                    db()->prepare('DELETE FROM showtimes WHERE id = ? AND movie_id = ?')->execute([$sid, $movieId]);
                    flash('ok', 'Showtime deleted.');
                }
            }
            back_to_movie($movieId);
        }
    } catch (PDOException $e) {
        $errors[] = 'Could not save. Please try again.';
    }
}

// =====================================================================
//  Read: every showtime of this movie
// =====================================================================
try {
    $st = db()->prepare(
        "SELECT s.id, s.show_date, s.show_time, s.hall,
                (TIMESTAMP(s.show_date, STR_TO_DATE(s.show_time, '%h:%i %p')) >= NOW()) AS upcoming,
                (SELECT COUNT(*) FROM reservations r
                  WHERE r.movie_id = s.movie_id AND r.show_date = s.show_date AND r.show_time = s.show_time
                    AND r.status IN ('reserved', 'confirmed')) AS active
           FROM showtimes s
          WHERE s.movie_id = ?
          ORDER BY s.show_date, STR_TO_DATE(s.show_time, '%h:%i %p')"
    );
    $st->execute([$movieId]);
    $rows = $st->fetchAll();
} catch (PDOException $e) {
    page_message(500, 'Database error', 'Could not read the showtimes. Is MySQL running in XAMPP?', 'movies.php', 'Back to movies');
}
$upcomingCount = count(array_filter($rows, fn($r) => (int)$r['upcoming'] === 1));

$flash = $_SESSION['admin_flash'] ?? null;
unset($_SESSION['admin_flash']);

admin_head('Showtimes', 'movies');
?>
  <p><a href="movies.php">&larr; Back to movies</a></p>
  <h1>Showtimes</h1>
  <p class="sub">
    <b><?= h($movie['title']) ?></b> &middot; <?= h($movie['runtime']) ?>.
    <?php if ($upcomingCount > 0): ?>
      <?= $upcomingCount ?> upcoming showtime<?= $upcomingCount === 1 ? '' : 's' ?>, so this film is visible on the site.
    <?php else: ?>
      <span class="pill warn">Hidden from site</span> Add a showtime below to make it appear.
    <?php endif; ?>
  </p>

  <?php if ($flash): ?><div class="notice <?= $flash[0] === 'ok' ? 'ok' : 'err' ?>" role="status"><?= h($flash[1]) ?></div><?php endif; ?>
  <?php if ($errors): ?>
    <div class="notice err" role="alert">Please fix the following:
      <ul><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul>
    </div>
  <?php endif; ?>

  <section class="card">
    <h2>Add a showtime</h2>
    <form method="post" action="showtimes.php?movie=<?= (int)$movieId ?>">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="add">
      <input type="hidden" name="movie" value="<?= (int)$movieId ?>">
      <div class="grid">
        <div>
          <label for="s-date">Date</label>
          <input id="s-date" name="date" type="date" required min="<?= h(date('Y-m-d')) ?>" value="<?= h($form['date']) ?>">
        </div>
        <div>
          <label for="s-time">Time</label>
          <input id="s-time" name="time" type="time" required value="<?= h($form['time']) ?>">
        </div>
        <div>
          <label for="s-hall">Hall</label>
          <select id="s-hall" name="hall">
            <?php foreach (HALL_NAMES as $hall): ?>
              <option value="<?= h($hall) ?>"<?= $form['hall'] === $hall ? ' selected' : '' ?>><?= h($hall) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <p class="hint">A hall can't show two films at the same date and time. Leave enough time between showings for the film to finish.</p>
      <div class="actions"><button type="submit" class="btn primary">Add showtime</button></div>
    </form>
  </section>

  <div class="table-wrap">
    <?php if (!$rows): ?>
      <div class="empty">No showtimes yet for this film.</div>
    <?php else: ?>
    <table>
      <thead><tr><th>Date</th><th>Time</th><th>Hall</th><th>Status</th><th>Active reservations</th><th>Actions</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td data-label="Date"><?= h(date('D, M j, Y', strtotime($r['show_date']))) ?></td>
          <td data-label="Time"><?= h($r['show_time']) ?></td>
          <td data-label="Hall"><?= h($r['hall']) ?></td>
          <td data-label="Status">
            <?php if ((int)$r['upcoming'] === 1): ?><span class="pill ok">Upcoming</span><?php else: ?><span class="pill">Past</span><?php endif; ?>
          </td>
          <td data-label="Active reservations"><?= (int)$r['active'] ?></td>
          <td data-label="Actions">
            <form method="post" action="showtimes.php?movie=<?= (int)$movieId ?>" class="inline">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="movie" value="<?= (int)$movieId ?>">
              <input type="hidden" name="sid" value="<?= (int)$r['id'] ?>">
              <button type="submit" class="btn danger"
                      <?= (int)$r['active'] > 0 ? 'disabled title="Has active reservations, so it can\'t be deleted"' : '' ?>
                      onclick="return confirm('Delete this showtime?');">Delete</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
<?php admin_foot(); ?>