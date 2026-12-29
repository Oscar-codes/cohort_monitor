<?php
declare(strict_types=1);

// DASH-001 / DASH-002 / COH-001 / PM-001 / PM-002 regression: where the global
// actions live; COH-002 / PM-004 / DASH-010 / DASH-011: order of the blocks and
// name of the first column of the matrix.
//  - Top bar (every view, every role): search field with its submit button inside,
//    no compact-mode button, no "Nueva cohorte", role shown once under the name.
//  - Dashboard banner without the role; "Acciones rápidas" keeps "Nueva cohorte".
//  - Cohortes: "Nueva cohorte" only in the filter block (admin only).
//  - Plan Maestro: banner with "Ver finanzas" only; CSV / XLSX in the filter block
//    and exporting exactly the rows on screen for every filter.
//  - "Restablecer" clears every filter, reloads cards and matrix and removes chips.
//  - Cohortes: banner, cards, filters, list; the cards follow the active filters.
//  - "Cohort" is the first column (cohort_code) in the matrix, CSV and XLSX, with no
//    repeated header.
//  - Dashboard: no "Cohortes recientes"; "Alertas recientes" between the KPI cards
//    and "Acciones rápidas", with a one-line message when there are none.
//  - Mutation testing: each mutant is a patched COPY of app/, routes/ and the public
//    CSS/JS in a temp folder; the same checks run against it and must fail.
// Pages run in child PHP processes through the real Router, controllers and views.
// Isolated: synthetic SQLite in memory, never loads .env or an operational database.
// Run: php tests/ui_header_actions.php

const TODAY = '2026-10-05';
const RESULT_MARKER = '@@UIHEADER@@';
const PARALLEL = 8;
const REPO = __DIR__ . '/..';
const PROJECT = 'Diseño & Código';
const ROLES = [
    'admin'          => 'Admin',
    'admissions_b2b' => 'Admisiones B2B',
    'admissions_b2c' => 'Admisiones B2C',
    'finance'        => 'Finanzas',
    'marketing'      => 'Marketing',
];
/** Views per role (all of them render the top bar). */
const VIEWS = [
    'admin'          => ['/', '/cohorts', '/cohorts/master', '/cohorts/finance', '/cohorts/create', '/cohorts/import', '/cohorts/1',
                         '/cohorts/1/edit', '/alerts', '/coaches', '/reports', '/users', '/users/create', '/admin/audit-log', '/account'],
    'admissions_b2b' => ['/cohorts', '/cohorts/1', '/alerts', '/coaches', '/reports', '/account'],
    'admissions_b2c' => ['/cohorts', '/account'],
    'finance'        => ['/cohorts/master', '/cohorts/finance', '/account'],
    'marketing'      => ['/cohorts/master', '/reports', '/account'],
];
/** Mutants run the same checks on the views they can affect and one filter set, to stay fast. */
const MUTANT_VIEWS = [
    'admin'          => ['/', '/cohorts', '/cohorts/create', '/cohorts/master'],
    'admissions_b2b' => ['/cohorts'],
    'admissions_b2c' => ['/cohorts'],
    'finance'        => ['/cohorts/master'],
    'marketing'      => ['/cohorts/master'],
];
const SEARCH_ROLES = ['admin', 'admissions_b2b', 'admissions_b2c'];

/** Each filter alone, then combined (closed_year and upcoming_days exclude each other). */
const FILTERS = [
    'search'          => ['search' => 'Laura'],
    'bootcamp_type'   => ['bootcamp_type' => 'Data'],
    'related_project' => ['related_project' => PROJECT],
    'start_date'      => ['start_date' => '2026-09-01'],
    'end_date'        => ['end_date' => '2026-06-30'],
    'business_model'  => ['business_model' => 'b2b'],
    'cohort_status'   => ['cohort_status' => 'completed'],
    'closed_year'     => ['closed_year' => '2026'],
    'upcoming_days'   => ['upcoming_days' => '30'],
    'todos + cerradas' => ['search' => 'Laura', 'bootcamp_type' => 'Data', 'related_project' => PROJECT, 'start_date' => '2026-01-01',
                           'end_date' => '2026-12-31', 'business_model' => 'b2b', 'cohort_status' => 'completed', 'closed_year' => '2026'],
    'todos + próximas' => ['search' => 'Laura', 'bootcamp_type' => 'Data', 'related_project' => PROJECT, 'start_date' => '2026-01-01',
                           'end_date' => '2026-12-31', 'business_model' => 'b2b', 'cohort_status' => 'not_started', 'upcoming_days' => '30'],
];

/** First row of both exports; positions must not move (EDIT-004). */
const EXPORT_HEADERS = ['Cohort', 'Cohorte', 'Bootcamp name', 'Proyecto', 'Coach', 'Dias', 'Horario',
    'Meta Total', 'Meta B2B', 'Meta B2C', 'Actual B2B', 'Actual B2C', 'Actual Total',
    'Revenue Meta', 'Revenue Actual', 'Estado', 'Inicio', 'Fin',
    'Revenue Meta B2B', 'Revenue Meta B2C', 'Revenue Actual B2B', 'Revenue Actual B2C'];

const HEADER = 'app/Views/partials/header.php';
const INDEX = 'app/Views/cohorts/index.php';
const MASTER = 'app/Views/cohorts/master.php';
const DASHBOARD = 'app/Views/dashboard/index.php';
const CONTROLLER = 'app/Controllers/CohortController.php';
const NEW_BUTTON = '<a href="/cohorts/create" class="btn btn-primary">Nueva cohorte</a>';

