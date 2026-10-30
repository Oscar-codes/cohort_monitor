<?php
declare(strict_types=1);

// EDIT-001 / DET-003 regression: INCAF fields (incaf_enrolled, incaf_b2b,
// incaf_b2c; NULL = no data) only on INCAF cohorts.
//  - One rule, CohortService::isIncafProject(): the project starts with "INCAF",
//    ignoring case and leading spaces. Same rule in cohort-incaf-fields.js.
//  - Save (create, admin edit, limited-role edit, import): project not INCAF
//    -> the three fields are NULL; INCAF -> kept. Values cleared by the save
//    are logged in audit_log (clear_incaf_fields, old_values with column names).
//  - Forms (create / edit): the fields are in [data-incaf-fields], hidden unless
//    the current project is INCAF; role permissions (readonly) unchanged.
//  - Detail: INCAF -> the three values (or "Sin dato") in Admisiones; otherwise
//    nothing is rendered, so no empty slot.
// Each scenario runs in its own PHP process through the real Router (method
// override + CSRF), controllers, services and views; imports call the service.
// Isolated: synthetic SQLite in memory, never loads .env or an operational database.
// Run: php tests/cohort_incaf_fields.php

const RESULT_MARKER = '@@EDIT001@@';
const INC31 = 1;     // INCAF 3.1 with data
const KOD_STALE = 2; // KODIGO with leftover INCAF values
const INC3_NULL = 3; // INCAF 3 without data
const KOD_B2B = 4;   // KODIGO, B2B, leftover INCAF values

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/vendor/autoload.php'; // PhpSpreadsheet for the import scenario
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        require APP_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    }
}, true, true);

use App\Services\CohortService;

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

/** Run one request (or one import) in a child process and return what it observed. */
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

/** Complete admin form (every field of CohortController::collectFormData). */
function adminForm(string $code, array $overrides = []): array
{
    return array_merge([
        '_csrf' => 'test-csrf',
        'cohort_code' => $code, 'name' => 'Cohorte ' . $code, 'correlative_number' => '1',
        'total_admission_target' => '10', 'b2b_admission_target' => '5', 'b2c_admission_target' => '5',
        'b2b_admissions' => '2', 'b2c_admissions' => '3',
        'incaf_enrolled' => '10', 'incaf_b2b' => '4', 'incaf_b2c' => '6',
        'financial_target_revenue' => '0', 'financial_actual_revenue' => '0',
        'start_date' => '2026-11-02', 'end_date' => '2027-01-29',
        'related_project' => 'INCAF 3.1', 'assigned_coach' => 'Coach Prueba', 'bootcamp_type' => 'FSJ',
        'area' => 'academic', 'assigned_class_schedule' => 'Lun-Mié 18:00-20:00',
    ], $overrides);
}

function update(string $role, int $id, array $post): array
{
    return scenario($role, 'POST', '/cohorts/' . $id, ['_method' => 'PUT', '_csrf' => 'test-csrf'] + $post);
}

function row(array $res, string $code): ?array
{
    foreach ($res['cohorts'] as $r) {
        if ($r['cohort_code'] === $code) {
            return $r;
        }
    }
    return null;
}

function incaf(?array $row): array
{
    check($row !== null, 'cohort row exists');
    return array_map(static fn($v) => $v === null ? null : (int) $v, array_intersect_key($row, array_flip(CohortService::INCAF_FIELDS)));
}

function clearLogs(array $res): array
{
    return array_values(array_filter($res['audit'], static fn(array $a): bool => $a['action'] === 'clear_incaf_fields'));
}

