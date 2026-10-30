<?php
declare(strict_types=1);

// EDIT-003 regression: admission deadline = 3 business days (Mon-Fri) before
// the start date, holidays not considered. One rule, CohortStatus::admissionDeadline():
//  - Truth table by weekday of the start: Mon/Tue/Wed -5, Thu/Fri/Sat -3, Sun -4.
//  - No start date -> NULL; screens say "Sin fecha de inicio".
//  - Every save (create, admin edit, limited-role edit, import) writes the value
//    derived from the resulting start date; a deadline in the POST is ignored and
//    the field is not editable for any role.
//  - Detail and forms show the value of the current start date (never a stale
//    stored one); the form script previews it with the same rule (checked in node).
//  - The data SQL handed over as text (MySQL, WEEKDAY + CASE) gives the same date
//    as the PHP function for every day of 2024-2028, and its backup restores.
// Each scenario runs in its own PHP process through the real Router (method
// override + CSRF), controllers, services and views; imports call the service.
// Isolated: synthetic SQLite in memory, never loads .env or an operational database.
// Run: php tests/cohort_admission_deadline.php

const RESULT_MARKER = '@@EDIT003@@';
const C_MON = 1;      // start Mon 2026-10-05, stale stored deadline
const C_NOSTART = 2;  // no start date, stale stored deadline
const C_B2B = 3;      // start Thu 2026-10-08, B2B, stale stored deadline

// ─── Data SQL handed over as text (MySQL 8) ───────────────────────────────
const SQL_DEADLINE = "DATE_SUB(start_date, INTERVAL (CASE WHEN WEEKDAY(start_date) <= 2 THEN 5 WHEN WEEKDAY(start_date) = 6 THEN 4 ELSE 3 END) DAY)";
const SQL_COUNT = "SELECT COUNT(*) AS distintas FROM cohorts WHERE NOT (admission_deadline_date <=> " . SQL_DEADLINE . ")";
const SQL_SAMPLE = "SELECT cohort_code, start_date, admission_deadline_date AS limite_guardado, " . SQL_DEADLINE . " AS limite_calculado FROM cohorts WHERE NOT (admission_deadline_date <=> " . SQL_DEADLINE . ") ORDER BY start_date IS NULL, start_date, cohort_code LIMIT 20";
const SQL_BACKUP = "SELECT CONCAT('UPDATE cohorts SET admission_deadline_date = ', COALESCE(CONCAT('''', admission_deadline_date, ''''), 'NULL'), ', updated_at = updated_at WHERE id = ', id, ';') AS restore_sql FROM cohorts WHERE NOT (admission_deadline_date <=> " . SQL_DEADLINE . ")";
const SQL_UPDATE = "UPDATE cohorts SET admission_deadline_date = " . SQL_DEADLINE . ", updated_at = updated_at WHERE NOT (admission_deadline_date <=> " . SQL_DEADLINE . ")";

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/vendor/autoload.php'; // PhpSpreadsheet for the import scenario
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        require APP_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    }
}, true, true);

use App\Services\CohortStatus;

if (($argv[1] ?? '') === '--scenario') {
    runScenario(json_decode(base64_decode($argv[2]), true, 512, JSON_THROW_ON_ERROR));
    exit(0);
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
}

function scenario(string $role, string $method, string $path, array $post = [], ?string $csv = null): array
{
    $spec = compact('role', 'method', 'path', 'post', 'csv');
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --scenario ' . escapeshellarg(base64_encode(json_encode($spec))) . ' 2>&1';
    $output = (string) shell_exec($cmd);
    $pos = strrpos($output, RESULT_MARKER);
    check($pos !== false, "no result from child ({$role} {$method} {$path}): " . substr($output, -800));
    $result = json_decode(substr($output, $pos + strlen(RESULT_MARKER)), true, 512, JSON_THROW_ON_ERROR);
    check(!preg_match('/(Fatal error|Warning|Notice|Deprecated):/', $result['body']), "PHP error in {$method} {$path}: " . substr($result['body'], 0, 600));
    return $result;
}