/** Mutants: [file, exact search (once; a list moves a block), replacement, what it breaks, expected failing check]. */
const MUTANTS = [
    'a' => [HEADER, '<div class="header-right">', '<div class="header-right">' . NEW_BUTTON,
        'repone «Nueva cohorte» en la barra', 'DASH-002'],
    'b' => [HEADER, '<div class="header-right">', '<div class="header-right"><button type="button" class="header-icon-btn" id="densityToggle"></button>',
        'repone el botón de modo compacto', 'DASH-001 modo compacto'],
    'c' => ['app/Views/layouts/main.php', '</head>', '<script src="/assets/js/density-init.js"></script></head>',
        'vuelve a cargar density-init.js', 'DASH-001 modo compacto'],
    'd' => [HEADER, '<div class="dropdown">', '<span class="badge"><?= e($label) ?></span><div class="dropdown">',
        'repone el badge de rol junto al nombre', 'DASH-001 rol en la barra'],
    'e' => ['app/Views/dashboard/index.php', '<div class="dashboard-hero__meta">', '<div class="dashboard-hero__meta"><span>Admin</span>',
        'repone el rol en el banner del Dashboard', 'DASH-001 rol en el banner'],
    'f' => [HEADER, "<?php if (Auth::canAccess('cohorts')): ?>\n            <button", "<?php if (true): ?>\n            <button",
        'muestra la lupa móvil sin permiso de Cohortes', 'DASH-001 búsqueda por permiso'],
    'g' => [HEADER, "            <button type=\"submit\" class=\"btn btn-sm btn-primary header-search__btn\">\n                <i class=\"bi bi-search me-1\" aria-hidden=\"true\"></i>Buscar\n            </button>\n        </form>\n        <?php endif; ?>\n\n        <div class=\"header-right\">",
        "        </form>\n            <button type=\"submit\" class=\"btn btn-sm btn-primary header-search__btn\">\n                <i class=\"bi bi-search me-1\" aria-hidden=\"true\"></i>Buscar\n            </button>\n        <?php endif; ?>\n\n        <div class=\"header-right\">",
        'saca el botón Buscar del formulario', 'DASH-001 botón integrado'],
    'h' => ['public/assets/css/app.css', '.header-search:focus-within {', '.header-search:hover {',
        'quita el foco visible de la búsqueda', 'DASH-001 foco visible'],
    'i' => ['public/assets/css/app.css', '    .btn-user .user-meta {', "    .btn-user .user-meta {\n        display: none;",
        'oculta nombre y rol al lector de pantalla en móvil', 'DASH-001 nombre accesible'],
    'j' => [INDEX, '<div class="cohorts-hero__actions">', '<div class="cohorts-hero__actions">' . NEW_BUTTON,
        'devuelve «Nueva cohorte» al banner de Cohortes', 'COH-001'],
    'k' => [INDEX, "    </div>\n</section>\n\n<!-- ── Summary cards", "    </div>\n</div>\n\n<!-- ── Summary cards",
        'vuelve a cruzar los cierres de Cohortes', 'cierres de etiquetas'],
    'l' => [MASTER, '<div class="cohorts-hero__actions">', '<div class="cohorts-hero__actions"><a href="/cohorts" class="btn">Vista Cohortes</a>',
        'repone «Vista Cohortes» en el banner del Plan Maestro', 'PM-001 banner'],
    'm' => [MASTER, '/cohorts/master/export/csv<?= htmlspecialchars($querySuffix) ?>', '/cohorts/master/export/csv',
        'CSV ignora los filtros activos', 'PM-001 CSV'],
    'n' => [MASTER, '/cohorts/master/export/xlsx<?= htmlspecialchars($querySuffix) ?>', '/cohorts/master/export/xlsx',
        'XLSX ignora los filtros activos', 'PM-001 XLSX'],
    'o' => [MASTER, '<a href="/cohorts/master" class="btn btn-outline-secondary">Restablecer</a>', '',
        'elimina «Restablecer» del Plan Maestro', 'PM-002 Restablecer'],
    'p' => [MASTER, '<a href="/cohorts/master" class="btn btn-outline-secondary">Restablecer</a>',
        '<a href="/cohorts/master<?= isset($activeFilters[\'closed_year\']) ? \'?closed_year=\' . $activeFilters[\'closed_year\'] : \'\' ?>" class="btn btn-outline-secondary">Restablecer</a>',
        '«Restablecer» conserva un filtro oculto', 'PM-002 limpia'],
    'q' => ['public/assets/css/app.css', "#main-content {\n    min-width: 0;", "#main-content {\n    min-width: auto;",
        'la matriz vuelve a ensanchar la página', 'PM-001 ancho'],
    'r' => [INDEX, ['<div class="row g-3 mb-4">', '<!-- ── Filtros ─', '<div id="view-list">'],
        ['<?php ob_start(); ?><div class="row g-3 mb-4">', '<?php $cards = ob_get_clean(); ?><!-- ── Filtros ─', '<?= $cards ?><div id="view-list">'],
        'devuelve las tarjetas debajo de los filtros', 'COH-002 orden'],
    's' => [INDEX, "\$statusCounts    = array_map('count', \$grouped);", "\$statusCounts    = array_fill_keys(array_keys(\$grouped), 1);",
        'las tarjetas ignoran los filtros activos', 'COH-002 tarjetas'],
    't' => [MASTER, '<th>Cohort</th>', '<th>Codigo</th>',
        'la matriz vuelve a decir «Codigo»', 'PM-004 matriz'],
    'u' => [CONTROLLER, "fputcsv(\$output, [\n            // PM-004: 'Cohort' = cohort_code (first column of the matrix); 'Cohorte' = name.\n            'Cohort',",
        "fputcsv(\$output, [\n            'Codigo',", 'el CSV vuelve a decir «Codigo»', 'PM-004 CSV'],
    'v' => [CONTROLLER, "\$headers = [\n            // PM-004: 'Cohort' = cohort_code (first column of the matrix); 'Cohorte' = name.\n            'Cohort', 'Cohorte',",
        "\$headers = [\n            'Cohort', 'Cohort',", 'el XLSX repite «Cohort» en dos columnas', 'PM-004 XLSX'],
    'w' => [DASHBOARD, '<div class="dashboard-system-note">', '<h3>Cohortes recientes</h3><div class="dashboard-system-note">',
        'repone «Cohortes recientes»', 'DASH-010'],
    'x' => [DASHBOARD, ['<section class="row g-3 mb-4" data-dashboard-alerts>', "<section class=\"row g-3 mb-4\">\n    <div class=\"col-12\">", '<div class="dashboard-system-note">'],
        ['<?php ob_start(); ?><section class="row g-3 mb-4" data-dashboard-alerts>', "<?php \$block = ob_get_clean(); ?><section class=\"row g-3 mb-4\">\n    <div class=\"col-12\">", '<?= $block ?><div class="dashboard-system-note">'],
        'devuelve «Alertas recientes» al final', 'DASH-011 orden'],
    'y' => [DASHBOARD, 'Sin alertas activas.</p>', '</p>',
        'sin alertas deja el bloque vacío', 'DASH-011 mensaje'],
    'z' => [DASHBOARD, 'foreach (($riskComments ?? []) as $rc)', 'foreach ([] as $rc)',
        'el bloque pierde los comentarios de riesgo', 'DASH-011 contenido'],
];

