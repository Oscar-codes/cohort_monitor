<?php
declare(strict_types=1);

// EDIT-004 regression: revenue split into B2B / B2C.
//  - Totals (financial_target_revenue / financial_actual_revenue) are always
//    B2B + B2C, derived on save (CohortService::revenueTotals in prepareData);
//    totals sent by POST are ignored.
//  - "Sin desglose" (total > 0, B2B and B2C NULL): the historical total is
//    kept; saving that metric needs both parts together (0 is valid).
//    Without a previous total one part is enough (the other counts as 0).
//  - Validation: up to 2 decimals, no negatives, DECIMAL(12,2) limit for each
//    part and for the sum; exceeding the target is valid.
//  - Roles: admin and finance edit the four parts; nobody edits the totals.
//  - audit_log labels "Meta ingresos B2B/B2C", "Ingreso actual B2B/B2C" (plus
//    the totals), amounts compared at 2 decimals.
//  - Create/edit forms, detail (Finanzas = stored values), Plan Maestro (real %,
//    bar capped at 100), /cohorts/finance ("Sin desglose" indicator, one rule
//    text), CSV/XLSX (new columns S-V), import, JS preview = PHP rule,
//    migration 022 (classification 47 / 24 / 39).
//  - Mutation testing: run without arguments, each mutant (a patched copy of a
//    class, loaded instead of the real one; app/ is never modified) must make
//    this test fail.
// Each HTTP scenario runs in its own PHP process through the real Router
// (method override + CSRF), controllers, services and views.
// Isolated: synthetic SQLite in memory, never loads .env or an operational database.
// Run: php tests/cohort_revenue_breakdown.php

const RESULT_MARKER = '@@EDIT004@@';
const LEG = 1;     // both models, historical totals 5000 / 1200, no breakdown ("sin desglose")
const SPLIT = 2;   // meta 1000 + 500, real 200 + NULL
const EMPTY_C = 3; // no revenue at all
const OVER = 4;    // real 150 over a meta of 100

/** Mutants: [class, exact single-line search, replacement, what it breaks]. */
const MUTANTS = [
    'a' => ['App\\Services\\CohortService',
        ': round(max(0.0, (float) $partB2b) + max(0.0, (float) $partB2c), 2);',
        ': round(max(0.0, (float) $partB2b), 2);',
        'total = solo B2B'],
    'b' => ['App\\Services\\CohortService',
        'unset($data[$total]);',
        '// totals from input kept',
        'el Service acepta el total recibido'],
    'c' => ['App\\Services\\CohortService',
        '? round(max(0.0, (float) ($row[$total] ?? 0)), 2)',
        '? 0.0',
        'no conserva el total con B2B y B2C NULL'],
    'd' => ['App\\Services\\CohortService',
        "return self::isBlankAmount(\$value) ? null : number_format((float) \$value, 2, '.', '');",
        'return self::isBlankAmount($value) ? null : (string) $value;',
        'audit sin normalizar a 2 decimales'],
    'e' => ['App\\Services\\CohortService',
        'if ($hasB2b !== $hasB2c) {',
        'if (false) {',
        'no exige ambos lados en "sin desglose" (P2)'],
];

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/vendor/autoload.php'; // PhpSpreadsheet for the XLSX export and the import
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $file = APP_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    $mutant = MUTANTS[(string) getenv('REVENUE_MUTANT')] ?? null;
    if ($mutant !== null && $mutant[0] === $class) {
        $patched = str_replace($mutant[1], $mutant[2], (string) file_get_contents($file), $count);
        if ($count !== 1) {
            fwrite(STDERR, "MUTANT NOT APPLIED: {$mutant[1]} ({$count})\n");
            exit(3);
        }
        $copy = tempnam(sys_get_temp_dir(), 'edit004m');
        file_put_contents($copy, $patched);
        require $copy;
        @unlink($copy);
        return;
    }
    require $file;
}, true, true);

use App\Services\CohortService;

final class SqlitePdo extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $query), $options);
    }
}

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