function adminForm(string $code, array $overrides = []): array
{
    return array_merge([
        '_csrf' => 'test-csrf',
        'cohort_code' => $code, 'name' => 'Cohorte ' . $code, 'correlative_number' => '1',
        'total_admission_target' => '10', 'b2b_admission_target' => '5', 'b2c_admission_target' => '5',
        'b2b_admissions' => '2', 'b2c_admissions' => '3',
        'financial_target_revenue' => '0', 'financial_actual_revenue' => '0',
        'start_date' => '2026-10-05', 'end_date' => '2027-01-29',
        'related_project' => 'KODIGO', 'assigned_coach' => 'Coach Prueba', 'bootcamp_type' => 'FSJ',
        'area' => 'academic', 'assigned_class_schedule' => 'Lun-Mié 18:00-20:00',
        'admission_deadline_date' => '1999-01-01', // manual value: must be ignored
    ], $overrides);
}

function update(string $role, int $id, array $post): array
{
    return scenario($role, 'POST', '/cohorts/' . $id, ['_method' => 'PUT', '_csrf' => 'test-csrf'] + $post);
}

function stored(array $res, string $code): ?string
{
    foreach ($res['cohorts'] as $r) {
        if ($r['cohort_code'] === $code) {
            return $r['admission_deadline_date'];
        }
    }
    throw new RuntimeException("FAIL: cohort {$code} not found");
}

/** The read-only deadline input of a form. */
function deadlineInput(string $body): string
{
    check(preg_match('/<input\b[^>]*\bid="admission_deadline_date"[^>]*>/s', $body, $m) === 1, 'deadline input rendered');
    return $m[0];
}

function detailDeadline(string $body): ?string
{
    return preg_match('/<strong>Límite de admisión<\/strong>\s*<span>([^<]+)<\/span>/u', $body, $m) === 1 ? $m[1] : null;
}

/** MySQL text -> SQLite: same expression, translated function by function. */
function toSqlite(string $sql): string
{
    $sql = preg_replace('/DATE_SUB\((\w+), INTERVAL \((.+?END)\) DAY\)/', "date($1, '-' || ($2) || ' days')", $sql);
    return str_replace('<=>', 'IS', $sql);
}

function sqlitePdo(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    // MySQL WEEKDAY(): 0 = Monday ... 6 = Sunday; NULL in, NULL out.
    $pdo->sqliteCreateFunction('WEEKDAY', static fn(?string $d): ?int => $d === null ? null : (int) date('N', strtotime($d)) - 1, 1);
    // MySQL CONCAT(): NULL if any argument is NULL.
    $pdo->sqliteCreateFunction('CONCAT', static fn(...$a): ?string => in_array(null, $a, true) ? null : implode('', $a), -1);
    return $pdo;
}

$report = [];
$offsets = [1 => 5, 2 => 5, 3 => 5, 4 => 3, 5 => 3, 6 => 3, 7 => 4]; // ISO weekday => days back