if (($argv[1] ?? '') === '--page') {
    $spec = json_decode(base64_decode($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    define('APP_ROOT', $spec['root']);
    boot();
    runPage($spec);
    exit(0);
}

/** code => [start, end, total target, b2b target, b2b adm, b2c adm, type, project, coach] */
function fixture(): array
{
    return [
        'DONE_ALL' => ['2026-02-01', '2026-06-01', 20, 10, 5, 6, 'Data', PROJECT, 'Laura Peña'],
        'DONE_OLD' => ['2025-03-01', '2025-09-01', 25, 0, 0, 9, 'Data', 'Otro proyecto', 'Coach Uno'],
        'RUNNING'  => ['2026-09-15', '2026-12-15', 30, 15, 7, 8, 'Web', PROJECT, 'Coach Uno'],
        'SOON_ALL' => ['2026-10-20', '2027-02-01', 40, 20, 3, 4, 'Data', PROJECT, 'Laura Peña'],
        'LATER'    => ['2027-03-01', '2027-07-01', 35, 0, 0, 2, 'Web', 'Otro proyecto', 'Coach Dos'],
        'NO_DATES' => [null, null, 15, 15, 1, 0, 'Web', 'Otro proyecto', 'Coach Dos'],
    ];
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
}

/**
 * Requests pages in parallel child processes.
 *
 * @param array<string, array{0: string, 1: string, 2?: int}> $requests key => [role, path, alerts of each kind]
 * @return array<string, string> key => body
 */
function pages(string $root, array $requests): array
{
    $bodies = [];
    $running = [];
    while ($requests !== [] || $running !== []) {
        while ($requests !== [] && count($running) < PARALLEL) {
            $key = array_key_first($requests);
            [$role, $path] = $requests[$key];
            $alerts = $requests[$key][2] ?? 0;
            unset($requests[$key]);
            $file = tempnam(sys_get_temp_dir(), 'uih');
            $spec = base64_encode(json_encode(compact('root', 'role', 'path', 'alerts')));
            $process = proc_open([PHP_BINARY, __FILE__, '--page', $spec], [['pipe', 'r'], ['file', $file, 'w'], ['redirect', 1]], $pipes);
            $running[$key] = [$process, $file, "{$role} {$path}"];
        }
        foreach ($running as $key => [$process, $file, $label]) {
            if (proc_get_status($process)['running']) {
                continue;
            }
            proc_close($process);
            $output = (string) file_get_contents($file);
            unlink($file);
            unset($running[$key]);
            $pos = strrpos($output, RESULT_MARKER);
            check($pos !== false, "no result from child ({$label}): " . substr($output, -800));
            $result = json_decode(substr($output, $pos + strlen(RESULT_MARKER)), true, 512, JSON_THROW_ON_ERROR);
            $body = base64_decode($result['body']);
            check($result['status'] === 200, "{$label}: status {$result['status']}");
            check(!preg_match('/(Fatal error|Warning|Notice|Deprecated):/', $body), "PHP error in {$label}: " . substr($body, -600));
            $bodies[$key] = $body;
        }
        usleep(5000);
    }
    return $bodies;
}

/** DOM of a page with XPath helpers. */
final class Page
{
    private DOMXPath $xpath;

    public function __construct(string $html)
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $this->xpath = new DOMXPath($dom);
    }

    /** @return list<DOMElement> */
    public function all(string $query): array
    {
        return iterator_to_array($this->xpath->query($query), false);
    }

    /** @return list<string> */
    public function texts(string $query): array
    {
        return array_map(static fn(DOMNode $n): string => trim(preg_replace('/\s+/u', ' ', $n->textContent)), $this->all($query));
    }

    /** Text nodes under $scope that are exactly $text. */
    public function exact(string $scope, string $text): int
    {
        return count(array_filter($this->texts($scope . '//text()'), static fn(string $t): bool => $t === $text));
    }
}

function cls(string $class): string
{
    return "contains(concat(' ', normalize-space(@class), ' '), ' {$class} ')";
}

/** section / div open and close in order inside the page content. */
function balanced(string $html): bool
{
    $main = substr($html, (int) strpos($html, '<main'), (int) strpos($html, '</main>') - (int) strpos($html, '<main'));
    preg_match_all('#<(/?)(section|div)\b#', $main, $tags, PREG_SET_ORDER);
    $stack = [];
    foreach ($tags as [, $close, $tag]) {
        if ($close === '') {
            $stack[] = $tag;
        } elseif (array_pop($stack) !== $tag) {
            return false;
        }
    }
    return $stack === [];
}

/** The queries match one node each, in this document order. */
function inOrder(Page $page, array $queries): bool
{
    $previous = null;
    foreach ($queries as $query) {
        $nodes = $page->all($query);
        if (count($nodes) !== 1 || ($previous !== null && strcmp($previous, position($nodes[0])) >= 0)) {
            return false;
        }
        $previous = position($nodes[0]);
    }
    return true;
}

/** Sortable document position of a node. */
function position(DOMNode $node): string
{
    $path = '';
    for (; $node->parentNode !== null; $node = $node->parentNode) {
        for ($index = 0, $sibling = $node; ($sibling = $sibling->previousSibling) !== null; $index++);
        $path = sprintf('%05d.', $index) . $path;
    }
    return $path;
}

/** Plan Maestro: listed codes and the "Cohortes filtradas" card. */
function matrix(Page $page): array
{
    $text = implode(' ', $page->texts('//main//table/tbody'));
    preg_match_all('/\b[A-Z]+_?[A-Z]+\b/', $text, $m);
    $card = $page->texts("//small[normalize-space()='Cohortes filtradas']/preceding-sibling::strong");
    return [
        'codes' => array_values(array_intersect(array_keys(fixture()), $m[0])),
        'card'  => (int) ($card[0] ?? -1),
    ];
}

/** Rows of the CSV export, headers first. */
function csvRows(string $body): array
{
    return array_map(static fn(string $l): array => str_getcsv($l, ',', '"', '\\'), preg_split('/\r?\n/', trim(substr($body, 3))));
}

/** Rows of the XLSX export, headers first. */
function xlsxRows(string $body): array
{
    $file = tempnam(sys_get_temp_dir(), 'uihx');
    file_put_contents($file, $body);
    $rows = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($file)->getActiveSheet()->toArray(null, false, false);
    unlink($file);
    return $rows;
}

/** Fixture codes in the first column of an export. */
function exportCodes(array $rows): array
{
    return array_values(array_intersect(array_keys(fixture()), array_column(array_slice($rows, 1), 0)));
}

/** All the checks against the app in $root. */
function runChecks(string $root, array $views, array $filterSets): void
{
    $requests = [];
    foreach ($views as $role => $paths) {
        foreach ($paths as $path) {
            $requests["{$role} {$path}"] = [$role, $path];
        }
    }
    foreach ($filterSets as $name => $filters) {
        $requests["filter {$name}"] = ['finance', '/cohorts/master?' . http_build_query($filters)];
        $requests["list {$name}"] = ['admin', '/cohorts?' . http_build_query($filters)];
    }
    $requests['dashboard with alerts'] = ['admin', '/', 2];
    $requests['header search'] = ['admissions_b2c', '/cohorts?search=Laura'];
    $html = pages($root, $requests);
    $page = array_map(static fn(string $body): Page => new Page($body), $html);

    // ─── 1. Top bar in every view, for every role ────────────────────────
    $bar = '//header[' . cls('header') . ']';
    foreach ($views as $role => $paths) {
        foreach ($paths as $path) {
            $at = "{$role} {$path}";
            $p = $page[$at];
            check(count($p->all($bar)) === 1, "{$at}: one top bar");

            check($p->all("{$bar}//a[starts-with(@href, '/cohorts/create')]") === [] && $p->exact($bar, 'Nueva cohorte') === 0,
                "DASH-002 {$at}: «Nueva cohorte» en la barra");
            check($p->all("//*[@id='densityToggle']") === [] && stripos($html[$at], 'density') === false && stripos($html[$at], 'modo compacto') === false,
                "DASH-001 modo compacto {$at}: queda un resto");

            $search = in_array($role, SEARCH_ROLES, true);
            check(count($p->all("{$bar}//form[@role='search']")) === ($search ? 2 : 0)
                && count($p->all("{$bar}//button[@data-bs-target='#headerMobileSearch']")) === ($search ? 1 : 0)
                && count($p->all("//*[@id='headerMobileSearch']")) === ($search ? 1 : 0),
                "DASH-001 búsqueda por permiso {$at}");
            foreach ($p->all("{$bar}//form[@role='search']") as $i => $form) {
                $n = $i + 1;
                $scope = "({$bar}//form[@role='search'])[{$n}]";
                check(strtoupper($form->getAttribute('method')) === 'GET' && $form->getAttribute('action') === '/cohorts', "DASH-001 {$at}: formulario {$n} GET /cohorts");
                $input = $p->all("{$scope}//input[@type='search' and @name='search' and @aria-label='Buscar cohortes']");
                check(count($input) === 1, "DASH-001 {$at}: campo etiquetado en el formulario {$n}");
                check($p->texts("{$scope}//input[@name='search']/following-sibling::button[@type='submit']") === ['Buscar'],
                    "DASH-001 botón integrado {$at}: a la derecha del campo, formulario {$n}");
            }

            check($p->texts("{$bar}//button[" . cls('btn-user') . "]//*[@data-user-role]") === [ROLES[$role]]
                && $p->exact($bar, ROLES[$role]) === 1, "DASH-001 rol en la barra {$at}: una sola vez, bajo el nombre");
            check($p->texts("{$bar}//*[@data-user-role]/preceding-sibling::*[" . cls('user-name') . ']') === ['Ñandú Peña'], "DASH-001 {$at}: nombre sobre el rol");
        }
    }
    check($page['header search']->all("{$bar}//input[@name='search' and @value='Laura']") !== []
        && $page['header search']->texts("//*[@data-status-card='total']") === ['2'], 'DASH-001 la búsqueda filtra Cohortes y conserva el texto');

    // The parts that only live in CSS / JS.
    $css = str_replace("\r\n", "\n", (string) file_get_contents($root . '/public/assets/css/app.css'));
    $js = (string) file_get_contents($root . '/public/assets/js/app.js');
    check(stripos($css, 'density') === false && stripos($js, 'density') === false && !file_exists($root . '/public/assets/js/density-init.js'),
        'DASH-001 modo compacto: CSS/JS sin restos');
    check(preg_match('/\.header-search:focus-within\s*\{[^}]*box-shadow:\s*var\(--app-focus-ring\)/', $css) === 1, 'DASH-001 foco visible en el campo de búsqueda');
    check(preg_match('/\.btn-user \.user-meta \{[^}]*clip-path/', $css) === 1
        && preg_match('/\.user-(meta|name|role)[^{}]*\{[^}]*display:\s*none/', $css) === 0, 'DASH-001 nombre accesible en móvil');

    check(preg_match('/^#main-content \{\s*min-width: 0;/m', $css) === 1, 'PM-001 ancho: una tabla ancha no debe sacar CSV/XLSX de la pantalla');

    // ─── 2. Dashboard ────────────────────────────────────────────────────
    // Only admin reaches it; the other roles are redirected to their own start page.
    $p = $page['admin /'];
    check($p->exact('//main', ROLES['admin']) === 0, 'DASH-001 rol en el banner');
    check(count($p->all("//main//a[@href='/cohorts/create' and " . cls('dashboard-action') . ']')) === 1, 'DASH-002 Acciones rápidas conserva «Nueva cohorte»');

    // DASH-010 / DASH-011, without and with alerts (2 stages at risk + 2 risk comments).
    foreach (['admin /' => 0, 'dashboard with alerts' => 4] as $key => $count) {
        $p = $page[$key];
        $block = '//main//section[@data-dashboard-alerts]';
        check($p->exact('//main', 'Cohortes recientes') === 0, "DASH-010 ({$key}): «Cohortes recientes» no debe aparecer");
        check(inOrder($p, ["//main//section[@aria-label='Indicadores principales']", $block, '//main//*[' . cls('dashboard-actions') . ']']),
            "DASH-011 orden ({$key}): KPI, alertas, acciones rápidas");
        check($p->exact($block, 'Alertas recientes') === 1 && count($p->all("{$block}//a[@href='/alerts']")) === 1, "DASH-011 encabezado ({$key})");
        check(count($p->all("{$block}//a[" . cls('dashboard-alert-item') . ']')) === $count, "DASH-011 contenido ({$key}): deben verse {$count} alertas");
        check($p->texts("{$block}//*[@data-dashboard-alerts-empty]") === ($count === 0 ? ['Sin alertas activas.'] : []), "DASH-011 mensaje sin alertas ({$key})");
        check(balanced($html[$key]), "cierres de etiquetas en Dashboard ({$key})");
    }
    foreach ([DASHBOARD, 'app/Services/DashboardService.php', 'app/Controllers/DashboardController.php'] as $file) {
        check(!str_contains((string) file_get_contents("{$root}/{$file}"), 'recentCohorts'), "DASH-010: queda código sin uso en {$file}");
    }

    // ─── 3. Cohortes ─────────────────────────────────────────────────────
    foreach (SEARCH_ROLES as $role) {
        $p = $page["{$role} /cohorts"];
        $want = $role === 'admin' ? 1 : 0;
        check(count($p->all("//a[@href='/cohorts/create']")) === $want, "COH-001 ({$role}): «Nueva cohorte» debe estar {$want} vez/veces");
        check(count($p->all("//*[@id='cohort-filters']//form//a[@href='/cohorts/create' and " . cls('ms-lg-auto') . ']')) === $want, "COH-001 ({$role}): en el bloque de filtros, a la derecha");
        check($p->texts("//*[@id='cohort-filters']//form//*[" . cls('btn') . ']') === array_merge(['Aplicar filtros', 'Restablecer'], $want ? ['Nueva cohorte'] : []), "COH-001 ({$role}): orden de los botones");
        check(balanced($html["{$role} /cohorts"]), "cierres de etiquetas en Cohortes ({$role})");
    }
    // COH-002: same order with and without filters, and the cards count the listed rows.
    $statusOf = ['DONE_ALL' => 'completed', 'DONE_OLD' => 'completed', 'RUNNING' => 'in_progress', 'SOON_ALL' => 'not_started', 'LATER' => 'not_started', 'NO_DATES' => 'no_dates'];
    foreach (['admin /cohorts' => null] + array_combine(array_map(static fn(string $n): string => "list {$n}", array_keys($filterSets)), array_keys($filterSets)) as $key => $name) {
        $p = $page[$key];
        check(inOrder($p, ['//main//section[' . cls('cohorts-hero') . ']', "//main//*[@data-status-card='total']", "//*[@id='cohort-filters']", "//*[@id='view-list']", "//*[@id='view-gantt']"]),
            "COH-002 orden ({$key}): banner, tarjetas, filtros, lista, timeline");
        $codes = $name === null ? array_keys(fixture()) : matrix($page["filter {$name}"])['codes'];
        // The list links each cohort by id; ids follow the fixture order.
        $ids = array_map(static fn(DOMElement $a): int => (int) preg_replace('#^/cohorts/(\d+)(\?.*)?$#', '$1', $a->getAttribute('href')), $p->all("//*[@id='view-list']//table//a[@title='Ver detalles']"));
        sort($ids);
        $listed = array_map(static fn(int $id): string => array_keys(fixture())[$id - 1], $ids);
        $want = ['total' => count($codes)] + array_fill_keys(['not_started', 'in_progress', 'completed', 'cancelled', 'no_dates'], 0);
        foreach ($codes as $code) {
            $want[$statusOf[$code]]++;
        }
        $cards = [];
        foreach ($p->all('//main//*[@data-status-card]') as $card) {
            $cards[$card->getAttribute('data-status-card')] = (int) $card->textContent;
        }
        check($cards === $want && $listed === $codes, "COH-002 tarjetas = filtros activos ({$key}): " . json_encode([$cards, $listed]));
    }
    check($page['admin /cohorts/create']->texts("//main//h2[" . cls('form-page-hero__title') . ']') === ['Nueva cohorte'], 'COH-001: abre el formulario de creación');

    // ─── 4. Plan Maestro: banner and filter block ────────────────────────
    foreach (['admin', 'finance', 'marketing'] as $role) {
        $p = $page["{$role} /cohorts/master"];
        check($p->texts("//main//section[" . cls('cohorts-hero') . "]//*[self::a or self::button]") === ['Ver finanzas'], "PM-001 banner ({$role}): solo «Ver finanzas»");
        check($p->all("//main//a[@href='/cohorts/create']") === [], "PM-001 banner ({$role}): sin «Nueva cohorte»");
        check($p->texts("//*[@id='master-filters']//form//*[@role='group' and @aria-label='Exportar']/a") === ['CSV', 'XLSX'], "PM-001 ({$role}): CSV y XLSX en el bloque de filtros");
        check(balanced($html["{$role} /cohorts/master"]), "cierres de etiquetas en Plan Maestro ({$role})");
        $columns = $p->texts('//main//table/thead//th');
        check($columns[0] === 'Cohort' && count(array_unique($columns)) === count($columns), "PM-004 matriz ({$role}): primera columna «Cohort»");
    }

    // ─── 5. Exports and reset, following the links shown on screen ───────
    $allCodes = array_keys(fixture());
    $clean = matrix($page['finance /cohorts/master']);
    check($clean['codes'] === $allCodes && $clean['card'] === count($allCodes), 'Plan Maestro sin filtros lista todo');
    $follow = [];
    foreach ($filterSets as $name => $filters) {
        $p = $page["filter {$name}"];
        $rows = matrix($p);
        check($rows['codes'] !== [] && count($rows['codes']) < count($allCodes) && $rows['card'] === count($rows['codes']), "filtro {$name}: debe acotar la matriz " . json_encode($rows));
        check(count($p->all("//*[" . cls('active-filter-chip') . ']')) === count($filters), "filtro {$name}: chips");
        check($p->texts("//main//section[" . cls('cohorts-hero') . "]//a") === ['Ver finanzas'], "PM-001 banner con filtros ({$name})");
        foreach (['csv', 'xlsx'] as $type) {
            $link = $p->all("//*[@id='master-filters']//a[starts-with(@href, '/cohorts/master/export/{$type}')]");
            check(count($link) === 1, "PM-001 {$type}: enlace ({$name})");
            $follow["{$type} {$name}"] = ['finance', $link[0]->getAttribute('href')];
        }
        $reset = $p->all("//*[@id='master-filters']//form//a[normalize-space()='Restablecer']");
        check(count($reset) === 1 && $p->texts("//*[@id='master-filters']//form//a[normalize-space()='Restablecer']/preceding-sibling::*[1]") === ['Aplicar filtros'],
            "PM-002 Restablecer junto a «Aplicar filtros» ({$name})");
        $follow["reset {$name}"] = ['finance', $reset[0]->getAttribute('href')];
    }
    $answers = pages($root, $follow);
    foreach ($filterSets as $name => $filters) {
        $codes = matrix($page["filter {$name}"])['codes'];
        $csv = csvRows($answers["csv {$name}"]);
        $xlsx = xlsxRows($answers["xlsx {$name}"]);
        check(exportCodes($csv) === $codes, "PM-001 CSV respeta los filtros ({$name})");
        check(exportCodes($xlsx) === $codes, "PM-001 XLSX respeta los filtros ({$name})");
        check($csv[0] === EXPORT_HEADERS, 'PM-004 CSV encabezados: ' . json_encode($csv[0]));
        check($xlsx[0] === EXPORT_HEADERS, 'PM-004 XLSX encabezados: ' . json_encode($xlsx[0]));
        check($csv[1][1] === 'Cohorte ' . strtolower($csv[1][0]), 'PM-004: «Cohort» es el código y «Cohorte» el nombre');

        $p = new Page($answers["reset {$name}"]);
        $values = array_filter(array_merge(
            array_map(static fn(DOMElement $i): string => $i->getAttribute('value'), $p->all("//*[@id='master-filters']//form//input")),
            array_map(static fn(DOMElement $o): string => $o->getAttribute('value'), $p->all("//*[@id='master-filters']//form//option[@selected]"))
        ), static fn(string $v): bool => $v !== '');
        check($values === [], "PM-002 limpia todos los campos ({$name}): " . json_encode(array_values($values)));
        check($p->all("//*[" . cls('active-filter-chip') . ']') === [] && count($p->all("//*[@data-active-filters='0']")) === 1, "PM-002 elimina los chips ({$name})");
        // Same page as the first visit: every card and every row, not only the count.
        check(matrix($p) === $clean && $answers["reset {$name}"] === $html['finance /cohorts/master'], "PM-002 recarga matriz y tarjetas ({$name})");
    }
}

/** Copies what the pages and checks need, so mutants never touch the repository. */
function copyApp(): string
{
    $target = str_replace('\\', '/', sys_get_temp_dir()) . '/ui_header_' . bin2hex(random_bytes(6));
    foreach (['app', 'routes', 'public/assets/css', 'public/assets/js'] as $folder) {
        $source = REPO . '/' . $folder;
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $to = $target . '/' . $folder . '/' . $files->getSubPathname();
            is_dir(dirname($to)) || mkdir(dirname($to), 0777, true);
            copy($file->getPathname(), $to);
        }
    }
    return $target;
}