/** Synthetic database + authenticated session for $role (shared by parent and children). */
function setupDb(string $role): PDO
{
    $pdo = new SqlitePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'), 0);
    $pdo->sqliteCreateFunction('CURDATE', static fn(): string => '2026-10-05', 0);
    $pdo->sqliteCreateFunction('DATE_FORMAT', static function (?string $date, string $format): ?string {
        return $date === null ? null : date(strtr($format, ['%Y' => 'Y', '%m' => 'm', '%b' => 'M']), strtotime($date));
    }, 2);
    $pdo->sqliteCreateFunction('FIELD', static function ($needle, ...$list): int {
        $pos = array_search($needle, $list, false);
        return $pos === false ? 0 : $pos + 1;
    }, -1);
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
        category TEXT, body TEXT, created_at TEXT);
    CREATE TABLE marketing_stages (id INTEGER PRIMARY KEY, cohort_id INTEGER, stage_name TEXT, status TEXT,
        notes TEXT, updated_by INTEGER, updated_at TEXT);
    CREATE TABLE cohort_marketing_info (cohort_id INTEGER PRIMARY KEY, campaign_status TEXT NOT NULL DEFAULT 'Active',
        strategy_notes TEXT, content_notes TEXT, ads_notes TEXT, organic_notes TEXT, events_notes TEXT,
        partnerships_notes TEXT, analytics_notes TEXT, created_at TEXT, updated_at TEXT);");
    $insert = $pdo->prepare('INSERT INTO cohorts (id, cohort_code, name, total_admission_target, b2b_admission_target, b2c_admission_target,
        start_date, end_date, related_project, assigned_coach, bootcamp_type, assigned_class_schedule,
        financial_target_revenue, financial_actual_revenue,
        financial_target_revenue_b2b, financial_target_revenue_b2c, financial_actual_revenue_b2b, financial_actual_revenue_b2c)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $common = ['2026-11-02', '2027-01-29', 'KODIGO', 'Coach', 'FSJ', 'Lun 18:00'];
    $insert->execute([LEG, 'LEG', 'Cohorte ambos historica', 60, 30, 30, ...$common, 5000, 1200, null, null, null, null]);
    $insert->execute([SPLIT, 'SPLIT', 'Cohorte desglosada', 10, 10, 0, ...$common, 1500, 200, 1000, 500, 200, null]);
    $insert->execute([EMPTY_C, 'EMPTY', 'Cohorte sin revenue', 10, 10, 0, ...$common, 0, 0, null, null, null, null]);
    $insert->execute([OVER, 'OVER', 'Cohorte sobre la meta', 10, 0, 10, ...$common, 100, 150, 100, 0, 150, 0]);
    $pdo->exec("INSERT INTO users (id, username, full_name, role) VALUES (1, 'probe', 'EDIT-004 probe', '{$role}')");

    $reflection = new ReflectionClass(App\Core\Database::class);
    $db = $reflection->newInstanceWithoutConstructor();
    $reflection->getProperty('pdo')->setValue($db, $pdo);
    $reflection->getProperty('instance')->setValue(null, $db);
    // Synthetic authenticated session; authentication itself is outside this test.
    (new ReflectionProperty(App\Core\Auth::class, 'booted'))->setValue(null, true);
    App\Services\CohortStatus::freezeNow('2026-10-06 02:00:00');
    $_SESSION = [
        'user' => ['id' => 1, 'username' => 'probe', 'full_name' => 'EDIT-004 probe', 'email' => '', 'role' => $role],
        App\Core\Csrf::SESSION_KEY => 'test-csrf',
    ];

    return $pdo;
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
    $result['body'] = base64_decode($result['body']);
    if (!str_contains($path, '/export/xlsx')) {
        check(!preg_match('/(Fatal error|Warning|Notice|Deprecated):/', $result['body']), "PHP error in {$method} {$path}: " . substr($result['body'], 0, 600));
    }
    return $result;
}

/** Complete admin form (every field of CohortController::collectFormData). */
function adminForm(string $code, array $overrides = []): array
{
    return array_merge([
        'cohort_code' => $code, 'name' => 'Cohorte ' . $code, 'correlative_number' => '1',
        'total_admission_target' => '10', 'b2b_admission_target' => '5', 'b2c_admission_target' => '5',
        'b2b_admissions' => '0', 'b2c_admissions' => '0',
        'financial_target_revenue_b2b' => '', 'financial_target_revenue_b2c' => '',
        'financial_actual_revenue_b2b' => '', 'financial_actual_revenue_b2c' => '',
        'start_date' => '2026-11-02', 'end_date' => '2027-01-29',
        'related_project' => 'KODIGO', 'assigned_coach' => 'Coach', 'bootcamp_type' => 'FSJ',
        'area' => 'academic', 'assigned_class_schedule' => 'Lun 18:00',
    ], $overrides);
}

/** The four parts (target b2b, target b2c, actual b2b, actual b2c) as a form fragment. */
function parts(string $tB2b, string $tB2c, string $aB2b, string $aB2c): array
{
    return [
        'financial_target_revenue_b2b' => $tB2b, 'financial_target_revenue_b2c' => $tB2c,
        'financial_actual_revenue_b2b' => $aB2b, 'financial_actual_revenue_b2c' => $aB2c,
    ];
}

function update(string $role, int $id, array $post): array
{
    return scenario($role, 'POST', '/cohorts/' . $id, ['_method' => 'PUT', '_csrf' => 'test-csrf'] + $post);
}

function row(array $res, int|string $key): array
{
    foreach ($res['cohorts'] as $r) {
        if ((int) $r['id'] === $key || $r['cohort_code'] === $key) {
            return $r;
        }
    }
    throw new RuntimeException('FAIL: cohort ' . $key . ' not found');
}

/** Revenue columns of a row: amounts as "0.00" strings, NULL kept. */
function money(array $row): array
{
    $out = [];
    foreach (array_merge(array_keys(CohortService::REVENUE_BREAKDOWN), CohortService::REVENUE_BREAKDOWN_FIELDS) as $field) {
        $out[$field] = $row[$field] === null ? null : number_format((float) $row[$field], 2, '.', '');
    }
    return $out;
}

function expected(string $target, string $actual, ?string $tB2b, ?string $tB2c, ?string $aB2b, ?string $aB2c): array
{
    return [
        'financial_target_revenue' => $target, 'financial_actual_revenue' => $actual,
        'financial_target_revenue_b2b' => $tB2b, 'financial_target_revenue_b2c' => $tB2c,
        'financial_actual_revenue_b2b' => $aB2b, 'financial_actual_revenue_b2c' => $aB2c,
    ];
}

function flashError(array $res): string
{
    return (string) ($res['flash']['error'] ?? '');
}

/** update_cohort_partial entries: [old_values, new_values] decoded. */
function partialAudits(array $res): array
{
    $out = [];
    foreach ($res['audit'] as $a) {
        if ($a['action'] === 'update_cohort_partial') {
            $out[] = [json_decode((string) $a['old_values'], true), json_decode((string) $a['new_values'], true)];
        }
    }
    return $out;
}

/** Detail: the B2B / B2C items of the Finanzas block (field => text). */
function revenueDetail(string $body): array
{
    preg_match_all('/<div data-revenue-detail="([a-z0-9_]+)">\s*<span>[^<]*<\/span>\s*<strong>([^<]*)<\/strong>/', $body, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as [, $field, $value]) {
        $out[$field] = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
    }
    return $out;
}