// ─── 1. The rule ────────────────────────────────────────────────────────
check(CohortStatus::admissionDeadline('2026-10-05') === '2026-09-30', 'audit example: Mon 05/10/2026 -> Wed 30/09/2026');
$week = [
    '2026-10-05' => '2026-09-30', // lunes
    '2026-10-06' => '2026-10-01', // martes
    '2026-10-07' => '2026-10-02', // miércoles
    '2026-10-08' => '2026-10-05', // jueves
    '2026-10-09' => '2026-10-06', // viernes
    '2026-10-10' => '2026-10-07', // sábado
    '2026-10-11' => '2026-10-07', // domingo
];
foreach ($week as $start => $want) {
    check(CohortStatus::admissionDeadline($start) === $want, "{$start}: " . CohortStatus::admissionDeadline($start) . " vs {$want}");
}
check(CohortStatus::admissionDeadline('2026-01-05') === '2025-12-31', 'year crossing: Mon 05/01/2026 -> Wed 31/12/2025');
check(CohortStatus::admissionDeadline('2026-03-02') === '2026-02-25', 'month crossing: Mon 02/03/2026 -> Wed 25/02/2026');
check(CohortStatus::admissionDeadline('2024-03-04') === '2024-02-28', 'leap year: Mon 04/03/2024 -> Wed 28/02/2024');
check(CohortStatus::admissionDeadline('2026-10-05 00:00:00') === '2026-09-30', 'DATETIME value');
foreach ([null, '', '   ', '0000-00-00', '2026-02-30', '05/10/2026', 'abc'] as $none) {
    check(CohortStatus::admissionDeadline($none) === null, 'no deadline for ' . json_encode($none));
}
// Every day 2024-2028: the truth table, and an independent oracle (a weekday
// with exactly 3 weekdays in [deadline, start)).
$days = [];
for ($d = new DateTimeImmutable('2024-01-01'); $d <= new DateTimeImmutable('2028-12-31'); $d = $d->modify('+1 day')) {
    $start = $d->format('Y-m-d');
    $deadline = CohortStatus::admissionDeadline($start);
    $days[$start] = $deadline;
    check($deadline === $d->modify('-' . $offsets[(int) $d->format('N')] . ' days')->format('Y-m-d'), "truth table {$start}");
    $weekdays = 0;
    for ($x = new DateTimeImmutable($deadline); $x < $d; $x = $x->modify('+1 day')) {
        $weekdays += (int) $x->format('N') <= 5 ? 1 : 0;
    }
    check((int) (new DateTimeImmutable($deadline))->format('N') <= 5 && $weekdays === 3, "oracle {$start}");
}
$report[] = 'regla: ejemplo del informe, 7 días de la semana, cruce de mes/año/bisiesto, sin fecha, ' . count($days) . ' días (2024-2028) contra la tabla de verdad';

// ─── 2. Data SQL = PHP function (and the backup restores) ────────────────
$pdo = sqlitePdo();
$pdo->exec('CREATE TABLE cohorts (id INTEGER PRIMARY KEY, cohort_code TEXT, start_date TEXT, admission_deadline_date TEXT, updated_at TEXT)');
$ins = $pdo->prepare('INSERT INTO cohorts (id, cohort_code, start_date, admission_deadline_date, updated_at) VALUES (?, ?, ?, ?, ?)');
$id = 0;
$original = [];
foreach ($days as $start => $deadline) {
    $id++;
    // A third already right, a third stale, a third empty; plus cohorts without start date.
    $kept = match ($id % 3) { 0 => $deadline, 1 => '2020-01-01', default => null };
    $ins->execute([$id, 'C' . $id, $start, $kept, '2026-01-01 10:00:00']);
    $original[$id] = $kept;
}
foreach ([[null, '2026-05-01'], [null, null]] as [$start, $kept]) {
    $id++;
    $ins->execute([$id, 'C' . $id, $start, $kept, '2026-01-01 10:00:00']);
    $original[$id] = $kept;
}
$calc = $pdo->query('SELECT start_date, ' . toSqlite(SQL_DEADLINE) . ' AS d FROM cohorts')->fetchAll();
foreach ($calc as $r) {
    check($r['d'] === CohortStatus::admissionDeadline($r['start_date']), "SQL = PHP for {$r['start_date']}: {$r['d']}");
}
$wrong = count(array_filter($original, static fn($v, $k) => $v !== ($k <= count($days) ? $days[array_keys($days)[$k - 1]] : null), ARRAY_FILTER_USE_BOTH));
check((int) $pdo->query(toSqlite(SQL_COUNT))->fetchColumn() === $wrong, '(a) count = cohorts whose stored value differs');
$sample = $pdo->query(toSqlite(SQL_SAMPLE))->fetchAll();
check(count($sample) === 20 && $sample[0]['limite_calculado'] === CohortStatus::admissionDeadline($sample[0]['start_date']), '(a) sample of 20 with stored and computed');
$backup = $pdo->query(toSqlite(SQL_BACKUP))->fetchAll(PDO::FETCH_COLUMN);
check(count($backup) === $wrong, 'backup: one restore statement per cohort to change');
$pdo->exec(toSqlite(SQL_UPDATE));
check((int) $pdo->query(toSqlite(SQL_COUNT))->fetchColumn() === 0, '(b) after the UPDATE nothing differs');
check($pdo->query("SELECT COUNT(*) FROM cohorts WHERE updated_at <> '2026-01-01 10:00:00'")->fetchColumn() == 0, 'updated_at untouched');
check($pdo->query('SELECT admission_deadline_date FROM cohorts WHERE id = ' . $id)->fetchColumn() === null && $pdo->query('SELECT admission_deadline_date FROM cohorts WHERE id = ' . ($id - 1))->fetchColumn() === null, 'no start date -> NULL');
foreach ($backup as $restore) {
    $pdo->exec($restore);
}
$restored = $pdo->query('SELECT id, admission_deadline_date FROM cohorts')->fetchAll(PDO::FETCH_KEY_PAIR);
check($restored == $original, 'backup statements restore every previous value');
$report[] = "SQL de datos: WEEKDAY/CASE = función PHP en " . count($days) . " días; (a) cuenta {$wrong} distintas; (b) las deja en 0; el respaldo restaura todo";