/** Only ever called with the folder created by copyApp(). */
function removeCopy(string $folder): void
{
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($folder);
}

require REPO . '/vendor/autoload.php'; // PhpSpreadsheet, to read the XLSX export

runChecks(str_replace('\\', '/', (string) realpath(REPO)), VIEWS, FILTERS);

// ─── Mutations ───────────────────────────────────────────────────────────
$report = [];
$mutantFilters = array_intersect_key(FILTERS, ['todos + cerradas' => true]);
$copy = copyApp();
try {
    foreach (MUTANTS as $name => [$file, $search, $replace, $description, $expected]) {
        $original = (string) file_get_contents("{$copy}/{$file}");
        $patched = str_replace($search, $replace, str_replace("\r\n", "\n", $original), $count);
        check($count === count((array) $search), "mutant {$name} not applied ({$count} matches)");
        file_put_contents("{$copy}/{$file}", $patched);
        $failure = null;
        try {
            runChecks($copy, MUTANT_VIEWS, $mutantFilters);
        } catch (RuntimeException $e) {
            $failure = $e->getMessage();
        }
        file_put_contents("{$copy}/{$file}", $original);
        check($failure !== null, "mutant {$name} ({$description}) survived");
        check(str_contains($failure, $expected), "mutant {$name} ({$description}) failed for another reason: {$failure}");
        $report[] = sprintf('mutación (%s) %s -> el test falla: "%s"', $name, $description, substr($failure, 6));
    }
} finally {
    removeCopy($copy);
}