/** Detail: Finanzas meter [pct, "actual de meta" text, bar width] and the breakdown items (label => value). */
function financeBlock(string $body): array
{
    check(preg_match('/Finanzas<\/h2>.*?<div class="cohort-admission-meter__top">\s*<strong>(\d+)%<\/strong>\s*<span>([^<]*)<\/span>.*?data-style-width="(\d+)%".*?<div class="cohort-admission-breakdown">(.*?)<\/section>/s', $body, $m) === 1, 'Finanzas block rendered');
    preg_match_all('/<span>([^<]+)<\/span>\s*<strong>([^<]*)<\/strong>/', $m[4], $items, PREG_SET_ORDER);
    $labels = [];
    foreach ($items as [, $label, $value]) {
        $labels[$label] = $value;
    }
    return ['pct' => (int) $m[1], 'text' => $m[2], 'bar' => (int) $m[3], 'items' => $labels];
}

/** Plan Maestro: the <tr> of a cohort. */
function masterRow(string $body, int $id): string
{
    preg_match_all('/<tr>.*?<\/tr>/s', $body, $rows);
    foreach ($rows[0] as $tr) {
        if (str_contains($tr, 'href="/cohorts/' . $id . '"')) {
            return $tr;
        }
    }
    throw new RuntimeException("FAIL: Plan Maestro row {$id} not found");
}

/** All <input> tags of a page by id. */
function inputs(string $body): array
{
    preg_match_all('/<input\b[^>]*\bid="([a-z0-9_]+)"[^>]*>/s', $body, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as [$tag, $id]) {
        $out[$id] = $tag;
    }
    return $out;
}

function csvRows(string $body): array
{
    $lines = preg_split('/\r\n|\n/', trim(preg_replace('/^\xEF\xBB\xBF/', '', $body)));
    return array_map(static fn(string $line): array => str_getcsv($line), $lines);
}

function byCode(array $rows): array
{
    $out = [];
    foreach (array_slice($rows, 1) as $r) {
        $out[$r[0]] = $r;
    }
    return $out;
}

$report = [];
$mutantRun = (string) getenv('REVENUE_MUTANT') !== '';

// ─── 1. The rule ────────────────────────────────────────────────────────
$t = static fn(array $row): array => CohortService::revenueTotals($row);
check($t(parts('1000.25', '500.10', '', '')) === ['financial_target_revenue' => 1500.35, 'financial_actual_revenue' => 0.0], 'total = B2B + B2C: ' . json_encode($t(parts('1000.25', '500.10', '', ''))));
check($t(['financial_target_revenue_b2c' => '300'])['financial_target_revenue'] === 300.0, 'one part: the other counts as 0');
check($t(['financial_target_revenue' => '5000', 'financial_target_revenue_b2b' => null])['financial_target_revenue'] === 5000.0, 'both NULL: stored total kept');
check($t(['financial_target_revenue' => '5000', 'financial_target_revenue_b2b' => '0', 'financial_target_revenue_b2c' => '0'])['financial_target_revenue'] === 0.0, 'both 0: total 0');
check($t(parts('0.1', '0.2', '', ''))['financial_target_revenue'] === 0.3, '2-decimal rounding');
check(CohortService::revenueBreakdownPending(['financial_target_revenue' => '5000'], 'financial_target_revenue'), 'pending: total > 0, parts NULL');
check(!CohortService::revenueBreakdownPending(['financial_target_revenue' => '5000', 'financial_target_revenue_b2c' => '0'], 'financial_target_revenue'), 'not pending once a part exists (0 counts)');
check(!CohortService::revenueBreakdownPending(['financial_target_revenue' => '0'], 'financial_target_revenue'), 'not pending without a total');
$report[] = 'regla: total = B2B + B2C (vacío cuenta 0), ambos NULL conserva el total, 0.1 + 0.2 = 0.30';

// ─── 2. Service: totals received are ignored ────────────────────────────
setupDb('admin');
$service = new CohortService();
$id = $service->createCohort(adminForm('SVC', ['financial_target_revenue' => '99999', 'financial_actual_revenue' => '88888']));
check(money($service->getCohortById($id)) === expected('0.00', '0.00', null, null, null, null), 'service create ignores totals: ' . json_encode(money($service->getCohortById($id))));
$service->updateCohortPartial(SPLIT, ['financial_target_revenue' => '1', 'financial_actual_revenue' => '1']);
check(money($service->getCohortById(SPLIT)) === expected('1500.00', '200.00', '1000.00', '500.00', '200.00', null), 'service partial update ignores totals');
// Without parts the stored total is kept, so a received total would overwrite a "sin desglose" one.
$service->updateCohortPartial(LEG, ['financial_target_revenue' => '1', 'financial_actual_revenue' => '1']);
check(money($service->getCohortById(LEG)) === expected('5000.00', '1200.00', null, null, null, null), 'service: received totals never replace a "sin desglose" total');
$_SESSION['user']['role'] = 'finance';
$financeFields = App\Core\Auth::getEditableCohortFields();
check($financeFields === CohortService::REVENUE_BREAKDOWN_FIELDS, 'finance edits the four parts: ' . json_encode($financeFields));
$_SESSION['user']['role'] = 'admin';
$adminFields = App\Core\Auth::getEditableCohortFields();
check(array_intersect(CohortService::REVENUE_BREAKDOWN_FIELDS, $adminFields) === CohortService::REVENUE_BREAKDOWN_FIELDS
    && !in_array('financial_target_revenue', $adminFields, true) && !in_array('financial_actual_revenue', $adminFields, true), 'admin edits the parts, never the totals');