// ─── 3. Save paths ──────────────────────────────────────────────────────
$res = scenario('admin', 'POST', '/cohorts', adminForm('CR_MON'));
check(($res['flash']['error'] ?? '') === '' && stored($res, 'CR_MON') === '2026-09-30', 'create Mon 05/10 -> 30/09, manual 1999-01-01 ignored: ' . stored($res, 'CR_MON'));
$res = scenario('admin', 'POST', '/cohorts', adminForm('CR_JAN', ['start_date' => '2026-01-05', 'end_date' => '2026-03-05']));
check(stored($res, 'CR_JAN') === '2025-12-31', 'create Mon 05/01/2026 -> 31/12/2025');
$report[] = 'crear: 05/10/2026 -> 30/09/2026 y 05/01/2026 -> 31/12/2025, con un límite manual en el POST que se ignora';

$res = update('admin', C_MON, adminForm('MON', ['start_date' => '2026-10-11', 'end_date' => '2027-01-29']));
check(stored($res, 'MON') === '2026-10-07', 'admin edit: start -> Sun 11/10 updates the deadline to 07/10, manual ignored: ' . stored($res, 'MON'));
$res = update('admin', C_MON, adminForm('MON', ['admission_deadline_date' => '2030-12-31']));
check(stored($res, 'MON') === '2026-09-30', 'admin edit without start change: recomputed, manual 2030-12-31 ignored');
$report[] = 'editar (admin): cambiar inicio a domingo 11/10 -> límite 07/10; un límite manual se ignora';