echo implode("\n", $report), "\n";
echo 'PASS: DASH-001/002/010/011, COH-001/002, PM-001/002/004 — top bar in ' . array_sum(array_map('count', VIEWS)) . ' role/view pairs (search with integrated button, no compact mode, role once), "Nueva cohorte" only in Cohortes filters and quick actions, CSV/XLSX = matrix for ' . count(FILTERS) . ' filter sets, Restablecer clears everything, Cohortes cards before filters, "Cohort" column, Dashboard alerts under the KPIs, ' . count(MUTANTS) . " mutants killed (synthetic SQLite).\n";

// ═════════════════════════════════════════════════════════════════════════
//  Child process: one request against a fresh in-memory database.
// ═════════════════════════════════════════════════════════════════════════
function boot(): void
{
    require REPO . '/vendor/autoload.php';
    // Prepended: classes always come from APP_ROOT (the mutated copy, if any).
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'App\\')) {
            require APP_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        }
    }, true, true);

    /** SQLite stand-in for the MySQL-only constructs on these pages. */
    $pdo = new class('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]) extends PDO {
        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            $query = preg_replace('/DATE_ADD\((.+?), INTERVAL (:\w+) DAY\)/', "date($1, '+' || $2 || ' days')", $query);
            return parent::prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $query), $options);
        }
    };
    $pdo->sqliteCreateFunction('NOW', static fn(): string => TODAY . ' 12:00:00', 0);
    $pdo->sqliteCreateFunction('CURDATE', static fn(): string => TODAY, 0);
    $pdo->sqliteCreateFunction('DATE_FORMAT', static function (?string $date, string $format): ?string {
        return $date === null ? null : date(strtr($format, ['%Y' => 'Y', '%m' => 'm', '%b' => 'M']), strtotime($date));
    }, 2);
    $pdo->exec("CREATE TABLE cohorts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, cohort_code TEXT UNIQUE NOT NULL, name TEXT NOT NULL,
        correlative_number INTEGER NOT NULL DEFAULT 0,
        total_admission_target INTEGER NOT NULL DEFAULT 0, b2b_admission_target INTEGER NOT NULL DEFAULT 0,
        b2c_admission_target INTEGER NOT NULL DEFAULT 0, b2b_admissions INTEGER NOT NULL DEFAULT 0,
        b2c_admissions INTEGER NOT NULL DEFAULT 0, incaf_enrolled INTEGER, incaf_b2b INTEGER, incaf_b2c INTEGER,
        financial_target_revenue NUMERIC NOT NULL DEFAULT 0, financial_actual_revenue NUMERIC NOT NULL DEFAULT 0,
        financial_target_revenue_b2b NUMERIC, financial_target_revenue_b2c NUMERIC,
        financial_actual_revenue_b2b NUMERIC, financial_actual_revenue_b2c NUMERIC,
        admission_deadline_date TEXT, start_date TEXT, end_date TEXT, related_project TEXT, assigned_coach TEXT,
        bootcamp_type TEXT, area TEXT, assigned_class_schedule TEXT, training_status TEXT NOT NULL DEFAULT 'not_started',
        created_at TEXT DEFAULT '2026-01-01 00:00:00', updated_at TEXT DEFAULT '2026-01-01 00:00:00');
    CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, email TEXT, password_hash TEXT, full_name TEXT, role TEXT,
        is_active INTEGER DEFAULT 1, last_login_at TEXT, created_at TEXT DEFAULT '2026-01-01 00:00:00', updated_at TEXT DEFAULT '2026-01-01 00:00:00');
    CREATE TABLE cohort_comments (id INTEGER PRIMARY KEY AUTOINCREMENT, cohort_id INTEGER, section_id INTEGER,
        user_id INTEGER, category TEXT, body TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE marketing_stages (id INTEGER PRIMARY KEY AUTOINCREMENT, cohort_id INTEGER, stage_name TEXT,
        status TEXT, notes TEXT, risk_notes TEXT, updated_by INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE cohort_marketing_info (cohort_id INTEGER PRIMARY KEY, campaign_status TEXT DEFAULT 'Active');
    CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT, entity_type TEXT,
        entity_id INTEGER, old_values TEXT, new_values TEXT, ip_address TEXT, created_at TEXT);");
    $insert = $pdo->prepare("INSERT INTO cohorts (cohort_code, name, start_date, end_date, total_admission_target, b2b_admission_target,
        b2c_admission_target, b2b_admissions, b2c_admissions, bootcamp_type, related_project, assigned_coach, area, assigned_class_schedule,
        financial_target_revenue, financial_actual_revenue) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'academic', 'L-V 18:00', 1000, 500)");
    foreach (fixture() as $code => [$start, $end, $total, $b2b, $admB2b, $admB2c, $type, $project, $coach]) {
        $insert->execute([$code, 'Cohorte ' . strtolower($code), $start, $end, $total, $b2b, $total - $b2b, $admB2b, $admB2c, $type, $project, $coach]);
    }

    $reflection = new ReflectionClass(App\Core\Database::class);
    $db = $reflection->newInstanceWithoutConstructor();
    $reflection->getProperty('pdo')->setValue($db, $pdo);
    $reflection->getProperty('instance')->setValue(null, $db);
    (new ReflectionProperty(App\Core\Auth::class, 'booted'))->setValue(null, true);
    App\Services\CohortStatus::freezeToday(TODAY);
    $GLOBALS['uiPdo'] = $pdo;
}

