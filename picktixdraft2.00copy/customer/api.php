<?php

date_default_timezone_set('Asia/Manila');
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const DB_HOST      = '127.0.0.1';
const DB_NAME      = 'picktix';
const DB_USER      = 'root';
const DB_PASS      = '';
const TICKET_PRICE = 300;   // pesos per ticket (the server decides the price)
const MAX_SEATS    = 8;     // per single reservation, regardless of hall size
const DB_TZ_OFFSET = '+08:00'; 

// Each hall has its own real seating layout (rows x seats-per-row).
const HALLS = [
    'Hall 1' => ['rows' => 6, 'cols' => 8],    // 48 seats — standard hall
    'Hall 2' => ['rows' => 8, 'cols' => 10],   // 80 seats — the big hall
    'Hall 3' => ['rows' => 5, 'cols' => 6],    // 30 seats — boutique hall
    'Hall 4' => ['rows' => 7, 'cols' => 8],    // 56 seats
];

function db() {
    static $pdo = null;
    if (!$pdo) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER, DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '" . DB_TZ_OFFSET . "'",
            ]
        );
    }
    return $pdo;
}
function out($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function fail($msg, $code = 400) { out(['error' => $msg], $code); }
function input() {
    $d = json_decode(file_get_contents('php://input'), true);
    return is_array($d) ? $d : [];
}
function need_post() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method not allowed.', 405);
}
// "First Middle Last" — what we show in the UI (greeting, avatar initial, default reservation name).
function display_name($first, $middle, $last) {
    return trim(implode(' ', array_filter([$first, $middle, $last], fn($p) => $p !== null && $p !== '')));
}
// Record when someone last logged in (shown on admin/users.php). Never blocks a login if it fails,
// e.g. on a database that hasn't been upgraded with the last_login column yet.
function touch_last_login($userId) {
    try {
        db()->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')->execute([(int)$userId]);
    } catch (PDOException $e) { /* ignore */ }
}
function current_user() {
    if (!isset($_SESSION['uid'])) return null;
    if (!isset($_SESSION['uemail'])) {   // sessions started before this field existed: look it up once
        $st = db()->prepare('SELECT email FROM users WHERE id = ?');
        $st->execute([(int)$_SESSION['uid']]);
        $_SESSION['uemail'] = (string)($st->fetchColumn() ?: '');
    }
    return ['id' => (int)$_SESSION['uid'], 'name' => $_SESSION['uname'], 'email' => $_SESSION['uemail']];
}

// Does this browser session own the reservation? (logged-in owner, or the session that created it)
function owns($b) {
    $u = current_user();
    if ($u && $b['user_id'] !== null && (int)$b['user_id'] === $u['id']) return true;
    return in_array($b['code'], $_SESSION['codes'] ?? [], true);
}

// Is this seat id ("A1", "H10", ...) inside this hall's real rows/columns?
function seat_in_hall($seat, $hall) {
    if (!preg_match('/^([A-Z])(\d{1,2})$/', $seat, $m)) return false;
    $spec = HALLS[$hall] ?? null;
    if (!$spec) return false;
    $row = ord($m[1]) - ord('A');
    $col = (int)$m[2];
    return $row >= 0 && $row < $spec['rows'] && $col >= 1 && $col <= $spec['cols'];
}

// SQL fragment: true only for showtimes that haven't started yet.
const FUTURE_SHOWTIME_SQL = 'TIMESTAMP(show_date, STR_TO_DATE(show_time, "%h:%i %p")) >= NOW()';

// Cancel a reservation and free its seats. Returns true if something was cancelled.
function cancel_reservation($code) {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT id FROM reservations WHERE code = ? AND status IN ('reserved', 'confirmed') FOR UPDATE");
        $st->execute([$code]);
        $row = $st->fetch();
        if ($row) {
            $pdo->prepare('DELETE FROM reservation_seats WHERE reservation_id = ?')->execute([$row['id']]);
            $pdo->prepare("UPDATE reservations SET status = 'cancelled' WHERE id = ?")->execute([$row['id']]);
        }
        $pdo->commit();        // seats freed and status changed together
        return (bool)$row;
    } catch (PDOException $e) {
        $pdo->rollBack();
        throw $e;
    }
}