$res = update('admissions_b2b', C_B2B, ['b2b_admissions' => '4', 'admission_deadline_date' => '2030-12-31']);
check(stored($res, 'B2B') === '2026-10-05', 'limited role save: stale 2020-01-01 recomputed to Mon 05/10 (start Thu 08/10)');
check(!in_array('admission_deadline_date', App\Core\Auth::getEditableCohortFields(), true), 'no role edits the deadline (no session: empty)');
$all = (new ReflectionClassConstant(App\Core\Auth::class, 'ALL_COHORT_FIELDS'))->getValue();
check(!in_array('admission_deadline_date', $all, true), 'admin editable fields do not include the deadline');
// Admin cannot save it without dates (DATA-002); a limited-role save still recalculates.
$res = update('admin', C_NOSTART, adminForm('NOSTART', ['start_date' => '', 'end_date' => '', 'name' => 'Sin inicio']));
check(str_contains((string) ($res['flash']['error'] ?? ''), 'fecha de inicio') && stored($res, 'NOSTART') === '2026-05-01', 'admin save without dates is blocked by DATA-002, nothing written');
$res = update('admissions_b2b', C_NOSTART, ['b2b_admissions' => '1']);
check(stored($res, 'NOSTART') === null, 'no start date: stale 2026-05-01 becomes NULL on save');
$report[] = 'roles limitados: su guardado recalcula (B2B) y sin fecha de inicio el límite queda NULL; ningún rol lo edita';

$csv = "name,project,start_date,end_date,meta_total\nImport Jueves,KODIGO,2026-10-08,2027-01-29,10\nImport Domingo,KODIGO,2026-10-11,2027-01-29,10\n";
$res = scenario('admin', 'IMPORT', '', [], $csv);
check(($res['import']['inserted'] ?? 0) === 2, 'import inserted 2: ' . json_encode($res['import']));
$byName = array_column($res['cohorts'], 'admission_deadline_date', 'name');
check($byName['Import Jueves'] === '2026-10-05' && $byName['Import Domingo'] === '2026-10-07', 'import: Thu 08/10 -> 05/10, Sun 11/10 -> 07/10');
$report[] = 'importar: jueves 08/10 -> 05/10, domingo 11/10 -> 07/10';

// ─── 4. Detail and forms (value of the current start date) ──────────────
check(detailDeadline(scenario('admin', 'GET', '/cohorts/' . C_MON)['body']) === '30 Sep 2026', 'detail: computed 30 Sep 2026, not the stale 2020-01-01');
check(detailDeadline(scenario('admin', 'GET', '/cohorts/' . C_NOSTART)['body']) === 'Sin fecha de inicio', 'detail without start date');

$create = scenario('admin', 'GET', '/cohorts/create')['body'];
$tag = deadlineInput($create);
check(str_contains($tag, 'readonly') && !str_contains($tag, 'name=') && str_contains($tag, 'value="Sin fecha de inicio"'), 'create: read-only, not posted, empty legend: ' . $tag);
check(str_contains($create, 'Se calcula: 3 días hábiles antes del inicio (no considera feriados).'), 'create: rule legend');
check(str_contains($create, '/assets/js/cohort-admission-deadline.js'), 'create loads the preview script');
foreach (['admin', 'admissions_b2b'] as $role) {
    $edit = scenario($role, 'GET', '/cohorts/' . C_MON . '/edit')['body'];
    $tag = deadlineInput($edit);
    check(str_contains($tag, 'readonly') && !str_contains($tag, 'name=') && str_contains($tag, 'value="30/09/2026"'), "edit ({$role}): computed 30/09/2026, read-only, not posted: {$tag}");
    check(str_contains($edit, '/assets/js/cohort-admission-deadline.js'), "edit ({$role}) loads the preview script");
}
check(str_contains(deadlineInput(scenario('admin', 'GET', '/cohorts/' . C_NOSTART . '/edit')['body']), 'value="Sin fecha de inicio"'), 'edit without start date');
$report[] = 'detalle y formularios: muestran el valor calculado (no el guardado viejo), solo lectura, «Sin fecha de inicio» sin inicio';