function runPage(array $spec): void
{
    $GLOBALS['uiPdo']->prepare("INSERT INTO users (id, username, email, full_name, role) VALUES (1, 'probe', 'probe@example.test', 'Ñandú Peña', ?)")->execute([$spec['role']]);
    for ($i = 1; $i <= $spec['alerts']; $i++) {
        $GLOBALS['uiPdo']->exec("INSERT INTO cohort_comments (cohort_id, user_id, category, body, created_at) VALUES ({$i}, 1, 'risk', 'Riesgo de prueba {$i}: faltan inscritos para abrir', '2026-10-0{$i} 10:00:00')");
        $GLOBALS['uiPdo']->exec("INSERT INTO marketing_stages (cohort_id, stage_name, status, updated_at) VALUES ({$i}, 'ads', 'at_risk', '2026-10-0{$i} 10:00:00')");
    }
    // Synthetic authenticated session; authentication itself is outside this test.
    $_SESSION = [
        'user' => ['id' => 1, 'username' => 'probe', 'full_name' => 'Ñandú Peña', 'email' => 'probe@example.test', 'role' => $spec['role']],
        App\Core\Csrf::SESSION_KEY => 'test-csrf',
    ];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = $spec['path'];
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    parse_str((string) parse_url($spec['path'], PHP_URL_QUERY), $_GET);
    $_REQUEST = $_GET;

    register_shutdown_function(static function (): void {
        $body = '';
        while (ob_get_level() > 0) {
            $body = ob_get_clean() . $body;
        }
        $error = error_get_last();
        if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR], true)) {
            $body .= "\nFatal error: " . $error['message'];
        }
        // base64: the XLSX export is binary. CLI reports false for the implicit 200.
        echo RESULT_MARKER, json_encode(['status' => http_response_code() ?: 200, 'body' => base64_encode($body)]);
    });

    ob_start();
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