/** The [data-incaf-fields] group of a form: [hidden?, inputs by id]. */
function incafGroup(string $body): array
{
    check(preg_match('/<div class="row g-3 mt-1" data-incaf-fields\s*(hidden)?\s*>(.*?)<\/div>\s*<\/div>\s*<\/div>/s', $body, $m) === 1, 'INCAF group rendered');
    preg_match_all('/<input\b[^>]*\bid="(incaf_[a-z0-9]+)"[^>]*>/s', $m[2], $inputs, PREG_SET_ORDER);
    $byId = [];
    foreach ($inputs as [$tag, $id]) {
        $byId[$id] = $tag;
    }
    return ['hidden' => ($m[1] ?? '') === 'hidden', 'inputs' => $byId];
}

/** Detail: the Admisiones breakdown items (label => value). */
function breakdown(string $body): array
{
    check(preg_match('/Admisiones<\/h2>.*?<div class="cohort-admission-breakdown">(.*?)<\/div>\s*<\/div>\s*<\/section>/s', $body, $m) === 1, 'Admisiones breakdown rendered');
    preg_match_all('/<div[^>]*>\s*<span>([^<]+)<\/span>\s*<strong>([^<]*)<\/strong>\s*<\/div>/', $m[1], $items, PREG_SET_ORDER);
    $out = [];
    foreach ($items as [, $label, $value]) {
        $out[$label] = $value;
    }
    // No empty slot: every child <div> of the breakdown is a label/value item.
    check(substr_count($m[1], '<div') === count($items), 'breakdown has only filled items: ' . json_encode($out));
    return $out;
}

$report = [];
$null3 = ['incaf_enrolled' => null, 'incaf_b2b' => null, 'incaf_b2c' => null];

// ─── 1. The rule (values seen in the dumps + edge cases) ────────────────
$incafValues = ['INCAF', 'INCAF 3', 'INCAF 3.1', 'INCAF 3.2', 'incaf', 'Incaf 3.1', '  INCAF 3.1', "\tincaf 3"];
$otherValues = ['KODIGO', 'MINEDUCYT', 'ALDEA', 'KEY INSTITUTE', 'LAMAR', 'LAMARR', 'MINSAL', 'SIMAN', '1', '2', '', '   ', null, 'Proyecto INCAF', 'SIN INCAF', 'INCA'];
foreach ($incafValues as $v) {
    check(CohortService::isIncafProject($v), 'INCAF: ' . json_encode($v));
}
foreach ($otherValues as $v) {
    check(!CohortService::isIncafProject($v), 'not INCAF: ' . json_encode($v));
}
check(CohortService::applyIncafRule(['incaf_b2b' => 3, 'x' => 1], 'KODIGO') === ['incaf_b2b' => null, 'x' => 1, 'incaf_enrolled' => null, 'incaf_b2c' => null], 'applyIncafRule: other fields untouched');
check(array_intersect_key(CohortService::applyIncafRule(['incaf_enrolled' => 7, 'incaf_b2b' => 3, 'incaf_b2c' => 4], ''), $null3) === $null3, 'applyIncafRule: empty project -> NULL');
check(CohortService::applyIncafRule(['incaf_enrolled' => 7, 'incaf_b2b' => 3, 'incaf_b2c' => 4], 'incaf 3') === ['incaf_enrolled' => 7, 'incaf_b2b' => 3, 'incaf_b2c' => 4], 'applyIncafRule: INCAF kept');

