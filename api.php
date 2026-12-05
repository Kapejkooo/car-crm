<?php
/**
 * Car CRM – JSON API
 * ------------------
 * A small CRM for used-car leads: cars (leads), dealers (contacts) and
 * activities (calls, e-mails, visits). Data is stored in SQLite.
 *
 * Runs on any PHP 7.4+ webspace with PDO SQLite. No configuration needed:
 * the database file is created in data/ on the first request and filled
 * with 10 demo cars.
 *
 * Endpoints (all JSON):
 *   GET  api.php?a=all                 -> { cars, dealers, activities, stats }
 *   POST api.php?a=save_car            body: car fields (id = update, no id = create)
 *   POST api.php?a=delete_car          body: { id }
 *   POST api.php?a=add_activity        body: { car_id, type, note }
 *   POST api.php?a=save_dealer         body: dealer fields
 *   POST api.php?a=reset               restores the 10 demo cars
 *   GET  api.php?a=export              CSV download of all cars
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const STATUSES  = ['neu', 'angefragt', 'besichtigt', 'verhandelt', 'gekauft', 'abgelehnt'];
const ACT_TYPES = ['anruf', 'email', 'besichtigung', 'notiz'];
const MAX_CARS  = 200;   // keeps the public demo small
const MAX_ACTS  = 2000;

$dataDir = __DIR__ . '/data';
if (!is_dir($dataDir)) {
    @mkdir($dataDir, 0755, true);
}
// Block direct web access to the database folder (Apache).
if (!file_exists($dataDir . '/.htaccess')) {
    @file_put_contents($dataDir . '/.htaccess', "Require all denied\nDeny from all\n");
}

try {
    $db = new PDO('sqlite:' . $dataDir . '/crm.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA foreign_keys = ON');
    createSchema($db);
    if ((int)$db->query('SELECT COUNT(*) FROM cars')->fetchColumn() === 0
        && (int)$db->query('SELECT COUNT(*) FROM meta WHERE k = "seeded"')->fetchColumn() === 0) {
        seed($db);
    }
} catch (Exception $e) {
    fail('Datenbank nicht verfügbar', 500);
}

$action = isset($_GET['a']) ? (string)$_GET['a'] : 'all';
$input  = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = [];
}

try {
    switch ($action) {
        case 'all':
            ok(loadAll($db));
            break;
        case 'save_car':
            requirePost();
            $id = saveCar($db, $input);
            ok(['id' => $id] + loadAll($db));
            break;
        case 'delete_car':
            requirePost();
            $stmt = $db->prepare('DELETE FROM cars WHERE id = ?');
            $stmt->execute([(int)($input['id'] ?? 0)]);
            ok(loadAll($db));
            break;
        case 'add_activity':
            requirePost();
            addActivity($db, $input);
            ok(loadAll($db));
            break;
        case 'save_dealer':
            requirePost();
            saveDealer($db, $input);
            ok(loadAll($db));
            break;
        case 'reset':
            requirePost();
            $db->exec('DELETE FROM activities; DELETE FROM cars; DELETE FROM dealers; DELETE FROM meta;');
            $db->exec("DELETE FROM sqlite_sequence WHERE name IN ('activities','cars','dealers')");
            seed($db);
            ok(loadAll($db));
            break;
        case 'export':
            exportCsv($db);
            break;
        default:
            fail('Unbekannte Aktion', 404);
    }
} catch (InvalidArgumentException $e) {
    fail($e->getMessage(), 400);
} catch (Exception $e) {
    fail('Serverfehler', 500);
}

/* ------------------------------------------------------------------ */
/* Schema and demo data                                                */
/* ------------------------------------------------------------------ */