foreach (['admissions_b2b', 'admissions_b2c', 'marketing'] as $role) {
    $_SESSION['user']['role'] = $role;
    check(array_intersect(App\Core\Auth::getEditableCohortFields(), array_merge(CohortService::REVENUE_BREAKDOWN_FIELDS, array_keys(CohortService::REVENUE_BREAKDOWN))) === [], "{$role}: no revenue fields");
}
$report[] = 'service: crear/editar con totales 99999/88888 o 1/1 -> se ignoran; permisos admin/finance = 4 campos, totales nunca editables';

// ─── 3. Create (admin, real form) ───────────────────────────────────────
$res = scenario('admin', 'POST', '/cohorts', ['_csrf' => 'test-csrf'] + adminForm('NEW', parts('1000.25', '500.10', '', '300') + ['financial_target_revenue' => '99999', 'financial_actual_revenue' => '88888']));
check(flashError($res) === '', 'create: ' . flashError($res));
check(money(row($res, 'NEW')) === expected('1500.35', '300.00', '1000.25', '500.10', null, '300.00'), 'create: totals = B2B + B2C, POST totals ignored: ' . json_encode(money(row($res, 'NEW'))));
$report[] = 'crear 1000.25 + 500.10 / vacío + 300 (POST trae 99999 / 88888) -> 1500.35 / 300.00';

// ─── 4. Finance edits a split cohort ────────────────────────────────────
$res = update('finance', SPLIT, adminForm('SPLIT', parts('1200', '500.00', '200', '') + ['financial_target_revenue' => '1']));
check(flashError($res) === '', 'finance edit: ' . flashError($res));
check(money(row($res, SPLIT)) === expected('1700.00', '200.00', '1200.00', '500.00', '200.00', null), 'finance edit: total = new B2B + kept B2C: ' . json_encode(money(row($res, SPLIT))));
$audits = partialAudits($res);
check(count($audits) === 1, 'one audit entry');
check($audits[0][0] === ['Meta ingresos' => '1500.00', 'Meta ingresos B2B' => '1000.00'] && $audits[0][1] === ['Meta ingresos' => '1700.00', 'Meta ingresos B2B' => '1200.00'],
    'audit: only what changed, new labels, 2 decimals ("500.00" = 500): ' . json_encode($audits[0]));
$report[] = 'finance edita SPLIT B2B 1000 -> 1200 -> total 1700.00; audit {Meta ingresos, Meta ingresos B2B} (B2C "500.00" = 500 no se registra)';

// ─── 5. "Sin desglose" (P2) ─────────────────────────────────────────────
$res = update('finance', LEG, adminForm('LEG', parts('3000', '', '', '')));
check(flashError($res) === 'Meta ingresos no tiene desglose (total histórico $5,000.00): completa Meta ingresos B2B y Meta ingresos B2C juntos; 0 es válido.', 'P2 one part rejected: ' . flashError($res));
check(money(row($res, LEG)) === expected('5000.00', '1200.00', null, null, null, null) && partialAudits($res) === [], 'P2: nothing saved, nothing logged');
$res = update('finance', LEG, adminForm('LEG', parts('', '', '', '900')));
check(str_starts_with(flashError($res), 'Ingreso actual no tiene desglose (total histórico $1,200.00)'), 'P2 also for Ingreso actual: ' . flashError($res));
$res = update('finance', LEG, adminForm('LEG', parts('3000', '0', '', '')));
check(flashError($res) === '', 'P2 both parts: ' . flashError($res));
check(money(row($res, LEG)) === expected('3000.00', '1200.00', '3000.00', '0.00', null, null), 'P2 both parts saved, Ingreso still sin desglose: ' . json_encode(money(row($res, LEG))));
check(partialAudits($res)[0] === [['Meta ingresos' => '5000.00', 'Meta ingresos B2B' => null, 'Meta ingresos B2C' => null], ['Meta ingresos' => '3000.00', 'Meta ingresos B2B' => '3000.00', 'Meta ingresos B2C' => '0.00']], 'P2 audit: ' . json_encode(partialAudits($res)));
$res = update('finance', EMPTY_C, adminForm('EMPTY', parts('250', '', '', '')));
check(money(row($res, EMPTY_C)) === expected('250.00', '0.00', '250.00', null, null, null), 'no previous total: one part is enough');
$report[] = 'sin desglose (5000): solo B2B -> error claro, nada guardado; B2B 3000 + B2C 0 -> 3000.00; sin total previo basta un lado';

// ─── 6. Historical total kept / clearing ────────────────────────────────
$res = update('admin', LEG, adminForm('LEG', ['name' => 'Renombrada', 'b2b_admission_target' => '30', 'b2c_admission_target' => '30', 'total_admission_target' => '60']));
check(flashError($res) === '' && row($res, LEG)['name'] === 'Renombrada', 'admin edit LEG: ' . flashError($res));
check(money(row($res, LEG)) === expected('5000.00', '1200.00', null, null, null, null), 'admin edit without revenue: historical totals kept: ' . json_encode(money(row($res, LEG))));
check(partialAudits($res) === [] || !array_intersect_key(partialAudits($res)[0][0], CohortService::REVENUE_LABELS), 'no revenue audit entry');
$res = update('admin', SPLIT, adminForm('SPLIT', ['b2b_admission_target' => '10', 'b2c_admission_target' => '0']));
check(money(row($res, SPLIT)) === expected('0.00', '0.00', null, null, null, null), 'clearing every part of a split cohort -> totals 0');
$report[] = 'admin cambia el nombre de LEG -> 5000.00 / 1200.00 se conservan; vaciar las partes de SPLIT -> 0.00';

