<?php
require __DIR__ . '/_bootstrap.php';
require_role();   // only accounts with the admin role get past this line

// Same genres as the site's filter chips. Each has the gradient the movie card shows when it has no poster.
const GENRE_COLORS = [
    'Action'  => ['#4A4A4A', '#1B1B1B'],
    'Anime'   => ['#B8452E', '#4A160C'],
    'Comedy'  => ['#5C7A3A', '#293818'],
    'Drama'   => ['#B8862E', '#5E4213'],
    'Horror'  => ['#8C1F28', '#3A1216'],
    'Romance' => ['#B84A6E', '#4A1A2C'],
    'Sci-Fi'  => ['#2E5C6B', '#12262D'],
];
const RATINGS = ['G', 'PG', 'PG-13', 'R'];
// Same rule the public site uses to decide which showtimes are still upcoming.
const FUTURE_SHOWTIME_SQL = 'TIMESTAMP(show_date, STR_TO_DATE(show_time, "%h:%i %p")) >= NOW()';

function redirect($qs = '') { header('Location: movies.php' . $qs); exit; }

// ---- Helpers for the duration field (stored as text like "1h 34m", entered as minutes) ----
function fmt_runtime($min) {
    $h = intdiv($min, 60); $m = $min % 60;
    return $h > 0 ? sprintf('%dh %02dm', $h, $m) : $m . 'm';
}
function parse_runtime($s) {
    if (preg_match('/^(\d+)h\s*(\d+)m$/i', trim((string)$s), $m)) return (int)$m[1] * 60 + (int)$m[2];
    if (preg_match('/^(\d+)h$/i', trim((string)$s), $m))          return (int)$m[1] * 60;
    if (preg_match('/^(\d+)m$/i', trim((string)$s), $m))          return (int)$m[1];
    return null;
}
function clean_line($s)  { return trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$s)); }
function clean_block($s) { return trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', str_replace("\r\n", "\n", (string)$s))); }

// Validate and sanitize the movie form. Returns [errors[], cleaned values, title-is-a-duplicate?].
function validate_movie($in, $ignoreId) {
    $err = [];
    $dupTitle = false;
    $v = [
        'title'    => preg_replace('/\s+/u', ' ', clean_line($in['title'] ?? '')),
        'genre'    => (string)($in['genre'] ?? ''),
        'rating'   => (string)($in['rating'] ?? ''),
        'duration' => trim((string)($in['duration'] ?? '')),
        'poster'   => clean_line($in['poster'] ?? ''),
        'synopsis' => clean_block($in['synopsis'] ?? ''),
    ];

    $len = mb_strlen($v['title']);
    if ($len < 1 || $len > 150) $err[] = 'Title is required (up to 150 characters).';

    if (!isset(GENRE_COLORS[$v['genre']])) $err[] = 'Pick a genre from the list.';
    if (!in_array($v['rating'], RATINGS, true)) $err[] = 'Pick a rating from the list.';

    if (!ctype_digit($v['duration']) || (int)$v['duration'] < 1 || (int)$v['duration'] > 600) {
        $err[] = 'Duration must be a whole number of minutes between 1 and 600.';
    }

    $len = mb_strlen($v['synopsis']);
    if ($len < 1 || $len > 1000) $err[] = 'Description is required (up to 1000 characters).';

    // Poster is optional: either a file in the site's posters/ folder, or a full http(s) link.
    // Strict on purpose, because the public page puts this value into a CSS url(...).
    if ($v['poster'] !== '') {
        $ok = strlen($v['poster']) <= 255 && (
            preg_match('#^posters/[A-Za-z0-9._-]+$#', $v['poster']) ||
            preg_match('#^https?://[^\s\'"()<>\\\\]+$#i', $v['poster'])
        );
        if (!$ok) $err[] = 'Poster must be a link starting with http:// or https://, or a file path like posters/my-film.jpg.';
    }

    // Duplicate check, ignoring upper/lower case ("dune" = "DUNE"). Runs for new movies and for edits
    // (an edit may keep its own title). LOWER() makes it case-insensitive whatever the column's collation is.
    if (!$err) {
        $st = db()->prepare('SELECT id, title FROM movies WHERE LOWER(TRIM(title)) = LOWER(?) AND id <> ? LIMIT 1');
        $st->execute([$v['title'], (int)$ignoreId]);
        if ($dup = $st->fetch()) {
            $err[] = 'A movie titled "' . $dup['title'] . '" already exists (ID ' . (int)$dup['id'] . '). Titles must be unique, and upper/lower case is ignored.';
            $dupTitle = true;
        }
    }
    return [$err, $v, $dupTitle];
}

//  Actions (POST only, CSRF-checked, then redirect so a refresh never re-submits)
$errors = [];
$dupTitle = false;
$form   = ['title' => '', 'genre' => '', 'rating' => 'PG', 'duration' => '', 'poster' => '', 'synopsis' => ''];
$editId = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        page_message(400, 'Session expired', 'That request could not be verified. Go back, reload the page and try again.');
    }
    $action = (string)($_POST['action'] ?? '');
    $id     = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    try {
        if ($action === 'create') {
            [$errors, $form, $dupTitle] = validate_movie($_POST, 0);
            if (!$errors) {
                [$c1, $c2] = GENRE_COLORS[$form['genre']];
                $pdo = db();
                $pdo->beginTransaction();
                try {
                    // movies.id is not AUTO_INCREMENT in this schema, so take the next free number inside a transaction.
                    $next = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM movies FOR UPDATE')->fetchColumn();
                    $pdo->prepare('INSERT INTO movies (id, title, genre, rating, runtime, color1, color2, poster, synopsis)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                        ->execute([$next, $form['title'], $form['genre'], $form['rating'], fmt_runtime((int)$form['duration']),
                                   $c1, $c2, $form['poster'] === '' ? null : $form['poster'], $form['synopsis']]);
                    $pdo->commit();
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                flash('ok', 'Added "' . $form['title'] . '". Now add at least one showtime so it appears on the site.');
                header('Location: showtimes.php?movie=' . $next);   // straight to this film's showtimes
                exit;
            }

        } elseif ($action === 'update') {
            if (!$id) redirect();
            $editId = $id;
            [$errors, $form, $dupTitle] = validate_movie($_POST, $id);
            if (!$errors) {
                $st = db()->prepare('SELECT genre, color1, color2 FROM movies WHERE id = ?');
                $st->execute([$id]);
                $old = $st->fetch();
                if (!$old) { flash('err', 'That movie no longer exists.'); redirect(); }
                // Colors follow the genre; only change them if the genre changed.
                [$c1, $c2] = $old['genre'] === $form['genre'] ? [$old['color1'], $old['color2']] : GENRE_COLORS[$form['genre']];
                db()->prepare('UPDATE movies SET title = ?, genre = ?, rating = ?, runtime = ?, color1 = ?, color2 = ?, poster = ?, synopsis = ?
                               WHERE id = ?')
                    ->execute([$form['title'], $form['genre'], $form['rating'], fmt_runtime((int)$form['duration']),
                               $c1, $c2, $form['poster'] === '' ? null : $form['poster'], $form['synopsis'], $id]);
                flash('ok', 'Saved changes to "' . $form['title'] . '".');
                redirect();
            }

        } elseif ($action === 'delete') {
            if (!$id) redirect();
            $st = db()->prepare('SELECT title, (SELECT COUNT(*) FROM reservations r WHERE r.movie_id = movies.id) AS res FROM movies WHERE id = ?');
            $st->execute([$id]);
            $row = $st->fetch();
            if (!$row) {
                flash('err', 'That movie no longer exists.');
            } elseif ((int)$row['res'] > 0) {
                // Reservations are customer records; never wipe them by deleting a film.
                flash('err', '"' . $row['title'] . '" has ' . (int)$row['res'] . ' reservation(s) on record, so it can\'t be deleted.');
            } else {
                db()->prepare('DELETE FROM movies WHERE id = ?')->execute([$id]);   // its showtimes are removed by ON DELETE CASCADE
                flash('ok', 'Deleted "' . $row['title'] . '".');
            }
            redirect();
        } else {
            redirect();
        }
    } catch (PDOException $e) {
        if ($action === 'delete') {
            flash('err', 'This movie can\'t be deleted because other records still depend on it.');
            redirect();
        }
        if ($e->getCode() === '23000' && strpos($e->getMessage(), 'uq_movie_title') !== false) {
            $errors[] = 'A movie with that title already exists. Titles must be unique, and upper/lower case is ignored.';
            $dupTitle = true;
        } else {
            $errors[] = 'Could not save. Please try again.';
        }
    }
} elseif (isset($_GET['edit'])) {
    $id = filter_var($_GET['edit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $st = $id ? db()->prepare('SELECT * FROM movies WHERE id = ?') : null;
    if ($st) { $st->execute([$id]); $m = $st->fetch(); }
    if (!empty($m)) {
        $editId = (int)$m['id'];
        $mins   = parse_runtime($m['runtime']);
        $form   = ['title' => $m['title'], 'genre' => $m['genre'], 'rating' => $m['rating'],
                   'duration' => $mins === null ? '' : (string)$mins, 'poster' => (string)$m['poster'], 'synopsis' => $m['synopsis']];
    } else {
        flash('err', 'That movie was not found.');
        redirect();
    }
}

//  Read: all movies, with how many upcoming showtimes and reservations each has
$movies = db()->query(
    'SELECT m.id, m.title, m.genre, m.rating, m.runtime, m.color1, m.color2, m.poster, m.synopsis,
            (SELECT COUNT(*) FROM showtimes WHERE movie_id = m.id AND ' . FUTURE_SHOWTIME_SQL . ') AS upcoming,
            (SELECT COUNT(*) FROM reservations r WHERE r.movie_id = m.id) AS reservations
       FROM movies m ORDER BY m.id'
)->fetchAll();

$flash = $_SESSION['admin_flash'] ?? null;
unset($_SESSION['admin_flash']);

function poster_src($p) { return preg_match('#^https?://#i', $p) ? $p : '../customer/' . $p; }   // posters live in customer/posters/
$editing = $editId !== null;
?>
<?php admin_head('Movies', 'movies'); ?>
  <h1>Movies</h1>
  <p class="sub"><?= count($movies) ?> film<?= count($movies) === 1 ? '' : 's' ?> in the catalog.</p>

  <?php if ($flash): ?>
    <div class="notice <?= $flash[0] === 'ok' ? 'ok' : 'err' ?>" role="status"><?= h($flash[1]) ?></div>
  <?php endif; ?>

  <!-- Create / Update form -->
  <section class="card" id="movieForm">
    <h2><?= $editing ? 'Edit movie' : 'Add a movie' ?></h2>

    <?php if ($errors): ?>
      <div class="notice err" role="alert">Please fix the following:
        <ul><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul>
      </div>
    <?php endif; ?>

    <form method="post" action="movies.php" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="<?= $editing ? 'update' : 'create' ?>">
      <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int)$editId ?>"><?php endif; ?>

      <div class="grid">
        <div class="span-2">
          <label for="f-title">Title</label>
          <input id="f-title" name="title" type="text" maxlength="150" required value="<?= h($form['title']) ?>"<?= $dupTitle ? ' class="invalid" aria-invalid="true" autofocus' : '' ?>>
        </div>
        <div>
          <label for="f-genre">Genre</label>
          <select id="f-genre" name="genre" required>
            <option value="" disabled <?= $form['genre'] === '' ? 'selected' : '' ?>>Choose…</option>
            <?php foreach (array_keys(GENRE_COLORS) as $g): ?>
              <option <?= $form['genre'] === $g ? 'selected' : '' ?>><?= h($g) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label for="f-rating">Rating</label>
          <select id="f-rating" name="rating" required>
            <?php foreach (RATINGS as $r): ?>
              <option <?= $form['rating'] === $r ? 'selected' : '' ?>><?= h($r) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label for="f-duration">Duration (minutes)</label>
          <input id="f-duration" name="duration" type="number" inputmode="numeric" min="1" max="600" step="1" required value="<?= h($form['duration']) ?>">
          <p class="hint">e.g. 94 shows as 1h 34m.</p>
        </div>
        <div class="span-3">
          <label for="f-poster">Poster URL <span style="font-weight:400;">(optional)</span></label>
          <input id="f-poster" name="poster" type="text" maxlength="255" placeholder="https://… or posters/my-film.jpg" value="<?= h($form['poster']) ?>">
          <p class="hint">Use a full link, or put the image in the customer/posters folder and enter posters/filename.jpg. Without one, the card shows a colored placeholder.</p>
        </div>

        <div class="span-all">
          <label for="f-synopsis">Description</label>
          <textarea id="f-synopsis" name="synopsis" maxlength="1000" required><?= h($form['synopsis']) ?></textarea>
        </div>
      </div>

      <div class="actions">
        <button type="submit" class="btn primary"><?= $editing ? 'Save changes' : 'Add movie' ?></button>
        <?php if ($editing): ?><a class="btn" href="movies.php">Cancel</a><?php endif; ?>
      </div>
    </form>
  </section>

  <!-- Read: list of movies -->
  <div class="table-wrap">
    <?php if (!$movies): ?>
      <div class="empty">No movies yet. Add the first one above.</div>
    <?php else: ?>
    <table>
      <thead>
        <tr><th></th><th>Movie</th><th>Genre</th><th>Rating</th><th>Duration</th><th>Showtimes</th><th>Reservations</th><th>Actions</th></tr>
      </thead>
      <tbody>
      <?php foreach ($movies as $m): ?>
        <tr>
          <td class="no-label">
            <div class="thumb" style="background:linear-gradient(160deg, <?= h($m['color1']) ?>, <?= h($m['color2']) ?>);">
              <?php if ($m['poster']): ?>
                <img src="<?= h(poster_src($m['poster'])) ?>" alt="" loading="lazy" onerror="this.remove()">
              <?php endif; ?>
            </div>
          </td>
          <td data-label="Movie">
            <div>
              <div class="title"><?= h($m['title']) ?></div>
              <div class="excerpt"><?= h($m['synopsis']) ?></div>
            </div>
          </td>
          <td data-label="Genre"><?= h($m['genre']) ?></td>
          <td data-label="Rating"><?= h($m['rating']) ?></td>
          <td data-label="Duration"><?= h($m['runtime']) ?></td>
          <td data-label="Showtimes">
            <?php if ((int)$m['upcoming'] > 0): ?>
              <?= (int)$m['upcoming'] ?> upcoming
            <?php else: ?>
              <span class="pill warn" title="Films with no upcoming showtime aren't listed on the site">Hidden from site</span>
            <?php endif; ?>
          </td>
          <td data-label="Reservations"><?= (int)$m['reservations'] ?></td>
          <td data-label="Actions">
            <div class="row-actions">
              <a class="btn" href="showtimes.php?movie=<?= (int)$m['id'] ?>">Showtimes</a>
              <a class="btn" href="movies.php?edit=<?= (int)$m['id'] ?>#movieForm">Edit</a>
              <form method="post" action="movies.php" class="inline">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                <button type="submit" class="btn danger"
                        <?= (int)$m['reservations'] > 0 ? 'disabled title="Has reservations on record, so it can\'t be deleted"' : '' ?>
                        onclick="return confirm('Are you sure? This permanently deletes the movie and its showtimes.');">Delete</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
<?php admin_foot(); ?>