$action = $_GET['action'] ?? '';

try {
    switch ($action) {

        // ---------- Movies + showtimes ----------
        case 'movies':
            // Optional server-side filters: ?action=movies&q=suz&genre=Anime. The page loads the full list and filters
            // in the browser, so it sends neither; they're here for deep links or a future paged API.
            // No match is not an error: you get 200 with an empty "movies" list.
            $where = []; $args = [];
            $q = trim((string)($_GET['q'] ?? ''));
            if ($q !== '') {
                $where[] = 'title LIKE ?';
                $args[]  = '%' . addcslashes(mb_substr($q, 0, 100), '\\%_') . '%';   // escape LIKE wildcards in user input
            }
            $genre = trim((string)($_GET['genre'] ?? ''));
            if ($genre !== '' && strcasecmp($genre, 'All') !== 0) {
                $where[] = 'genre = ?';
                $args[]  = $genre;
            }
            $st = db()->prepare(
                'SELECT id, title, genre, rating, runtime, color1, color2, poster, synopsis FROM movies' .
                ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id'
            );
            $st->execute($args);
            $movies = $st->fetchAll();
            // group each movie's still-upcoming showtimes by date: schedule[movie_id][date] = [{time, hall}, ...]
            $schedule = [];
            $st = db()->query(
                "SELECT movie_id, DATE_FORMAT(show_date, '%Y-%m-%d') AS d, show_time, hall
                 FROM showtimes WHERE " . FUTURE_SHOWTIME_SQL . "
                 ORDER BY movie_id, show_date, STR_TO_DATE(show_time, '%h:%i %p')"
            );
            foreach ($st as $r) {
                $schedule[(int)$r['movie_id']][$r['d']][] = ['time' => $r['show_time'], 'hall' => $r['hall']];
            }
            $movies = array_values(array_filter(array_map(function ($m) use ($schedule) {
                $id = (int)$m['id'];
                if (empty($schedule[$id])) return null;   // nothing upcoming — don't list it
                $m['id']    = $id;
                $dates      = $schedule[$id];
                $m['dates'] = array_map(
                    fn($d, $times) => ['date' => $d, 'times' => $times],
                    array_keys($dates), array_values($dates)
                );
                return $m;
            }, $movies)));
            out(['movies' => $movies, 'halls' => HALLS, 'max_seats' => MAX_SEATS]);

        // ---------- Auth ----------
        case 'me':
            out(['user' => current_user()]);

        case 'register':
            need_post();
            $in     = input();
            $last   = mb_substr(trim($in['last_name'] ?? ''), 0, 100);
            $first  = mb_substr(trim($in['first_name'] ?? ''), 0, 100);
            $middle = mb_substr(trim($in['middle_name'] ?? ''), 0, 100);   // optional
            $email  = strtolower(trim($in['email'] ?? ''));
            $pass   = (string)($in['password'] ?? '');
            if ($last === '' || $first === '')              fail('Please enter your last name and first name.');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Please enter a valid email address.');
            if (strlen($pass) < 6)                          fail('Password must be at least 6 characters.');

            $st = db()->prepare('SELECT id FROM users WHERE email = ?');
            $st->execute([$email]);
            if ($st->fetch()) fail('An account with that email already exists. Try logging in.', 409);

            $name = display_name($first, $middle, $last);
            try {
                $st = db()->prepare('INSERT INTO users (last_name, first_name, middle_name, email, password_hash) VALUES (?, ?, ?, ?, ?)');
                $st->execute([$last, $first, $middle === '' ? null : $middle, $email, password_hash($pass, PASSWORD_DEFAULT)]);
            } catch (PDOException $e) {
                // The check above can pass for two simultaneous requests; the UNIQUE index on users.email
                // is what actually stops the second one. Treat that as "already exists", not a crash.
                if ($e->getCode() === '23000') fail('An account with that email already exists. Try logging in.', 409);
                throw $e;
            }

            session_regenerate_id(true);
            $_SESSION['uid']   = (int)db()->lastInsertId();
            touch_last_login($_SESSION['uid']);          // signing up logs you in
            $_SESSION['uname']  = $name;
            $_SESSION['uemail'] = $email;
            out(['user' => current_user()]);

        case 'login':
            need_post();
            $in    = input();
            $email = strtolower(trim($in['email'] ?? ''));
            $pass  = (string)($in['password'] ?? '');
            if ($email === '' || $pass === '') fail('Please enter your email and password.');

            $st = db()->prepare('SELECT id, last_name, first_name, middle_name, password_hash FROM users WHERE email = ?');
            $st->execute([$email]);
            $u = $st->fetch();
            if (!$u || !password_verify($pass, $u['password_hash'])) fail('Incorrect email or password.', 401);

            session_regenerate_id(true);
            $_SESSION['uid']   = (int)$u['id'];
            touch_last_login($u['id']);
            $_SESSION['uname']  = display_name($u['first_name'], $u['middle_name'], $u['last_name']);
            $_SESSION['uemail'] = $email;
            out(['user' => current_user()]);

        case 'logout':
            need_post();
            $_SESSION = [];
            session_destroy();
            out(['ok' => true]);

        // ---------- Seats ----------
        case 'taken':
            $mid  = (int)($_GET['movie_id'] ?? 0);
            $date = (string)($_GET['date'] ?? '');
            $time = (string)($_GET['time'] ?? '');
            $st = db()->prepare('SELECT seat_id FROM reservation_seats WHERE movie_id = ? AND show_date = ? AND show_time = ?');
            $st->execute([$mid, $date, $time]);
            out(['seats' => $st->fetchAll(PDO::FETCH_COLUMN)]);

        // ---------- RESERVE the seats ----------
        case 'reserve':
            need_post();
            $in    = input();
            $mid   = (int)($in['movie_id'] ?? 0);
            $date  = (string)($in['date'] ?? '');
            $time  = (string)($in['time'] ?? '');
            $seats = $in['seats'] ?? [];
            $name  = trim($in['name'] ?? '');
            $email = strtolower(trim($in['email'] ?? ''));

            if (!is_array($seats)) fail('Invalid seats.');
            $seats = array_values(array_unique(array_map('strval', $seats)));
            if (count($seats) < 1 || count($seats) > MAX_SEATS) fail('Please choose between 1 and ' . MAX_SEATS . ' seats.');
            foreach ($seats as $s) {
                if (!preg_match('/^[A-Z]\d{1,2}$/', $s)) fail('Invalid seat selected.');
            }
            sort($seats);
            if ($name === '') fail('Please enter the name for the reservation.');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Please enter a valid email address.');
            $name = mb_substr($name, 0, 100);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('Invalid date.');

            $st = db()->prepare(
                'SELECT m.title, s.hall, s.id AS showtime_id FROM showtimes s JOIN movies m ON m.id = s.movie_id
                 WHERE s.movie_id = ? AND s.show_date = ? AND s.show_time = ? AND ' . FUTURE_SHOWTIME_SQL
            );
            $st->execute([$mid, $date, $time]);
            $movie = $st->fetch();
            if (!$movie) fail('That showtime has already passed or does not exist.', 404);
            $hall = $movie['hall'];

            foreach ($seats as $s) {
                if (!seat_in_hall($s, $hall)) fail("Seat $s does not exist in $hall.");
            }

            $count = count($seats);
            $total = $count * TICKET_PRICE;
            $user  = current_user();

            $pdo = db();
            // The ticket code must be unique (the database enforces it). If a random code ever collides with an
            // existing one, quietly make a new code and try again instead of showing the customer an error.
            for ($attempt = 1; ; $attempt++) {
                $code = 'PT-' . strtoupper(bin2hex(random_bytes(3)));
                $pdo->beginTransaction();
                try {
                    $ins = $pdo->prepare(
                        'INSERT INTO reservations (code, user_id, movie_id, showtime_id, show_date, show_time, hall, customer_name,
                                               customer_email, seat_count, price_each, total, status)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'reserved\')'
                    );
                    $ins->execute([$code, $user ? $user['id'] : null, $mid, (int)$movie['showtime_id'], $date, $time, $hall, $name, $email,
                                   $count, TICKET_PRICE, $total]);
                    $bid = (int)$pdo->lastInsertId();

                    $seatIns = $pdo->prepare(
                        'INSERT INTO reservation_seats (reservation_id, movie_id, show_date, show_time, seat_id) VALUES (?, ?, ?, ?, ?)'
                    );
                    foreach ($seats as $seat) $seatIns->execute([$bid, $mid, $date, $time, $seat]);
                    $pdo->commit();                   // all seats reserved together...
                    break;
                } catch (PDOException $e) {
                    $pdo->rollBack();                 // ...or none of them
                    if ($e->getCode() === '23000') {
                        if (strpos($e->getMessage(), 'uq_seat') !== false) {   // someone else has one of these seats
                            fail('Some of those seats were just taken by someone else. Please pick different seats.', 409);
                        }
                        if ($attempt < 5 && strpos($e->getMessage(), 'code') !== false) continue;   // code collision: new code
                    }
                    throw $e;
                }
            }
            $_SESSION['codes'][] = $code;      // lets guests cancel their own reservations later
            out(['code' => $code, 'title' => $movie['title'], 'date' => $date, 'time' => $time, 'hall' => $hall, 'seats' => $seats, 'total' => $total]);

        // ---------- Cancel a reservation ----------
        case 'cancel':
            need_post();
            $in   = input();
            $code = (string)($in['code'] ?? '');
            $st = db()->prepare('SELECT code, user_id FROM reservations WHERE code = ?');
            $st->execute([$code]);
            $b = $st->fetch();
            if (!$b)       fail('Reservation not found.', 404);
            if (!owns($b)) fail('This reservation belongs to someone else.', 403);
            cancel_reservation($code);
            $_SESSION['codes'] = array_values(array_diff($_SESSION['codes'] ?? [], [$code]));
            out(['ok' => true]);

        // ---------- My reservations ----------
        case 'reservations':
            $user = current_user();
            if (!$user) out([]);
            $st = db()->prepare(
                'SELECT b.code, m.title, DATE_FORMAT(b.show_date, "%Y-%m-%d") AS date, b.show_time AS `time`,
                        b.hall, b.status, b.total,
                        GROUP_CONCAT(bs.seat_id ORDER BY bs.seat_id SEPARATOR ", ") AS seats
                 FROM reservations b
                 JOIN movies m ON m.id = b.movie_id
                 JOIN reservation_seats bs ON bs.reservation_id = b.id
                 WHERE b.user_id = ? AND b.status IN (\'reserved\', \'confirmed\')
                 GROUP BY b.id, b.code, m.title, b.show_date, b.show_time, b.hall, b.status, b.total, b.created_at
                 ORDER BY b.created_at DESC, b.id DESC'
            );
            $st->execute([$user['id']]);
            $rows = $st->fetchAll();
            foreach ($rows as &$r) {
                $r['total'] = (float)$r['total'];
            }
            unset($r);
            out($rows);

        default:
            fail('Unknown action.', 404);
    }
} catch (PDOException $e) {
    error_log('PickTix DB error: ' . $e->getMessage());
    fail('Database error. Make sure MySQL is running in XAMPP and that database.sql has been imported.', 500);
}