// ─── 7. Validation ──────────────────────────────────────────────────────
foreach ([
    ['-1', 'Meta ingresos B2B debe ser un monto positivo con hasta 2 decimales.'],
    ['10.123', 'Meta ingresos B2B debe ser un monto positivo con hasta 2 decimales.'],
    ['10000000000', 'Meta ingresos B2B no puede superar $9,999,999,999.99.'],
] as [$value, $message]) {
    $res = update('finance', EMPTY_C, adminForm('EMPTY', parts($value, '0', '', '')));
    check(flashError($res) === $message, "{$value}: " . flashError($res));
    check(money(row($res, EMPTY_C)) === expected('0.00', '0.00', null, null, null, null), "{$value}: nothing saved");
}
$res = update('finance', EMPTY_C, adminForm('EMPTY', parts('6000000000', '5000000000', '', '')));
check(flashError($res) === 'Meta ingresos (B2B + B2C) no puede superar $9,999,999,999.99.', 'sum limit: ' . flashError($res));
$res = update('finance', EMPTY_C, adminForm('EMPTY', parts('1,5', '', '', '')));
check(money(row($res, EMPTY_C)) === expected('1.50', '0.00', '1.50', null, null, null), 'decimal comma accepted');
$res = update('finance', OVER, adminForm('OVER', parts('100', '0', '500', '0')));
check(flashError($res) === '' && money(row($res, OVER))['financial_actual_revenue'] === '500.00', 'exceeding the target is valid');
$report[] = 'validación: -1, 10.123, 10000000000 y suma > límite -> error; "1,5" -> 1.50; real 500 > meta 100 se acepta';

// ─── 8. Roles ───────────────────────────────────────────────────────────
$res = update('admissions_b2b', LEG, adminForm('LEG', parts('1', '1', '1', '1') + ['b2b_admissions' => '4']));
check((int) row($res, LEG)['b2b_admissions'] === 4 && money(row($res, LEG)) === expected('5000.00', '1200.00', null, null, null, null), 'admissions_b2b: revenue untouched');
$res = update('finance', EMPTY_C, ['financial_target_revenue' => '9999', 'financial_actual_revenue' => '9999']);
check(money(row($res, EMPTY_C)) === expected('0.00', '0.00', null, null, null, null), 'finance cannot write the totals');
$report[] = 'roles: admissions_b2b no toca ingresos; finance enviando solo totales -> sin efecto';

// ─── 9. Detail ──────────────────────────────────────────────────────────
$d = scenario('admin', 'GET', '/cohorts/' . SPLIT)['body'];
check(revenueDetail($d) === ['financial_target_revenue_b2b' => '$1,000.00', 'financial_target_revenue_b2c' => '$500.00', 'financial_actual_revenue_b2b' => '$200.00', 'financial_actual_revenue_b2c' => 'Sin dato'], 'detail SPLIT parts: ' . json_encode(revenueDetail($d)));
$f = financeBlock($d);
check($f['text'] === '$200.00 de $1,500.00' && $f['items']['Meta ingresos'] === '$1,500.00' && $f['items']['Ingresos actuales'] === '$200.00' && $f['pct'] === 13, 'detail SPLIT Finanzas = stored totals: ' . json_encode($f));
$amount = static fn(string $text): float => (float) str_replace(['$', ','], '', $text);
check($amount($f['items']['Meta ingresos']) === $amount($f['items']['Meta ingresos B2B']) + $amount($f['items']['Meta ingresos B2C']), 'detail: Meta ingresos shown = B2B + B2C shown');
$d = scenario('admin', 'GET', '/cohorts/' . LEG)['body'];
check(revenueDetail($d) === array_fill_keys(CohortService::REVENUE_BREAKDOWN_FIELDS, 'Sin desglose') && financeBlock($d)['text'] === '$1,200.00 de $5,000.00', 'detail LEG: Sin desglose + historical totals');
$f = financeBlock(scenario('admin', 'GET', '/cohorts/' . OVER)['body']);
check($f['pct'] === 150 && $f['bar'] === 100 && $f['items']['Cumplimiento'] === '150%', 'detail OVER: real % 150, bar capped at 100: ' . json_encode($f));
$report[] = 'detalle: SPLIT $1,000.00 / $500.00 / $200.00 / Sin dato y Finanzas $200.00 de $1,500.00; LEG "Sin desglose"; OVER 150 % con barra 100 %';

// ─── 10. Plan Maestro ───────────────────────────────────────────────────
$master = scenario('admin', 'GET', '/cohorts/master')['body'];
$over = masterRow($master, OVER);
check(preg_match('/\$150\.00 \/ \$100\.00<\/span>\s*<span>150%<\/span>\s*<\/div>\s*<div class="dashboard-mini-progress"><span data-style-width="100%">/', $over) === 1, 'Plan Maestro OVER: 150 %, bar 100 %');
check(str_contains(masterRow($master, LEG), 'data-revenue-pending') && !str_contains(masterRow($master, SPLIT), 'data-revenue-pending'), 'Plan Maestro: "Sin desglose" only on LEG');
$report[] = 'Plan Maestro: OVER 150 % con barra 100 %; pastilla "Sin desglose" solo en LEG';