function createSchema(PDO $db)
{
    $db->exec('
        CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT);
        CREATE TABLE IF NOT EXISTS dealers (
            id      INTEGER PRIMARY KEY AUTOINCREMENT,
            name    TEXT NOT NULL,
            city    TEXT NOT NULL DEFAULT "",
            type    TEXT NOT NULL DEFAULT "Händler",
            rating  INTEGER NOT NULL DEFAULT 0,
            notes   TEXT NOT NULL DEFAULT ""
        );
        CREATE TABLE IF NOT EXISTS cars (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            make       TEXT NOT NULL,
            model      TEXT NOT NULL,
            body       TEXT NOT NULL DEFAULT "",
            year       INTEGER NOT NULL,
            km         INTEGER NOT NULL,
            price      INTEGER NOT NULL,
            fuel       TEXT NOT NULL DEFAULT "Benzin",
            tuv_until  TEXT NOT NULL DEFAULT "",
            status     TEXT NOT NULL DEFAULT "neu",
            score      INTEGER NOT NULL DEFAULT 0,
            dealer_id  INTEGER REFERENCES dealers(id) ON DELETE SET NULL,
            source_url TEXT NOT NULL DEFAULT "",
            notes      TEXT NOT NULL DEFAULT "",
            created    TEXT NOT NULL,
            updated    TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS activities (
            id      INTEGER PRIMARY KEY AUTOINCREMENT,
            car_id  INTEGER NOT NULL REFERENCES cars(id) ON DELETE CASCADE,
            type    TEXT NOT NULL,
            note    TEXT NOT NULL,
            created TEXT NOT NULL
        );
    ');
}

/**
 * The 10 demo cars: real dealer listings from a used-car search in
 * Schleswig-Holstein / Hamburg (Kleinanzeigen, November 2026).
 * Phone numbers are not stored. Listings may be sold by now.
 */
function seed(PDO $db)
{
    $dealers = [
        ['Autowerk Select', 'Trappenkamp'],
        ['Nord Automobile', 'Lübeck'],
        ['B & C KfZ Handel', 'Lübeck'],
        ['Autoland Nordwest', 'Gägelow'],
        ['Autohandel am Leuenkamp', 'Itzehoe'],
    ];
    $ins = $db->prepare('INSERT INTO dealers (name, city, type) VALUES (?, ?, "Händler")');
    $dealerIds = [];
    foreach ($dealers as $d) {
        $ins->execute($d);
        $dealerIds[$d[0]] = (int)$db->lastInsertId();
    }

    $base = 'https://www.kleinanzeigen.de/s-anzeige/';
    // make, model, body, year, km, price, tuv, dealer, url, status, score, notes
    $cars = [
        ['Opel', 'Astra 1.4', 'Kombi', 2007, 165000, 2699, '11/2028', 'Autowerk Select', 'opel-astra-1-4-benzin-tuev-neu/3532520544-216-897', 'angefragt', 5, 'Scheckheft, TÜV neu. Händler mit guten Bewertungen.'],
        ['Renault', 'Clio 1.2', 'Kombi', 2010, 165000, 2799, '08/2028', 'Nord Automobile', 'renault-clio-1-2-kombi-tuev-neu-08-2028/3543150849-216-419', 'neu', 3, ''],
        ['Ford', 'Focus 1.4', 'Schräghecklimousine', 2010, 165000, 2999, '07/2028', 'Nord Automobile', 'ford-focus-1-4-facelift-klima-ahk-tuev-neu-07-2028/3543147462-216-419', 'neu', 3, 'Klima, Anhängerkupplung.'],
        ['Honda', 'Jazz 1.4', 'Kleinwagen', 2006, 135000, 2800, '02/2028', 'B & C KfZ Handel', 'honda-jazz/3553858084-216-414', 'besichtigt', 4, 'Niedrigster Kilometerstand, sehr sparsam.'],
        ['Skoda', 'Fabia 1.4', 'Kombi', 2005, 145000, 2450, '2028', 'B & C KfZ Handel', 'skoda-fabia-1-4-l-tuev-neu/3520249021-216-414', 'neu', 3, ''],
        ['Skoda', 'Fabia 1.4', 'Kleinwagen', 2006, 188000, 2499, '08/2028', 'Autoland Nordwest', 'skoda-fabia-1-4-benzin-tuev-au-neu-pdc-garantie/3335406855-216-228', 'verhandelt', 4, 'Einziges Angebot mit schriftlicher 12-Monats-Garantie.'],
        ['Ford', 'Fiesta 1.3', 'Kleinwagen', 2007, 125000, 2299, '11/2028', 'Autowerk Select', 'ford-fiesta-1-3-benzin-tuev-neu/3510462226-216-897', 'neu', 3, ''],
        ['Opel', 'Astra 1.6', 'Schräghecklimousine', 2006, 152000, 2799, '11/2028', 'Autowerk Select', 'opel-astra-1-6-tuev-neu/3565397339-216-897', 'neu', 3, 'Zahnriemenwechsel bei 115.000 km.'],
        ['Peugeot', '207 CC 1.6', 'Cabrio', 2008, 175000, 2499, '10/2028', 'Autohandel am Leuenkamp', 'peugeot-207cc-cabrio-service-klima-tuev-neu-tausch/3557917907-216-13329', 'abgelehnt', 2, 'Widersprüchliche Angaben zum Serviceheft.'],
        ['Opel', 'Astra H 1.8', 'Kombi', 2005, 197000, 2499, '11/2028', 'Autohandel am Leuenkamp', 'opel-astra-h-1-8-tuev-neu-rueckfahrtkamera-service-usb-tausch/3568440431-216-13329', 'angefragt', 4, 'Rückfahrkamera, Bremsen und Fahrwerksteile neu.'],
    ];
    $now = gmdate('c');
    $insCar = $db->prepare('INSERT INTO cars
        (make, model, body, year, km, price, fuel, tuv_until, status, score, dealer_id, source_url, notes, created, updated)
        VALUES (?, ?, ?, ?, ?, ?, "Benzin", ?, ?, ?, ?, ?, ?, ?, ?)');
    $insAct = $db->prepare('INSERT INTO activities (car_id, type, note, created) VALUES (?, ?, ?, ?)');
    foreach ($cars as $c) {
        list($make, $model, $body, $year, $km, $price, $tuv, $dealer, $url, $status, $score, $notes) = $c;
        $insCar->execute([$make, $model, $body, $year, $km, $price, $tuv, $status, $score,
            $dealerIds[$dealer], $base . $url, $notes, $now, $now]);
        $carId = (int)$db->lastInsertId();
        $insAct->execute([$carId, 'notiz', 'Anzeige gefunden und gespeichert.', $now]);
        if ($status !== 'neu') {
            $insAct->execute([$carId, 'email', 'Händler angeschrieben: Unfallfrei? Reifen? TÜV? Garantie?', $now]);
        }
        if (in_array($status, ['besichtigt', 'verhandelt'], true)) {
            $insAct->execute([$carId, 'besichtigung', 'Probefahrt gemacht, Kaltstart ohne Auffälligkeiten.', $now]);
        }
    }
    $db->prepare('INSERT OR REPLACE INTO meta (k, v) VALUES ("seeded", ?)')->execute([$now]);
}

/* ------------------------------------------------------------------ */
/* Reading                                                              */
/* ------------------------------------------------------------------ */

function loadAll(PDO $db)
{
    $cars = $db->query('SELECT c.*, d.name AS dealer_name, d.city AS dealer_city
        FROM cars c LEFT JOIN dealers d ON d.id = c.dealer_id
        ORDER BY c.updated DESC, c.id DESC')->fetchAll();
    $dealers = $db->query('SELECT d.*, (SELECT COUNT(*) FROM cars c WHERE c.dealer_id = d.id) AS car_count
        FROM dealers d ORDER BY d.name')->fetchAll();
    $acts = $db->query('SELECT * FROM activities ORDER BY created DESC, id DESC LIMIT 500')->fetchAll();

    $stats = ['total' => count($cars), 'by_status' => array_fill_keys(STATUSES, 0), 'avg_price' => 0, 'avg_km' => 0];
    $sumP = 0;
    $sumK = 0;
    foreach ($cars as &$c) {
        foreach (['id', 'year', 'km', 'price', 'score', 'dealer_id'] as $f) {
            $c[$f] = $c[$f] === null ? null : (int)$c[$f];
        }
        $stats['by_status'][$c['status']]++;
        $sumP += $c['price'];
        $sumK += $c['km'];
    }
    unset($c);
    if ($cars) {
        $stats['avg_price'] = (int)round($sumP / count($cars));
        $stats['avg_km'] = (int)round($sumK / count($cars));
    }
    foreach ($dealers as &$d) {
        $d['id'] = (int)$d['id'];
        $d['rating'] = (int)$d['rating'];
        $d['car_count'] = (int)$d['car_count'];
    }
    unset($d);
    foreach ($acts as &$a) {
        $a['id'] = (int)$a['id'];
        $a['car_id'] = (int)$a['car_id'];
    }
    unset($a);
    return ['cars' => $cars, 'dealers' => $dealers, 'activities' => $acts, 'stats' => $stats,
        'statuses' => STATUSES, 'activity_types' => ACT_TYPES];
}

/* ------------------------------------------------------------------ */
/* Writing (all input validated, all queries prepared)                 */
/* ------------------------------------------------------------------ */

function saveCar(PDO $db, array $in)
{
    $id = isset($in['id']) ? (int)$in['id'] : 0;
    $car = [
        'make'       => text($in, 'make', 40, true),
        'model'      => text($in, 'model', 60, true),
        'body'       => text($in, 'body', 40),
        'year'       => number($in, 'year', 1950, (int)gmdate('Y') + 1),
        'km'         => number($in, 'km', 0, 2000000),
        'price'      => number($in, 'price', 0, 1000000),
        'fuel'       => text($in, 'fuel', 20) ?: 'Benzin',
        'tuv_until'  => text($in, 'tuv_until', 20),
        'status'     => choice($in, 'status', STATUSES),
        'score'      => number($in, 'score', 0, 5),
        'dealer_id'  => dealerId($db, $in),
        'source_url' => url($in, 'source_url'),
        'notes'      => text($in, 'notes', 1000),
    ];
    $now = gmdate('c');
    if ($id > 0) {
        $old = $db->prepare('SELECT status FROM cars WHERE id = ?');
        $old->execute([$id]);
        $oldStatus = $old->fetchColumn();
        if ($oldStatus === false) {
            throw new InvalidArgumentException('Auto nicht gefunden');
        }
        $sets = implode(', ', array_map(function ($k) { return "$k = :$k"; }, array_keys($car)));
        $stmt = $db->prepare("UPDATE cars SET $sets, updated = :updated WHERE id = :id");
        $stmt->execute($car + ['updated' => $now, 'id' => $id]);
        if ($oldStatus !== $car['status']) {
            $db->prepare('INSERT INTO activities (car_id, type, note, created) VALUES (?, "notiz", ?, ?)')
               ->execute([$id, 'Status: ' . $oldStatus . ' → ' . $car['status'], $now]);
        }
        return $id;
    }
    if ((int)$db->query('SELECT COUNT(*) FROM cars')->fetchColumn() >= MAX_CARS) {
        throw new InvalidArgumentException('Demo-Limit erreicht (' . MAX_CARS . ' Autos)');
    }
    $cols = implode(', ', array_keys($car));
    $vals = implode(', ', array_map(function ($k) { return ":$k"; }, array_keys($car)));
    $stmt = $db->prepare("INSERT INTO cars ($cols, created, updated) VALUES ($vals, :created, :updated)");
    $stmt->execute($car + ['created' => $now, 'updated' => $now]);
    $newId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO activities (car_id, type, note, created) VALUES (?, "notiz", "Auto angelegt.", ?)')
       ->execute([$newId, $now]);
    return $newId;
}

function addActivity(PDO $db, array $in)
{
    $carId = (int)($in['car_id'] ?? 0);
    $check = $db->prepare('SELECT id FROM cars WHERE id = ?');
    $check->execute([$carId]);
    if (!$check->fetchColumn()) {
        throw new InvalidArgumentException('Auto nicht gefunden');
    }
    if ((int)$db->query('SELECT COUNT(*) FROM activities')->fetchColumn() >= MAX_ACTS) {
        throw new InvalidArgumentException('Demo-Limit erreicht');
    }
    $now = gmdate('c');
    $db->prepare('INSERT INTO activities (car_id, type, note, created) VALUES (?, ?, ?, ?)')
       ->execute([$carId, choice($in, 'type', ACT_TYPES), text($in, 'note', 500, true), $now]);
    $db->prepare('UPDATE cars SET updated = ? WHERE id = ?')->execute([$now, $carId]);
}

function saveDealer(PDO $db, array $in)
{
    $id = (int)($in['id'] ?? 0);
    $d = [
        'name'   => text($in, 'name', 80, true),
        'city'   => text($in, 'city', 60),
        'type'   => choice($in, 'type', ['Händler', 'Privat']),
        'rating' => number($in, 'rating', 0, 5),
        'notes'  => text($in, 'notes', 500),
    ];
    if ($id > 0) {
        $stmt = $db->prepare('UPDATE dealers SET name = :name, city = :city, type = :type, rating = :rating, notes = :notes WHERE id = :id');
        $stmt->execute($d + ['id' => $id]);
    } else {
        if ((int)$db->query('SELECT COUNT(*) FROM dealers')->fetchColumn() >= MAX_CARS) {
            throw new InvalidArgumentException('Demo-Limit erreicht');
        }
        $stmt = $db->prepare('INSERT INTO dealers (name, city, type, rating, notes) VALUES (:name, :city, :type, :rating, :notes)');
        $stmt->execute($d);
    }
}

function exportCsv(PDO $db)
{
    $rows = $db->query('SELECT c.id, c.make, c.model, c.body, c.year, c.km, c.price, c.fuel, c.tuv_until,
        c.status, c.score, d.name AS dealer, d.city AS city, c.source_url, c.notes, c.updated
        FROM cars c LEFT JOIN dealers d ON d.id = c.dealer_id ORDER BY c.id')->fetchAll();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="car-crm.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel shows umlauts correctly
    fputcsv($out, ['ID', 'Marke', 'Modell', 'Karosserie', 'Baujahr', 'km', 'Preis €', 'Kraftstoff', 'TÜV bis',
        'Status', 'Bewertung', 'Händler', 'Ort', 'Anzeige', 'Notizen', 'Geändert'], ';');
    foreach ($rows as $r) {
        fputcsv($out, array_values($r), ';');
    }
    fclose($out);
    exit;
}

/* ------------------------------------------------------------------ */
/* Validation helpers                                                   */
/* ------------------------------------------------------------------ */

function text(array $in, $key, $max, $required = false)
{
    $v = isset($in[$key]) ? trim((string)$in[$key]) : '';
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $v);
    if ($required && $v === '') {
        throw new InvalidArgumentException("Feld \"$key\" fehlt");
    }
    if (mb_strlen($v) > $max) {
        throw new InvalidArgumentException("Feld \"$key\" ist zu lang (max. $max Zeichen)");
    }
    return $v;
}

function number(array $in, $key, $min, $max)
{
    $v = isset($in[$key]) ? $in[$key] : 0;
    if (!is_numeric($v)) {
        throw new InvalidArgumentException("Feld \"$key\" muss eine Zahl sein");
    }
    $v = (int)$v;
    if ($v < $min || $v > $max) {
        throw new InvalidArgumentException("Feld \"$key\" muss zwischen $min und $max liegen");
    }
    return $v;
}

function choice(array $in, $key, array $allowed)
{
    $v = isset($in[$key]) ? (string)$in[$key] : $allowed[0];
    if (!in_array($v, $allowed, true)) {
        throw new InvalidArgumentException("Ungültiger Wert für \"$key\"");
    }
    return $v;
}

function url(array $in, $key)
{
    $v = text($in, $key, 400);
    if ($v !== '' && !preg_match('~^https?://~i', $v)) {
        throw new InvalidArgumentException('Link muss mit http:// oder https:// beginnen');
    }
    return $v;
}

function dealerId(PDO $db, array $in)
{
    if (empty($in['dealer_id'])) {
        return null;
    }
    $stmt = $db->prepare('SELECT id FROM dealers WHERE id = ?');
    $stmt->execute([(int)$in['dealer_id']]);
    $id = $stmt->fetchColumn();
    if (!$id) {
        throw new InvalidArgumentException('Händler nicht gefunden');
    }
    return (int)$id;
}

/* ------------------------------------------------------------------ */
/* Responses                                                            */
/* ------------------------------------------------------------------ */

function requirePost()
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        fail('POST erforderlich', 405);
    }
}

function ok(array $data)
{
    echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail($msg, $code)
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}