// ─── 5. Form script: same rule, updates while the start date changes ────
$node = trim((string) shell_exec('node --version 2>&1'));
if (str_starts_with($node, 'v')) {
    $dom = <<<'JS'
const handlers = {}; let ready;
const start = { value: process.argv[3], addEventListener: (ev, fn) => { handlers[ev] = fn; } };
const output = { value: '' };
global.document = {
  getElementById: (id) => (id === 'start_date' ? start : null),
  querySelector: (sel) => (sel === '[data-admission-deadline]' ? output : null),
  addEventListener: (ev, fn) => { if (ev === 'DOMContentLoaded') ready = fn; },
};
require(process.argv[2]); ready();
const out = [output.value];
for (const v of JSON.parse(require('fs').readFileSync(process.argv[4], 'utf8'))) { start.value = v; handlers.input(); out.push(output.value); }
console.log(JSON.stringify(out));
JS;
    $probe = tempnam(sys_get_temp_dir(), 'edit003dom');
    $inputs = tempnam(sys_get_temp_dir(), 'edit003in');
    file_put_contents($probe, $dom);
    $values = array_merge(array_keys($days), ['', '2026-02-30', 'abc']);
    file_put_contents($inputs, json_encode($values));
    $out = json_decode(trim((string) shell_exec('node ' . escapeshellarg($probe) . ' ' . escapeshellarg(APP_ROOT . '/public/assets/js/cohort-admission-deadline.js') . ' ' . escapeshellarg('2026-10-05') . ' ' . escapeshellarg($inputs) . ' 2>&1')), true);
    @unlink($probe);
    @unlink($inputs);
    check(is_array($out) && $out[0] === '30/09/2026', 'script: value on load ' . json_encode($out[0] ?? null));
    foreach ($values as $i => $v) {
        $want = CohortStatus::admissionDeadline($v);
        $want = $want === null ? 'Sin fecha de inicio' : date('d/m/Y', strtotime($want));
        check($out[$i + 1] === $want, "script = PHP for {$v}: {$out[$i + 1]} vs {$want}");
    }
    $report[] = 'script del formulario (node ' . $node . '): se actualiza al cambiar el inicio; igual a PHP en ' . count($values) . ' valores';
}

echo implode("\n", $report), "\n";
echo "PASS: EDIT-003 one admission-deadline rule (PHP = SQL = JS), recalculated on every save, manual values ignored, read-only in forms, computed in detail (synthetic SQLite).\n";