// ─── 11. /cohorts/finance ───────────────────────────────────────────────
$fin = scenario('finance', 'GET', '/cohorts/finance?year=2026')['body'];
check(str_contains($fin, '<span data-revenue-pending="target">Meta $5,000.00 en 1 cohorte</span>') && str_contains($fin, '<span data-revenue-pending="actual">Ingreso $1,200.00 en 1 cohorte</span>'), 'finance: Sin desglose indicator');
check(substr_count($fin, 'data-revenue-rules') === 1 && str_contains($fin, 'Para INCAF se alinea con el compromiso presupuestario.') && !str_contains($fin, 'Reglas de ingreso de revenue por fuente'), 'finance: unified rule text');
check(str_contains($fin, '<strong>$6,600.00</strong>'), 'finance: Meta card still sums the stored totals (5000 + 1500 + 0 + 100)');
check(preg_match('/en 1 cohorte\. Totales históricos/', preg_replace('/\s+/', ' ', strip_tags($fin))) === 1, 'finance: ". " between the counts and the explanation');
// The indicator follows the same filters as the totals (search + year): in and out of the filtered set.
foreach (['LEG' => ['$5,000.00', true], 'SPLIT' => ['$1,500.00', false]] as $search => [$metaCard, $pending]) {
    $page = scenario('finance', 'GET', '/cohorts/finance?search=' . $search . '&year=2026')['body'];
    check(str_contains($page, '<strong>' . $metaCard . '</strong>'), "finance search={$search}: Meta card {$metaCard}");
    check(str_contains($page, '<span data-revenue-pending="target">Meta $5,000.00 en 1 cohorte</span>') === $pending
        && str_contains($page, 'data-revenue-pending-summary') === $pending, "finance search={$search}: indicator " . ($pending ? 'shown' : 'hidden'));
}
$report[] = 'finanzas: "Sin desglose: Meta $5,000.00 en 1 cohorte · Ingreso $1,200.00 en 1 cohorte. Totales históricos…", regla unificada, total meta $6,600.00';
$report[] = 'finanzas con Búsqueda + Año 2026: search=LEG -> meta $5,000.00 y aviso; search=SPLIT -> meta $1,500.00 sin aviso';

// ─── 12. Forms ──────────────────────────────────────────────────────────
$create = scenario('admin', 'GET', '/cohorts/create')['body'];
$in = inputs($create);
foreach (CohortService::REVENUE_BREAKDOWN_FIELDS as $field) {
    check(str_contains($in[$field] ?? '', 'name="' . $field . '"'), "create: {$field} input");
}
foreach (array_keys(CohortService::REVENUE_BREAKDOWN) as $total) {
    check(str_contains($in[$total] ?? '', 'readonly') && !str_contains($in[$total], 'name='), "create: {$total} read-only without name");
}
check(substr_count($create, 'data-revenue-rules') === 1 && str_contains($create, '/assets/js/cohort-revenue-totals.js'), 'create: rule text + preview script');

$edit = scenario('finance', 'GET', '/cohorts/' . LEG . '/edit')['body'];
$in = inputs($edit);
foreach (CohortService::REVENUE_BREAKDOWN_FIELDS as $field) {
    check(!str_contains($in[$field], 'disabled') && str_contains($in[$field], 'placeholder="Sin desglose"'), "edit LEG finance: {$field} editable");
}
check(str_contains($in['financial_target_revenue'], 'data-legacy-total="5000.00"') && !str_contains($in['financial_target_revenue'], 'name='), 'edit LEG: total read-only with historical value');
check(str_contains($edit, 'data-revenue-pending="target"') && str_contains($edit, 'data-revenue-pending="actual"') && substr_count($edit, 'data-revenue-rules') === 1, 'edit LEG: Sin desglose pills + rule text');
check(!str_contains(scenario('finance', 'GET', '/cohorts/' . SPLIT . '/edit')['body'], 'data-revenue-pending'), 'edit SPLIT: no pill');
$in = inputs(scenario('admissions_b2b', 'GET', '/cohorts/' . LEG . '/edit')['body']);
foreach (CohortService::REVENUE_BREAKDOWN_FIELDS as $field) {
    check(str_contains($in[$field], 'disabled readonly'), "edit as admissions_b2b: {$field} read-only");
}
$report[] = 'formularios: 4 campos con name, totales de solo lectura sin name, regla unificada; LEG muestra "Sin desglose" y 5000.00; admissions_b2b solo lectura';

// ─── 13. Exports (new columns at the end, S-V) ──────────────────────────
$csv = csvRows(scenario('admin', 'GET', '/cohorts/master/export/csv')['body']);
$newHeaders = ['Revenue Meta B2B', 'Revenue Meta B2C', 'Revenue Actual B2B', 'Revenue Actual B2C'];
check(count($csv[0]) === 22 && array_slice($csv[0], 13, 2) === ['Revenue Meta', 'Revenue Actual'] && array_slice($csv[0], 18) === $newHeaders, 'CSV header: ' . json_encode($csv[0]));
$rows = byCode($csv);
check(array_slice($rows['SPLIT'], 13, 2) === ['1500', '200'] && array_slice($rows['SPLIT'], 18) === ['1000', '500', '200', ''], 'CSV SPLIT: ' . json_encode($rows['SPLIT']));
check(array_slice($rows['LEG'], 18) === ['', '', '', ''], 'CSV LEG: empty parts');
$file = tempnam(sys_get_temp_dir(), 'edit004') . '.xlsx';
file_put_contents($file, scenario('admin', 'GET', '/cohorts/master/export/xlsx')['body']);
$sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file)->getActiveSheet();
@unlink($file);
check([$sheet->getCell('N1')->getValue(), $sheet->getCell('O1')->getValue()] === ['Revenue Meta', 'Revenue Actual'], 'XLSX N/O unchanged');
check([$sheet->getCell('S1')->getValue(), $sheet->getCell('T1')->getValue(), $sheet->getCell('U1')->getValue(), $sheet->getCell('V1')->getValue()] === $newHeaders, 'XLSX S-V headers');
$xlsx = byCode($sheet->toArray(null, false, false));
check(array_map('floatval', array_slice($xlsx['SPLIT'], 18, 3)) === [1000.0, 500.0, 200.0] && (string) $xlsx['SPLIT'][21] === '', 'XLSX SPLIT parts: ' . json_encode(array_slice($xlsx['SPLIT'], 18)));
check((float) $xlsx['SPLIT'][13] === 1500.0 && (float) $xlsx['SPLIT'][14] === 200.0, 'XLSX SPLIT totals in N/O');
$report[] = 'exportar: CSV y XLSX conservan N/O (Revenue Meta/Actual) y agregan S-V; vacío = sin dato';