// Same rule in the form script (when node is available).
$js = (string) file_get_contents(APP_ROOT . '/public/assets/js/cohort-incaf-fields.js');
check(preg_match('#const INCAF_PROJECT = (/\^\\\\s\*incaf/i);#', $js, $jsRule) === 1, 'form script uses /^\s*incaf/i');
$node = trim((string) shell_exec('node --version 2>&1'));
if (str_starts_with($node, 'v')) {
    $cases = array_map(static fn($v) => (string) $v, array_merge($incafValues, $otherValues));
    // Through a file: on Windows the shell would strip the quotes of an inline script.
    $probe = tempnam(sys_get_temp_dir(), 'edit001js');
    file_put_contents($probe, 'const r=' . $jsRule[1] . ';console.log(JSON.stringify(' . json_encode($cases) . '.map(v=>r.test(v))));');
    $jsOut = trim((string) shell_exec('node ' . escapeshellarg($probe) . ' 2>&1'));
    @unlink($probe);
    $phpOut = json_encode(array_map(static fn($v) => CohortService::isIncafProject($v), $cases));
    check($jsOut === $phpOut, "JS rule = PHP rule: {$jsOut} vs {$phpOut}");
    $report[] = 'regla JS = regla PHP en ' . count($cases) . ' valores (node ' . $node . ')';

    // Typing in the project field shows/hides the group without reloading;
    // hidden inputs are disabled (not sent); readonly (role) inputs stay locked.
    $dom = <<<'JS'
const handlers = {}; let ready;
const input = (readonly) => ({ disabled: readonly, hasAttribute: (a) => a === 'readonly' && readonly });
const fields = [input(false), input(false), input(true)];
const group = { hidden: true, querySelectorAll: () => fields };
const project = { value: process.argv[3], addEventListener: (ev, fn) => { handlers[ev] = fn; } };
global.document = {
  getElementById: (id) => (id === 'related_project' ? project : null),
  querySelector: (sel) => (sel === '[data-incaf-fields]' ? group : null),
  addEventListener: (ev, fn) => { if (ev === 'DOMContentLoaded') ready = fn; },
};
require(process.argv[2]); ready();
const state = () => [group.hidden, fields.map((f) => f.disabled)];
const out = [state()];
for (const v of process.argv.slice(4)) { project.value = v; handlers.input(); out.push(state()); }
console.log(JSON.stringify(out));
JS;
    $probe = tempnam(sys_get_temp_dir(), 'edit001dom');
    file_put_contents($probe, $dom);
    $run = static fn(string ...$values): mixed => json_decode(trim((string) shell_exec('node ' . escapeshellarg($probe) . ' ' . implode(' ', array_map('escapeshellarg', array_merge([APP_ROOT . '/public/assets/js/cohort-incaf-fields.js'], $values))) . ' 2>&1')), true);
    $states = $run('KODIGO', 'INCAF 3', 'INCAF 3.1', 'MINSAL', 'incaf');
    @unlink($probe);
    check($states === [
        [true,  [true, true, true]],    // load with KODIGO: hidden
        [false, [false, false, true]],  // typed "INCAF 3": shown, role-locked stays disabled
        [false, [false, false, true]],  // "INCAF 3.1"
        [true,  [true, true, true]],    // "MINSAL": hidden again
        [false, [false, false, true]],  // "incaf"
    ], 'form script toggles while typing: ' . json_encode($states));
    $report[] = 'formulario: al escribir KODIGO -> INCAF 3 -> INCAF 3.1 -> MINSAL -> incaf se oculta/muestra sin recargar';
}

// ─── 2. Create ──────────────────────────────────────────────────────────
foreach (['INCAF 3.1' => 'CR_I31', 'INCAF 3' => 'CR_I3', 'INCAF' => 'CR_I', 'incaf' => 'CR_LOW'] as $project => $code) {
    $res = scenario('admin', 'POST', '/cohorts', adminForm($code, ['related_project' => $project]));
    check(($res['flash']['error'] ?? '') === '', "create {$project}: " . ($res['flash']['error'] ?? ''));
    check(incaf(row($res, $code)) === ['incaf_enrolled' => 10, 'incaf_b2b' => 4, 'incaf_b2c' => 6], "create {$project}: kept");
    $report[] = sprintf('crear %-10s -> INCAF 10/4/6 conservado', json_encode($project));
}
$res = scenario('admin', 'POST', '/cohorts', adminForm('CR_KOD', ['related_project' => 'KODIGO']));
check(incaf(row($res, 'CR_KOD')) === $null3, 'create KODIGO with INCAF values -> NULL');
$report[] = 'crear "KODIGO" con 10/4/6 -> NULL';
$res = scenario('admin', 'POST', '/cohorts', adminForm('CR_EMPTY', ['related_project' => '']));
check(row($res, 'CR_EMPTY') === null && str_contains((string) ($res['flash']['error'] ?? ''), 'proyecto'), 'create without project is blocked (DATA-002)');
$report[] = 'crear sin proyecto -> bloqueada (DATA-002), nada guardado';