// ═════════════════════════════════════════════════════════════════════════
//  Child process
// ═════════════════════════════════════════════════════════════════════════
function runScenario(array $spec): void
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'), 0);
    $pdo->exec("CREATE TABLE cohorts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, cohort_code TEXT UNIQUE NOT NULL, name TEXT NOT NULL,
        correlative_number INTEGER NOT NULL DEFAULT 0,
        total_admission_target INTEGER NOT NULL DEFAULT 0, b2b_admission_target INTEGER NOT NULL DEFAULT 0,
        b2c_admission_target INTEGER NOT NULL DEFAULT 0, b2b_admissions INTEGER NOT NULL DEFAULT 0,
        b2c_admissions INTEGER NOT NULL DEFAULT 0, incaf_enrolled INTEGER, incaf_b2b INTEGER, incaf_b2c INTEGER,
        financial_target_revenue NUMERIC NOT NULL DEFAULT 0, financial_actual_revenue NUMERIC NOT NULL DEFAULT 0,
        financial_target_revenue_b2b NUMERIC, financial_target_revenue_b2c NUMERIC, financial_actual_revenue_b2b NUMERIC, financial_actual_revenue_b2c NUMERIC,
        admission_deadline_date TEXT, start_date TEXT, end_date TEXT, related_project TEXT, assigned_coach TEXT,
        bootcamp_type TEXT, area TEXT, assigned_class_schedule TEXT,
        training_status TEXT NOT NULL DEFAULT 'not_started',
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, full_name TEXT, role TEXT, is_active INTEGER DEFAULT 1);
    CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT, entity_type TEXT,
        entity_id INTEGER, old_values TEXT, new_values TEXT, ip_address TEXT, created_at TEXT);
    CREATE TABLE cohort_comments (id INTEGER PRIMARY KEY, cohort_id INTEGER, section_id INTEGER, user_id INTEGER,
        category TEXT, body TEXT, created_at TEXT);");
    $insert = $pdo->prepare('INSERT INTO cohorts (id, cohort_code, name, total_admission_target, b2b_admission_target, b2c_admission_target,
        start_date, end_date, related_project, assigned_coach, bootcamp_type, assigned_class_schedule, admission_deadline_date)
        VALUES (?, ?, ?, 10, 5, 5, ?, ?, ?, ?, ?, ?, ?)');
    $insert->execute([C_MON, 'MON', 'Cohorte lunes', '2026-10-05', '2027-01-29', 'KODIGO', 'Coach', 'FSJ', 'Lun 18:00', '2020-01-01']);
    $insert->execute([C_NOSTART, 'NOSTART', 'Cohorte sin inicio', null, null, 'KODIGO', 'Coach', 'FSJ', 'Lun 18:00', '2026-05-01']);
    $insert->execute([C_B2B, 'B2B', 'Cohorte jueves', '2026-10-08', '2027-01-29', 'KODIGO', 'Coach', 'FSJ', 'Lun 18:00', '2020-01-01']);
    $pdo->exec("INSERT INTO users (id, username, full_name, role) VALUES (1, 'probe', 'EDIT-003 probe', '{$spec['role']}')");

    $reflection = new ReflectionClass(App\Core\Database::class);
    $db = $reflection->newInstanceWithoutConstructor();
    $reflection->getProperty('pdo')->setValue($db, $pdo);
    $reflection->getProperty('instance')->setValue(null, $db);
    // Synthetic authenticated session; authentication itself is outside this test.
    (new ReflectionProperty(App\Core\Auth::class, 'booted'))->setValue(null, true);
    App\Services\CohortStatus::freezeNow('2026-09-01 18:00:00');
    $_SESSION = [
        'user' => ['id' => 1, 'username' => 'probe', 'full_name' => 'EDIT-003 probe', 'email' => '', 'role' => $spec['role']],
        App\Core\Csrf::SESSION_KEY => 'test-csrf',
    ];

    $import = null;
    register_shutdown_function(static function () use ($pdo, &$import): void {
        $body = '';
        while (ob_get_level() > 0) {
            $body = ob_get_clean() . $body;
        }
        $error = error_get_last();
        if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR], true)) {
            $body .= "\nFatal error: " . $error['message'];
        }
        echo RESULT_MARKER, json_encode([
            'status'  => http_response_code() ?: 200,
            'body'    => $body,
            'cohorts' => $pdo->query('SELECT * FROM cohorts ORDER BY id')->fetchAll(),
            'flash'   => $_SESSION['_flash'] ?? [],
            'import'  => $import,
        ]);
    });

    ob_start();
    if ($spec['method'] === 'IMPORT') {
        $file = tempnam(sys_get_temp_dir(), 'edit003') . '.csv';
        file_put_contents($file, $spec['csv']);
        try {
            $import = (new App\Services\CohortImportService())->processFile($file, 'prueba.csv');
        } finally {
            @unlink($file);
            @unlink(substr($file, 0, -4));
        }
        return;
    }

    $_SERVER['REQUEST_METHOD'] = $spec['method'];
    $_SERVER['REQUEST_URI'] = $spec['path'];
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    $_GET = [];
    $_POST = $spec['post'];
    $_REQUEST = $_POST;

    $router = new App\Core\Router();
    require APP_ROOT . '/routes/web.php';
    $router->dispatch();
}

// Same contracts as bootstrap/app.php helpers, without reading .env.
function env(string $key, mixed $default = null): mixed
{
    $value = getenv($key);
    return $value === false ? $default : $value;
}
function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}
function asset(string $path): string
{
    return '/assets/' . ltrim($path, '/');
}
function csrf_token(): string
{
    return App\Core\Csrf::token();
}
function csrf_field(): string
{
    return App\Core\Csrf::field();
}