// ─── 14. Import ─────────────────────────────────────────────────────────
$res = scenario('admin', 'IMPORT', '', [], "name,project,start_date,end_date,meta_total\nImport Uno,KODIGO,2026-11-02,2027-01-29,10\n");
check(($res['import']['inserted'] ?? 0) === 1, 'import inserted 1: ' . json_encode($res['import']));
foreach ($res['cohorts'] as $r) {
    if ($r['name'] === 'Import Uno') {
        check(money($r) === expected('0.00', '0.00', null, null, null, null), 'import: totals 0, parts NULL');
    }
}
$report[] = 'importar: totales 0.00, partes NULL (la plantilla no trae ingresos)';

// ─── 15. Form preview script = PHP rule ─────────────────────────────────
$node = trim((string) shell_exec('node --version 2>&1'));
if (str_starts_with($node, 'v')) {
    $cases = [[['1000.25', '500.10'], '0.00'], [['', ''], '5000.00'], [['', '300'], '0.00'], [['0', '0'], '5000.00'], [['0.1', '0.2'], '0.00'], [['99.99', '0.01'], '0.00']];
    $stub = <<<'JS'
const fs = require('fs');
const cases = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
const out = [];
for (const [values, legacy] of cases) {
  let ready;
  const parts = values.map(value => ({ value, addEventListener() {} }));
  const output = { value: '', getAttribute: a => (a === 'data-revenue-total' ? 'target' : a === 'data-legacy-total' ? legacy : null) };
  global.document = {
    querySelectorAll: sel => (sel === '[data-revenue-total]' ? [output] : sel === '[data-revenue-part="target"]' ? parts : []),
    addEventListener: (ev, fn) => { if (ev === 'DOMContentLoaded') ready = fn; },
  };
  delete require.cache[require.resolve(process.argv[2])];
  require(process.argv[2]); ready();
  out.push(output.value);
}
console.log(JSON.stringify(out));
JS;
    $probe = tempnam(sys_get_temp_dir(), 'edit004js');
    $casesFile = tempnam(sys_get_temp_dir(), 'edit004cases');
    file_put_contents($probe, $stub);
    file_put_contents($casesFile, json_encode($cases));
    $jsOut = json_decode(trim((string) shell_exec('node ' . escapeshellarg($probe) . ' ' . escapeshellarg(APP_ROOT . '/public/assets/js/cohort-revenue-totals.js') . ' ' . escapeshellarg($casesFile) . ' 2>&1')), true);
    @unlink($probe);
    @unlink($casesFile);
    $phpOut = array_map(static function (array $case): string {
        [[$b2b, $b2c], $legacy] = $case;
        return number_format(CohortService::revenueTotals(['financial_target_revenue' => $legacy] + parts($b2b, $b2c, '', ''))['financial_target_revenue'], 2, '.', '');
    }, $cases);
    check($jsOut === $phpOut, 'JS preview = PHP rule: ' . json_encode($jsOut) . ' vs ' . json_encode($phpOut));
    $report[] = 'vista previa JS = regla PHP en ' . count($cases) . ' casos (node ' . $node . ')';
}

// ─── 16. Migration 022 ──────────────────────────────────────────────────
$sql = (string) file_get_contents(APP_ROOT . '/database/migrations/022_add_revenue_breakdown_b2b_b2c.sql');
foreach (CohortService::REVENUE_BREAKDOWN_FIELDS as $field) {
    check(preg_match('/ADD COLUMN ' . $field . ' DECIMAL\(12,2\) NULL DEFAULT NULL/', $sql) === 1, "022 adds {$field} DECIMAL(12,2) NULL");
}
check(!str_contains(preg_replace('/^--.*$/m', '', $sql), 'b2c_admission_target'), '022 classification does not use b2c_admission_target');
$statements = array_values(array_filter(array_map('trim', explode(';', preg_replace('/^--.*$/m', '', $sql))), static fn(string $s): bool => $s !== '' && !str_starts_with($s, 'ALTER TABLE')));
$mig = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$mig->exec('CREATE TABLE cohorts (id INTEGER PRIMARY KEY, kind TEXT, total_admission_target INTEGER, b2b_admission_target INTEGER, b2c_admission_target INTEGER,
    financial_target_revenue NUMERIC NOT NULL DEFAULT 0, financial_actual_revenue NUMERIC NOT NULL DEFAULT 0,
    financial_target_revenue_b2b NUMERIC, financial_target_revenue_b2c NUMERIC, financial_actual_revenue_b2b NUMERIC, financial_actual_revenue_b2c NUMERIC)');