// ─── 3. Admin edit ──────────────────────────────────────────────────────
$res = update('admin', INC31, adminForm('INC31', ['related_project' => 'KODIGO', 'incaf_enrolled' => '40', 'incaf_b2b' => '20', 'incaf_b2c' => '20']));
check(incaf(row($res, 'INC31')) === $null3, 'INCAF 3.1 -> KODIGO clears the fields');
$logs = clearLogs($res);
check(count($logs) === 1, 'one clear_incaf_fields entry');
check(json_decode($logs[0]['old_values'], true) === ['incaf_enrolled' => 40, 'incaf_b2b' => 20, 'incaf_b2c' => 20, 'related_project' => 'INCAF 3.1'], 'old_values to restore: ' . $logs[0]['old_values']);
check(json_decode($logs[0]['new_values'], true) === $null3 + ['related_project' => 'KODIGO'], 'new_values: ' . $logs[0]['new_values']);
check((int) $logs[0]['entity_id'] === INC31 && $logs[0]['entity_type'] === 'cohort' && (int) $logs[0]['user_id'] === 1, 'audit entity and user');
$report[] = 'editar INCAF 3.1 -> KODIGO -> NULL + audit_log old_values {40,20,20,"INCAF 3.1"}';

$res = update('admin', INC31, adminForm('INC31', ['incaf_enrolled' => '41', 'incaf_b2b' => '21', 'incaf_b2c' => '20']));
check(incaf(row($res, 'INC31')) === ['incaf_enrolled' => 41, 'incaf_b2b' => 21, 'incaf_b2c' => 20] && clearLogs($res) === [], 'INCAF edit keeps the values, nothing cleared');
$res = update('admin', INC31, adminForm('INC31', ['related_project' => 'incaf 3.2', 'incaf_enrolled' => '40', 'incaf_b2b' => '20', 'incaf_b2c' => '20']));
check(incaf(row($res, 'INC31')) === ['incaf_enrolled' => 40, 'incaf_b2b' => 20, 'incaf_b2c' => 20] && clearLogs($res) === [], 'INCAF 3.1 -> incaf 3.2 keeps');
$res = update('admin', INC3_NULL, adminForm('INC3', ['incaf_enrolled' => '', 'incaf_b2b' => '', 'incaf_b2c' => '']));
check(incaf(row($res, 'INC3')) === $null3 && clearLogs($res) === [], 'INCAF without data stays NULL, nothing to log');
$report[] = 'editar dentro de INCAF -> conservado, sin registro de borrado';

// The hidden fields are not sent (disabled): leftovers are cleared and logged.
$form = adminForm('KODST', ['related_project' => 'KODIGO']);
unset($form['incaf_enrolled'], $form['incaf_b2b'], $form['incaf_b2c']);
$res = update('admin', KOD_STALE, $form);
check(incaf(row($res, 'KODST')) === $null3, 'KODIGO with leftovers -> NULL on save');
check(count(clearLogs($res)) === 1 && json_decode(clearLogs($res)[0]['old_values'], true) === ['incaf_enrolled' => 30, 'incaf_b2b' => 0, 'incaf_b2c' => 30, 'related_project' => 'KODIGO'], 'leftovers logged');
$report[] = 'editar KODIGO con valores sobrantes (campos ocultos, no enviados) -> NULL + audit_log';