$ins = $mig->prepare('INSERT INTO cohorts (kind, total_admission_target, b2b_admission_target, b2c_admission_target, financial_target_revenue, financial_actual_revenue) VALUES (?, ?, ?, ?, ?, ?)');
// [kind, count, with meta, with actual]; the real data: 47 / 24 / 39 / 185 = 295.
foreach ([['b2b', 47, 35, 11], ['b2c', 24, 12, 5], ['both', 39, 35, 6], ['none', 185, 0, 0]] as [$kind, $count, $withMeta, $withActual]) {
    for ($i = 0; $i < $count; $i++) {
        [$total, $b2b, $b2c] = match ($kind) {
            // b2b > total (seen in the data) is still "solo B2B"; b2c_admission_target is ignored.
            'b2b'  => $i === 0 ? [15, 16, 5] : [20, 20, 0],
            'b2c'  => $i === 0 ? [30, 0, 0] : [30, 0, 30],
            'both' => $i === 0 ? [60, 30, 0] : [60, 30, 30],
            'none' => [0, 0, 0],
        };
        $ins->execute([$kind, $total, $b2b, $b2c, $i < $withMeta ? 1000 + $i : 0, $i < $withActual ? 500 + $i : 0]);
    }
}
$selects = [];
$runMigration = static function () use ($mig, $statements, &$selects): int {
    $selects = [];
    $changed = 0;
    foreach ($statements as $statement) {
        if (str_starts_with($statement, 'SELECT')) {
            $selects[] = $mig->query($statement)->fetch();
        } else {
            $changed += $mig->exec($statement);
        }
    }
    return $changed;
};
$changed = $runMigration();
check(array_map('intval', $selects[0]) === ['solo_b2b' => 47, 'solo_b2c' => 24, 'ambos' => 39], '022 pre-check: ' . json_encode($selects[0]));
check($changed === 71, '022 updates 47 + 24 rows: ' . $changed);
check((int) $selects[1]['descuadres_meta'] === 0 && (int) $selects[2]['descuadres_ingreso'] === 0, '022 post-check: no mismatch');
check(array_map('intval', $selects[3]) === ['sin_desglose_meta' => 35, 'sin_desglose_ingreso' => 6], '022 pending: ' . json_encode($selects[3]));
$byKind = static fn(string $kind): array => $mig->query("SELECT * FROM cohorts WHERE kind = '{$kind}' ORDER BY id")->fetchAll();
foreach ($byKind('b2b') as $r) {
    check((float) $r['financial_target_revenue_b2b'] === (float) $r['financial_target_revenue'] && (float) $r['financial_target_revenue_b2c'] === 0.0
        && (float) $r['financial_actual_revenue_b2b'] === (float) $r['financial_actual_revenue'] && (float) $r['financial_actual_revenue_b2c'] === 0.0, '022 solo B2B row ' . $r['id']);
}
foreach ($byKind('b2c') as $r) {
    check((float) $r['financial_target_revenue_b2c'] === (float) $r['financial_target_revenue'] && (float) $r['financial_target_revenue_b2b'] === 0.0
        && (float) $r['financial_actual_revenue_b2c'] === (float) $r['financial_actual_revenue'] && (float) $r['financial_actual_revenue_b2b'] === 0.0, '022 solo B2C row ' . $r['id']);
}
foreach (array_merge($byKind('both'), $byKind('none')) as $r) {
    check($r['financial_target_revenue_b2b'] === null && $r['financial_target_revenue_b2c'] === null && $r['financial_actual_revenue_b2b'] === null && $r['financial_actual_revenue_b2c'] === null, '022 untouched row ' . $r['id']);
}
check($runMigration() === 0, '022 re-run changes nothing');
$report[] = 'migración 022: verificación previa 47 / 24 / 39, 71 filas actualizadas, 0 descuadres, sin desglose 35 meta / 6 ingreso, re-ejecutable';

// ─── 17. Mutations ──────────────────────────────────────────────────────
if (!$mutantRun) {
    foreach (MUTANTS as $name => [$class, , , $description]) {
        putenv("REVENUE_MUTANT={$name}");
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1');
        putenv('REVENUE_MUTANT');
        check(!str_contains($output, 'MUTANT NOT APPLIED'), "mutant {$name} not applied: " . substr($output, -300));
        check(!str_contains($output, 'PASS: EDIT-004') && preg_match('/FAIL: ([^\r\n]*)/', $output, $failure) === 1, "mutant {$name} ({$description}) survived: " . substr($output, -500));
        $failed = preg_replace('/ in [A-Za-z]:[\\\\\/].*$|: [\[{].*$/', '', $failure[1]);
        $report[] = sprintf('mutación (%s) %s -> el test falla: "%s"', $name, $description, $failed);
    }
}

echo implode("\n", $report), "\n";
echo "PASS: EDIT-004 revenue B2B / B2C — totals always B2B + B2C (POST totals ignored), \"sin desglose\" kept until both parts are saved, validation, roles, audit, forms, detail, Plan Maestro, Finanzas, CSV/XLSX, import, JS = PHP, migration 022" . ($mutantRun ? '' : ', ' . count(MUTANTS) . ' mutants killed') . " (synthetic SQLite).\n";

// ═════════════════════════════════════════════════════════════════════════
//  Child process
// ═════════════════════════════════════════════════════════════════════════
function runScenario(array $spec): void
{
    $pdo = setupDb($spec['role']);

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
            'body'    => base64_encode($body), // the XLSX export is binary
            'cohorts' => $pdo->query('SELECT * FROM cohorts ORDER BY id')->fetchAll(),
            'audit'   => $pdo->query('SELECT * FROM audit_log ORDER BY id')->fetchAll(),
            'flash'   => $_SESSION['_flash'] ?? [],
            'import'  => $import,
        ]);
    });

    ob_start();
    if ($spec['method'] === 'IMPORT') {
        $file = tempnam(sys_get_temp_dir(), 'edit004') . '.csv';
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
    parse_str((string) parse_url($spec['path'], PHP_URL_QUERY), $_GET);
    $_POST = $spec['post'];
    $_REQUEST = $_GET + $_POST;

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