// ─── 4. Limited role: permissions unchanged, the rule still applies ─────
$res = update('admissions_b2b', KOD_B2B, adminForm('KODB2B', ['b2b_admissions' => '4', 'incaf_enrolled' => '99']));
check((int) row($res, 'KODB2B')['b2b_admissions'] === 4 && incaf(row($res, 'KODB2B')) === $null3, 'B2B saves its field; non-INCAF leftovers -> NULL');
check(count(clearLogs($res)) === 1, 'B2B save: clearing logged');
$res = update('admissions_b2b', INC31, adminForm('INC31', ['b2b_admissions' => '4', 'incaf_enrolled' => '99', 'related_project' => 'KODIGO']));
check((int) row($res, 'INC31')['b2b_admissions'] === 4 && row($res, 'INC31')['related_project'] === 'INCAF 3.1', 'B2B cannot change the project');
check(incaf(row($res, 'INC31')) === ['incaf_enrolled' => 40, 'incaf_b2b' => 20, 'incaf_b2c' => 20] && clearLogs($res) === [], 'B2B on INCAF cohort: INCAF values untouched (not editable by role)');
$report[] = 'admissions_b2b: sigue sin poder editar INCAF ni proyecto; sus guardados aplican la regla';

// ─── 5. Import ──────────────────────────────────────────────────────────
$csv = "name,project,start_date,end_date,meta_total\nImport Incaf,INCAF 3,2026-11-02,2027-01-29,10\nImport Kodigo,KODIGO,2026-11-02,2027-01-29,10\n";
$res = scenario('admin', 'IMPORT', '', [], $csv);
check(($res['import']['inserted'] ?? 0) === 2, 'import inserted 2: ' . json_encode($res['import']));
foreach ($res['cohorts'] as $r) {
    if (str_starts_with((string) $r['name'], 'Import ')) {
        check(incaf($r) === $null3, "import {$r['name']}: NULL (template has no INCAF columns)");
    }
}
$report[] = 'importar INCAF 3 y KODIGO -> NULL (la plantilla no trae columnas INCAF)';

// ─── 6. Forms ───────────────────────────────────────────────────────────
$create = scenario('admin', 'GET', '/cohorts/create')['body'];
$g = incafGroup($create);
check($g['hidden'] && array_keys($g['inputs']) === CohortService::INCAF_FIELDS, 'create: three fields, hidden until an INCAF project is typed');
check(str_contains($create, '/assets/js/cohort-incaf-fields.js'), 'create loads the form script');
foreach ($g['inputs'] as $id => $tag) {
    check(!str_contains($tag, 'readonly') && !str_contains($tag, 'disabled'), "create {$id}: editable for admin");
}

$editInc = scenario('admin', 'GET', '/cohorts/' . INC31 . '/edit')['body'];
$g = incafGroup($editInc);
check(!$g['hidden'] && str_contains($g['inputs']['incaf_enrolled'], 'value="40"') && str_contains($g['inputs']['incaf_b2c'], 'value="20"'), 'edit INCAF: fields visible with values');
check(str_contains($editInc, '/assets/js/cohort-incaf-fields.js'), 'edit loads the form script');
check(incafGroup(scenario('admin', 'GET', '/cohorts/' . KOD_STALE . '/edit')['body'])['hidden'], 'edit KODIGO: fields hidden');
$b2bEdit = incafGroup(scenario('admissions_b2b', 'GET', '/cohorts/' . INC31 . '/edit')['body']);
check(!$b2bEdit['hidden'] && str_contains($b2bEdit['inputs']['incaf_b2b'], 'disabled readonly'), 'edit as admissions_b2b: visible, still read-only');
$report[] = 'formularios: crear (oculto hasta escribir INCAF), editar INCAF (visible), editar KODIGO (oculto), rol B2B (solo lectura)';

// ─── 7. Detail ──────────────────────────────────────────────────────────
$base = ['Inscritos B2B', 'Inscritos B2C', 'Meta B2B', 'Meta B2C', 'Meta total'];
$d = breakdown(scenario('admin', 'GET', '/cohorts/' . INC31)['body']);
check(array_keys($d) === array_merge($base, ['INCAF Inscritos', 'INCAF B2B', 'INCAF B2C']), 'detail INCAF: ' . json_encode($d));
check([$d['INCAF Inscritos'], $d['INCAF B2B'], $d['INCAF B2C']] === ['40', '20', '20'], 'detail INCAF values');
$d = breakdown(scenario('admin', 'GET', '/cohorts/' . INC3_NULL)['body']);
check([$d['INCAF Inscritos'], $d['INCAF B2B'], $d['INCAF B2C']] === ['Sin dato', 'Sin dato', 'Sin dato'], 'detail INCAF without data: Sin dato');
$kod = scenario('admin', 'GET', '/cohorts/' . KOD_STALE)['body'];
check(array_keys(breakdown($kod)) === $base && !str_contains($kod, 'data-incaf-detail') && !str_contains($kod, 'INCAF Inscritos'), 'detail KODIGO: no INCAF block, no gap (even with leftover values)');
$report[] = 'detalle: INCAF 3.1 muestra 40/20/20, INCAF 3 sin datos muestra "Sin dato", KODIGO no renderiza nada';

echo implode("\n", $report), "\n";
echo "PASS: EDIT-001/DET-003 one INCAF rule (PHP = JS), NULL outside INCAF on create/edit/import with audit_log of cleared values, forms and detail follow the project (synthetic SQLite).\n";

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
        start_date, end_date, related_project, assigned_coach, bootcamp_type, assigned_class_schedule, incaf_enrolled, incaf_b2b, incaf_b2c)
        VALUES (?, ?, ?, 10, 5, 5, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $insert->execute([INC31, 'INC31', 'Cohorte INCAF 3.1', '2026-11-02', '2027-01-29', 'INCAF 3.1', 'Coach', 'FSJ', 'Lun 18:00', 40, 20, 20]);
    $insert->execute([KOD_STALE, 'KODST', 'Cohorte Kodigo', '2026-11-02', '2027-01-29', 'KODIGO', 'Coach', 'FSJ', 'Lun 18:00', 30, 0, 30]);
    $insert->execute([INC3_NULL, 'INC3', 'Cohorte INCAF 3', '2026-11-02', '2027-01-29', 'INCAF 3', 'Coach', 'FSJ', 'Lun 18:00', null, null, null]);
    $insert->execute([KOD_B2B, 'KODB2B', 'Cohorte Kodigo B2B', '2026-11-02', '2027-01-29', 'KODIGO', 'Coach', 'FSJ', 'Lun 18:00', 5, 5, 0]);
    $pdo->exec("INSERT INTO users (id, username, full_name, role) VALUES (1, 'probe', 'EDIT-001 probe', '{$spec['role']}')");

    $reflection = new ReflectionClass(App\Core\Database::class);
    $db = $reflection->newInstanceWithoutConstructor();
    $reflection->getProperty('pdo')->setValue($db, $pdo);
    $reflection->getProperty('instance')->setValue(null, $db);
    // Synthetic authenticated session; authentication itself is outside this test.
    (new ReflectionProperty(App\Core\Auth::class, 'booted'))->setValue(null, true);
    App\Services\CohortStatus::freezeNow('2026-10-06 02:00:00');
    $_SESSION = [
        'user' => ['id' => 1, 'username' => 'probe', 'full_name' => 'EDIT-001 probe', 'email' => '', 'role' => $spec['role']],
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
            'audit'   => $pdo->query('SELECT * FROM audit_log ORDER BY id')->fetchAll(),
            'flash'   => $_SESSION['_flash'] ?? [],
            'import'  => $import,
        ]);
    });

    ob_start();
    if ($spec['method'] === 'IMPORT') {
        $file = tempnam(sys_get_temp_dir(), 'edit001') . '.csv';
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
