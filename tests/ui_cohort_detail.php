<?php
declare(strict_types=1);

// DET-002 / DET-005 / DET-006 regression on the cohort detail page.
//  - Timeline: Inicio, 50 %, 75 % and Fin are reached / next / pending by the El
//    Salvador date, with a progress bar; no states or bar when the cohort has no
//    dates or is cancelled.
//  - "Workflow de estado" is the first block of the right column, admin only.
//  - "Regresar" and the breadcrumb go back to the view that linked to the detail,
//    with its filters; the origin survives edit, comments and status changes, and an
//    unknown or malicious origin falls back to /cohorts.
//  - Mutation testing: each mutant is a patched COPY of app/, routes/ and app.css in
//    a temp folder; the same checks run against it and must fail.
// Pages run in child PHP processes through the real Router, controllers and views.
// Isolated: synthetic SQLite in memory, never loads .env or an operational database.
// Run: php tests/ui_cohort_detail.php

const RESULT_MARKER = '@@UIDETAIL@@';
const PARALLEL = 8;         // children of the main run
const MUTANT_WORKERS = 4;   // mutants at the same time, each with 3 children
const REPO = __DIR__ . '/..';
const PROJECT = 'Diseño & Código';
const COACH = 'Laura Peña';
const MAIN = 1;       // 2026-03-02 → 2026-06-10: 50 % = 2026-04-21, 75 % = 2026-05-16
const NO_DATES = 2;
const CANCELLED = 3;  // same dates as MAIN
const ONLY_START = 4;
const RUNNING = 5;    // real clock: started 30 days ago
const SOON = 6;       // real clock: starts in 20 days
const LATE = '2026-12-01 18:00:00';

const SERVICE = 'app/Services/CohortService.php';
const STATUS = 'app/Services/CohortStatus.php';
const SHOW = 'app/Views/cohorts/show.php';
const CSS = 'public/assets/css/app.css';

/** Groups of checks. Mutants only run the group that must detect them. */
const GROUPS = ['detail' => 'checkDetail', 'views' => 'checkViews', 'origin' => 'checkOrigin'];

/** Mutants: [file, exact search (once), replacement, what it breaks, expected failing check]. */
const MUTANTS = [
    'a' => [STATUS, "\$today ??= self::today();\n        \$nextFound", "\$today ??= (self::\$frozenNow ?? new DateTimeImmutable('now'))->format('Y-m-d');\n        \$nextFound",
        'los hitos usan la fecha UTC en vez de la de El Salvador', 'DET-002 hitos'],
    'b' => [STATUS, '$date !== null && $date <= $today', '$date !== null && $date < $today',
        'el hito de hoy no cuenta como alcanzado', 'DET-002 hitos'],
    'c' => [STATUS, '$date !== null && !$nextFound', '$date !== null',
        'todos los hitos futuros son «próximo»', 'DET-002 hitos'],
    'd' => [SHOW, '[\App\Services\CohortStatus::CANCELLED, \App\Services\CohortStatus::NO_DATES]', '[\App\Services\CohortStatus::NO_DATES]',
        'la cohorte cancelada muestra estados', 'DET-002 cancelada'],
    'e' => [SHOW, "=== \App\Services\CohortStatus::NO_DATES ? 'Sin fechas'", "=== 'x' ? 'Sin fechas'",
        'sin fechas pierde el texto «Sin fechas»', 'DET-002 sin fechas'],
    'f' => [SHOW, 'data-style-width="<?= $timelineProgress ?>%"', 'data-style-width="0%"',
        'la barra no refleja el avance', 'DET-002 barra'],
    'g' => [CSS, '.cohort-timeline__item.is-reached .cohort-timeline__icon {', '.cohort-timeline__item.is-old .cohort-timeline__icon {',
        'el hito alcanzado pierde el verde', 'DET-002 colores'],
    'h' => [SHOW, '<?php if ($canManageStatus): ?>', '<section></section><?php if ($canManageStatus): ?>',
        'otro bloque queda sobre el workflow', 'DET-005'],
    'i' => [SERVICE, "'url' => self::ORIGINS['cohortes']['path'], 'query' => ''", "'url' => is_string(\$from) ? \$from : '/cohorts', 'query' => ''",
        'un origen desconocido se usa como URL', 'DET-006 origen inválido'],
    'j' => [SERVICE, "foreach (self::ORIGINS[\$from]['filters'] as \$key)", 'foreach (array_keys(is_array($filters) ? $filters : []) as $key)',
        'acepta parámetros que no son filtros', 'DET-006 origen inválido'],
    'k' => [SERVICE, " || !Auth::canAccess(self::ORIGINS[\$from]['section'])", '',
        'regresa a una vista sin permiso', 'DET-006 permiso'],
    'q' => [SERVICE, ", 'hidden' => true]", ']',
        'regresa a Reportes, que está oculto', 'DET-006 origen inválido'],
    'l' => [SERVICE, "['path'] . (\$back === [] ? '' : '?' . http_build_query(\$back))", "['path']",
        '«Regresar» pierde los filtros', 'DET-006 regreso'],
    'm' => ['app/Views/cohorts/master.php', "originQuery('plan-maestro', \$activeFilters)", "originQuery('plan-maestro')",
        'el Plan Maestro no envía sus filtros', 'DET-006 enlaces'],
    'n' => ['app/Views/alerts/index.php', "\$cohortId . \$originQuery", '$cohortId',
        'un enlace de Alertas no envía el origen', 'DET-006 enlaces'],
    'o' => ['app/Views/cohorts/edit.php', 'action="/cohorts/<?= $cohort[\'id\'] ?><?= htmlspecialchars($origin[\'query\']) ?>"', 'action="/cohorts/<?= $cohort[\'id\'] ?>"',
        'el formulario de edición pierde el origen', 'DET-006 edición'],
    'p' => ['app/Controllers/CohortController.php', "Auth::flash('success', 'Cohorte actualizada.');\n            \$this->redirect('/cohorts/' . \$id . CohortService::origin(\$_GET)['query']);",
        "Auth::flash('success', 'Cohorte actualizada.');\n            \$this->redirect('/cohorts/' . \$id);",
        'guardar pierde el origen', 'DET-006 redirección'],
];

if (($argv[1] ?? '') === '--page') {
    $batch = json_decode(base64_decode($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    define('APP_ROOT', $batch['root']);
    runBatch($batch['specs']);
    exit(0);
}
if (($argv[1] ?? '') === '--mutant') {
    define('IS_MUTANT', true);
    date_default_timezone_set('UTC');
    $failure = mutantFailure($argv[2]);
    echo RESULT_MARKER, json_encode($failure, JSON_INVALID_UTF8_SUBSTITUTE);
    exit(0);
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
}

/** One request; $now is a UTC instant (null = real clock). */
function req(string $path, string $role = 'admin', ?string $now = null, array $post = []): array
{
    return compact('path', 'role', 'now', 'post');
}

/**
 * Runs the requests in parallel children. GETs of the detail share one child; the
 * other views declare functions and a POST ends with exit(), so each gets its own.
 *
 * @param array<string, array> $requests key => req()
 * @return array<string, array{status: int, body: string, location: ?string, cohort: array}>
 */
function pages(string $root, array $requests): array
{
    $batches = [];
    foreach ($requests as $key => $spec) {
        $shared = $spec['post'] === [] && preg_match('#^/cohorts/\d+(\?|$)#', $spec['path']) === 1;
        $batches[$shared ? 'detail' : "one {$key}"][$key] = $spec;
    }
    $results = [];
    $running = [];
    while ($batches !== [] || $running !== []) {
        while ($batches !== [] && count($running) < (defined('IS_MUTANT') ? 3 : PARALLEL)) {
            $specs = array_shift($batches);
            $file = tempnam(sys_get_temp_dir(), 'uid');
            $process = proc_open([PHP_BINARY, __FILE__, '--page', base64_encode(json_encode(compact('root', 'specs')))], [['pipe', 'r'], ['file', $file, 'w'], ['redirect', 1]], $pipes);
            $running[] = [$process, $file, $specs];
        }
        foreach ($running as $i => [$process, $file, $specs]) {
            if (proc_get_status($process)['running']) {
                continue;
            }
            proc_close($process);
            $output = (string) file_get_contents($file);
            unlink($file);
            unset($running[$i]);
            $pos = strrpos($output, RESULT_MARKER);
            check($pos !== false, 'no result from child (' . implode(', ', array_keys($specs)) . '): ' . substr($output, -800));
            foreach (json_decode(substr($output, $pos + strlen(RESULT_MARKER)), true, 512, JSON_THROW_ON_ERROR) as $key => $result) {
                check(!preg_match('/(Fatal error|Warning|Notice|Deprecated):/', $result['body']), "PHP error in {$key}: " . substr($result['body'], -600));
                $results[$key] = $result;
            }
            check(array_diff_key($specs, $results) === [], 'missing results: ' . implode(', ', array_keys(array_diff_key($specs, $results))));
        }
        usleep(5000);
    }
    return $results;
}

function dom(string $html): DOMXPath
{
    $previous = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($dom);
}

/** @return list<string> normalized text of each match */
function texts(DOMXPath $x, string $query): array
{
    return array_map(static fn(DOMNode $n): string => trim(preg_replace('/\s+/u', ' ', $n->textContent)), iterator_to_array($x->query($query), false));
}

/** @return list<string> */
function attrs(DOMXPath $x, string $query, string $name): array
{
    return array_map(static fn(DOMElement $n): string => $n->getAttribute($name), iterator_to_array($x->query($query), false));
}

/** [[state, date, text], ...] of the four milestones, in order. */
function timeline(DOMXPath $x): array
{
    $items = [];
    foreach ($x->query('//article[@data-milestone]') as $n) {
        $spans = [];
        foreach ($x->query('./div/span', $n) as $span) {
            $spans[] = trim($span->textContent);
        }
        $check = $x->query(".//i[contains(@class, 'bi-check-lg')]", $n)->length === 1;
        $state = $n->getAttribute('data-milestone-state');
        check(str_contains($n->getAttribute('class'), "is-{$state}") && $check === ($state === 'reached'), "DET-002 hitos: ícono o clase de {$state}");
        $items[$n->getAttribute('data-milestone')] = [$state, $spans[0], $spans[1] ?? ''];
    }
    return $items;
}

/** href of "Regresar" and of the breadcrumb; both must agree. */
function wayBack(DOMXPath $x, string $at): array
{
    $button = attrs($x, '//main//a[@data-origin-back]', 'href');
    $crumb = attrs($x, "//main//nav[@aria-label='breadcrumb']//a", 'href');
    check(count($button) === 1 && $button === $crumb, "DET-006 regreso ({$at}): botón y breadcrumb iguales " . json_encode([$button, $crumb]));
    $label = texts($x, "//main//nav[@aria-label='breadcrumb']//a")[0];
    check(texts($x, '//main//a[@data-origin-back]') === ["Regresar a {$label}"], "DET-006 regreso ({$at}): texto del botón");
    return [$label, $button[0]];
}

function split(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    return [(string) parse_url($url, PHP_URL_PATH), $query];
}

/** @return array{0: array<string, DOMXPath>, 1: array} pages of the GETs, and every raw result */
function fetch(string $root, array $requests): array
{
    $results = pages($root, $requests);
    $x = [];
    foreach ($results as $key => $result) {
        if ($requests[$key]['post'] === []) {
            check($result['status'] === 200, "{$key}: status {$result['status']}");
            $x[$key] = dom($result['body']);
        }
    }
    return [$x, $results];
}

/** DET-002 and DET-005. */
function checkDetail(string $root): void
{
    // ─── DET-002: each milestone the day before, the same day and the day after ─
    // The day changes at 06:00 UTC (00:00 in El Salvador): "before" is its last second.
    [$r, $n, $p] = [['reached', 'Alcanzado'], static fn(int $d): array => ['next', 'Próximo: ' . ($d === 1 ? 'falta 1 día' : "faltan {$d} días")], ['pending', 'Pendiente']];
    $cases = [
        'Inicio antes'  => ['2026-03-02 05:59:59', [$n(1), $p, $p, $p], '0'],
        'Inicio mismo'  => ['2026-03-02 06:00:00', [$r, $n(50), $p, $p], '0'],
        'Inicio después' => ['2026-03-03 06:00:00', [$r, $n(49), $p, $p], '1'],
        '50 % antes'    => ['2026-04-21 05:59:59', [$r, $n(1), $p, $p], '49'],
        '50 % mismo'    => ['2026-04-21 06:00:00', [$r, $r, $n(25), $p], '50'],
        '50 % después'  => ['2026-04-22 06:00:00', [$r, $r, $n(24), $p], '51'],
        '75 % antes'    => ['2026-05-16 05:59:59', [$r, $r, $n(1), $p], '74'],
        '75 % mismo'    => ['2026-05-16 06:00:00', [$r, $r, $r, $n(25)], '75'],
        '75 % después'  => ['2026-05-17 06:00:00', [$r, $r, $r, $n(24)], '76'],
        'Fin antes'     => ['2026-06-10 05:59:59', [$r, $r, $r, $n(1)], '99'],
        'Fin mismo'     => ['2026-06-10 06:00:00', [$r, $r, $r, $r], '100'],
        'Fin después'   => ['2026-06-11 06:00:00', [$r, $r, $r, $r], '100'],
    ];
    $requests = [
        'sin fechas'  => req('/cohorts/' . NO_DATES, 'admin', LATE),
        'cancelada'   => req('/cohorts/' . CANCELLED, 'admin', '2026-04-25 12:00:00'),
        'solo inicio' => req('/cohorts/' . ONLY_START, 'admin', '2026-04-25 12:00:00'),
        'b2b'         => req('/cohorts/' . MAIN, 'admissions_b2b', LATE),
    ];
    foreach ($cases as $name => [$now]) {
        $requests["hito {$name}"] = req('/cohorts/' . MAIN, 'admin', $now);
    }

    [$x] = fetch($root, $requests);

    // ─── DET-002 ───────────────────────────────────────────────────────────
    $dates = ['02 Mar 2026', '21 Apr 2026', '16 May 2026', '10 Jun 2026'];
    $keys = ['start', 'half', 'three_quarters', 'end'];
    foreach ($cases as $name => [, $states, $progress]) {
        $want = array_combine($keys, array_map(static fn(array $s, string $d): array => [$s[0], $d, $s[1]], $states, $dates));
        $got = timeline($x["hito {$name}"]);
        check($got === $want, "DET-002 hitos ({$name}): " . json_encode($got, JSON_UNESCAPED_UNICODE));
        $bar = '//*[@data-timeline-progress]';
        check(attrs($x["hito {$name}"], "{$bar}//*[@role='progressbar']", 'aria-valuenow') === [$progress]
            && attrs($x["hito {$name}"], "{$bar}//*[@role='progressbar']/span", 'data-style-width') === ["{$progress}%"]
            && texts($x["hito {$name}"], "{$bar}//strong") === texts($x["hito {$name}"], '//*[@data-training-progress]'), "DET-002 barra ({$name}): debe ser {$progress} %");
        check($x["hito {$name}"]->query("{$bar}/following-sibling::*[contains(@class, 'cohort-timeline')]")->length === 1, "DET-002 barra ({$name}): sobre los hitos");
    }
    check(timeline($x['sin fechas']) === array_fill_keys($keys, ['none', 'Sin fechas', '']) && $x['sin fechas']->query('//*[@data-timeline-progress]')->length === 0, 'DET-002 sin fechas: hitos en gris, «Sin fechas» y sin barra');
    check(timeline($x['cancelada']) === array_combine($keys, array_map(static fn(string $d): array => ['none', $d, ''], $dates))
        && $x['cancelada']->query('//*[@data-timeline-progress]')->length === 0
        && $x['cancelada']->query('//*[@data-timeline-note]')->length === 1, 'DET-002 cancelada: sin estados ni barra, con nota');
    check(array_column(timeline($x['solo inicio']), 0) === ['reached', 'pending', 'pending', 'pending'] && $x['solo inicio']->query('//*[@data-timeline-progress]')->length === 0, 'DET-002 solo fecha de inicio');
    check($x['hito 50 % mismo']->query('//*[@data-timeline-note]')->length === 0, 'DET-002 la nota es solo para canceladas');
    $css = str_replace("\r\n", "\n", (string) file_get_contents($root . '/' . CSS));
    check(preg_match('/is-reached \.cohort-timeline__icon \{[^}]*color: var\(--app-success\)/', $css) === 1
        && preg_match('/is-next \.cohort-timeline__icon \{[^}]*color: var\(--app-primary\)/', $css) === 1
        && preg_match('/\n\.cohort-timeline__item \.cohort-timeline__icon \{[^}]*color: var\(--app-muted\)/', $css) === 1, 'DET-002 colores: verde, azul y gris');

    // ─── DET-005 ───────────────────────────────────────────────────────────
    foreach (['hito 50 % mismo' => 'Cancelar cohorte', 'cancelada' => 'Reactivar cohorte'] as $key => $action) {
        $first = "//main//div[@class='col-xl-4']/*[1][@data-status-workflow]";
        check(texts($x[$key], "{$first}//h2") === ['Workflow de estado'] && $x[$key]->query('//*[@data-status-workflow]')->length === 1, "DET-005 ({$key}): primer bloque de la columna derecha");
        check(texts($x[$key], "{$first}//form//button") === [$action], "DET-005 ({$key}): mismos botones");
        check(texts($x[$key], "{$first}//*[contains(@class, 'kodigo-pill')][@data-tone]") === [$key === 'cancelada' ? 'Cancelado' : 'En progreso'], "DET-005 ({$key}): estado actual en el bloque");
    }
    check($x['b2b']->query('//*[@data-status-workflow]')->length === 0, 'DET-005: solo admin ve el workflow');

}

/** DET-006: every view that links to the detail, and the way back to it. */
function checkViews(string $root): void
{
    $requests = [];
    // ─── DET-006: views that link to the detail, with every filter they have ───
    $list = ['search' => 'Laura', 'bootcamp_type' => 'Data', 'related_project' => PROJECT, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'business_model' => 'b2b', 'cohort_status' => 'completed'];
    $year = date('Y');
    $views = [ // key => [origin, label, path, filters, now, minimum links]
        'Cohortes'            => ['cohortes', 'Cohortes', '/cohorts', $list + ['closed_year' => '2026'], LATE, 6],
        'Cohortes timeline'   => ['cohortes', 'Cohortes', '/cohorts', ['upcoming_days' => '30'], null, 7],
        'Cohortes sin filtros' => ['cohortes', 'Cohortes', '/cohorts', [], LATE, 6],
        'Plan Maestro'        => ['plan-maestro', 'Plan Maestro', '/cohorts/master', $list + ['closed_year' => '2026'], LATE, 3],
        'Plan Maestro próximas' => ['plan-maestro', 'Plan Maestro', '/cohorts/master', ['upcoming_days' => '30'], null, 3],
        'Dashboard'           => ['dashboard', 'Dashboard', '/', ['year' => $year], null, 2],
        'Alertas'             => ['alertas', 'Alertas', '/alerts', [], LATE, 3],
        'Coaches'             => ['coaches', 'Coaches', '/coaches', ['coach' => COACH, 'bootcamp_type' => 'Data'], null, 4],
        'Marketing'           => ['marketing', 'Marketing', '/marketing', $list, LATE, 1],
    ];
    foreach ($views as $name => [, , $path, $filters, $now]) {
        $requests["vista {$name}"] = req($path . ($filters === [] ? '' : '?' . http_build_query($filters)), 'admin', $now);
    }
    [$x] = fetch($root, $requests);

    // ─── DET-006: links and way back ───────────────────────────────────────
    $follow = [];
    foreach ($views as $name => [$from, , , $filters, , $minimum]) {
        $links = array_values(array_filter(attrs($x["vista {$name}"], '//main//a', 'href'), static fn(string $h): bool => preg_match('#^/cohorts/\d+(/edit)?(\?|$)#', $h) === 1));
        check(count($links) >= $minimum, "DET-006 enlaces ({$name}): se esperaban al menos {$minimum}, hay " . count($links));
        foreach ($links as $link) {
            check(split($link)[1] === ['from' => $from] + ($filters === [] ? [] : ['back' => $filters]), "DET-006 enlaces ({$name}): {$link}");
        }
        $detail = array_values(array_filter($links, static fn(string $h): bool => !str_contains($h, '/edit')))[0];
        $follow[$name] = req($detail, 'admin', $views[$name][4]);
    }
    check($x['vista Cohortes timeline']->query("//*[@id='view-gantt']//a[contains(@href, 'from=cohortes')]")->length > 0, 'DET-006 enlaces: el timeline de Cohortes también envía el origen');
    foreach (pages($root, $follow) as $name => $result) {
        [, $label, $path, $filters] = $views[$name];
        [$gotLabel, $url] = wayBack(dom($result['body']), $name);
        check($gotLabel === $label && split($url) === [$path, $filters], "DET-006 regreso ({$name}): {$gotLabel} {$url}");
    }
}

/** DET-006: hostile origins, permissions and the actions of the detail. */
function checkOrigin(string $root): void
{
    $requests = [];
    // Unknown, malformed or hostile origins.
    $invalid = [
        'sin origen'      => '',
        'solo filtros'    => '?back[search]=Laura',
        'URL externa'     => '?from=https://evil.example/x',
        'sin protocolo'   => '?from=//evil.example',
        'javascript'      => '?from=javascript:alert(1)',
        'ruta interna'    => '?from=/users',
        'arreglo'         => '?from[]=plan-maestro',
        'mayúsculas'      => '?from=PLAN-MAESTRO',
        'desconocido'     => '?from=finanzas&back[search]=Laura',
        'vista oculta'    => '?from=reportes&back[area]=academic', // GLB-001
    ];
    foreach ($invalid as $name => $query) {
        $requests["inválido {$name}"] = req('/cohorts/' . MAIN . $query, 'admin', LATE);
    }
    $hostile = '"><script>alert(1)</script>';
    $requests['parámetros extra'] = req('/cohorts/' . MAIN . '?' . http_build_query(['from' => 'plan-maestro', 'back' => [
        'search' => $hostile, 'url' => 'https://evil.example', 'path' => '/users', 'reset_filters' => '1', 'bootcamp_type' => ['x'], 'related_project' => str_repeat('a', 300), 'end_date' => ' ']]), 'admin', LATE);
    $requests['back texto'] = req('/cohorts/' . MAIN . '?from=plan-maestro&back=https://evil.example', 'admin', LATE);
    $requests['sin permiso'] = req('/cohorts/' . MAIN . '?from=plan-maestro&back[search]=Laura', 'admissions_b2b', LATE);

    // The origin survives edit, save (ok / error), comments, status and a refused delete.
    $kept = ['from' => 'plan-maestro', 'back' => ['search' => 'Laura', 'start_date' => '2026-01-01']];
    $suffix = '?' . http_build_query($kept);
    $csrf = ['_csrf' => 'test-csrf'];
    $requests['detalle con origen'] = req('/cohorts/' . CANCELLED . $suffix, 'admin', LATE);
    $requests['editar'] = req('/cohorts/' . MAIN . '/edit' . $suffix, 'admin', LATE);
    $requests['editar sin origen'] = req('/cohorts/' . MAIN . '/edit', 'admin', LATE);
    $b2b = '?' . http_build_query(['from' => 'cohortes', 'back' => ['search' => 'Laura', 'start_date' => '2020-01-01']]);
    $requests['guardar'] = req('/cohorts/' . MAIN . $b2b, 'admissions_b2b', LATE, $csrf + ['_method' => 'PUT', 'b2b_admissions' => '7']);
    $requests['guardar con error'] = req('/cohorts/' . MAIN . $suffix, 'admin', LATE, $csrf + ['_method' => 'PUT', 'name' => '']);
    $requests['comentar'] = req('/cohorts/' . MAIN . '/comments' . $suffix, 'admin', LATE, $csrf + ['body' => 'Nota', 'category' => 'general']);
    $requests['cancelar'] = req('/cohorts/' . MAIN . '/status' . $suffix, 'admin', '2026-04-25 12:00:00', $csrf + ['target_status' => 'cancelled', 'status_reason' => 'Prueba']);
    $requests['eliminar sin código'] = req('/cohorts/' . CANCELLED . $suffix, 'admin', LATE, $csrf + ['_method' => 'DELETE', 'confirm_code' => 'x']);
    $requests['guardar origen externo'] = req('/cohorts/' . MAIN . '?from=https://evil.example', 'admissions_b2b', LATE, $csrf + ['_method' => 'PUT', 'b2b_admissions' => '8']);
    [$x, $results] = fetch($root, $requests);

    foreach (array_keys($invalid) as $name) {
        check(wayBack($x["inválido {$name}"], $name) === ['Cohortes', '/cohorts'], "DET-006 origen inválido ({$name}): debe caer en Cohortes, " . json_encode(attrs($x["inválido {$name}"], '//a[@data-origin-back]', 'href')));
        check(!str_contains($results["inválido {$name}"]['body'], 'evil.example'), "DET-006 origen inválido ({$name}): no se refleja");
    }
    check(split(wayBack($x['parámetros extra'], 'parámetros extra')[1]) === ['/cohorts/master', ['search' => $hostile]], 'DET-006 origen inválido: solo pasan filtros conocidos');
    check(!str_contains($results['parámetros extra']['body'], '<script>alert(1)') && !str_contains($results['parámetros extra']['body'], 'evil.example'), 'DET-006 origen inválido: valores codificados');
    check(wayBack($x['back texto'], 'back texto') === ['Plan Maestro', '/cohorts/master'], 'DET-006 origen inválido: «back» que no es un arreglo');
    check(wayBack($x['sin permiso'], 'sin permiso') === ['Cohortes', '/cohorts'], 'DET-006 permiso: admisiones no puede abrir el Plan Maestro');

    // ─── DET-006: the origin survives the actions of the detail ────────────
    $id = '/cohorts/' . MAIN;
    $gone = '/cohorts/' . CANCELLED;
    check(attrs($x['detalle con origen'], "//main//a[contains(@href, '/edit')]", 'href') === ["{$gone}/edit{$suffix}"], 'DET-006 edición: enlace Editar');
    check(attrs($x['detalle con origen'], '//main//form', 'action') === [$gone . $suffix, "{$gone}/status{$suffix}", "{$gone}/comments{$suffix}"], 'DET-006 acciones: eliminar, estado y comentar conservan el origen ' . json_encode(attrs($x['detalle con origen'], '//main//form', 'action')));
    check(attrs($x['editar'], '//main//form', 'action') === [$id . $suffix], 'DET-006 edición: formulario');
    check(attrs($x['editar'], "//main//a[starts-with(@href, '/cohorts')]", 'href') === [$id . $suffix, '/cohorts/master?' . http_build_query($kept['back']), $id . $suffix], 'DET-006 edición: Ver detalle, regreso y Cancelar');
    check(attrs($x['editar sin origen'], "//main//a[starts-with(@href, '/cohorts')]", 'href') === [$id, '/cohorts', $id], 'DET-006 edición sin origen');
    foreach (['guardar' => $id . $b2b, 'guardar con error' => "{$id}/edit{$suffix}", 'comentar' => $id . $suffix, 'cancelar' => $id . $suffix,
              'eliminar sin código' => '/cohorts/' . CANCELLED . $suffix, 'guardar origen externo' => $id] as $key => $location) {
        check($results[$key]['location'] === $location, "DET-006 redirección ({$key}): " . json_encode($results[$key]['location']));
    }
    check($results['cancelar']['cohort']['training_status'] === 'cancelled', 'DET-005: cancelar sigue funcionando');
    $saved = $results['guardar']['cohort'];
    check((int) $saved['b2b_admissions'] === 7 && $saved['start_date'] === '2026-03-02', 'DET-006: los filtros del origen no se guardan en la cohorte ' . json_encode($saved));
}

/** Copies what the pages and checks need, so mutants never touch the repository. */
function copyApp(): string
{
    $target = str_replace('\\', '/', sys_get_temp_dir()) . '/ui_detail_' . bin2hex(random_bytes(6));
    foreach (['app', 'routes', 'public/assets/css'] as $folder) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(REPO . '/' . $folder, FilesystemIterator::SKIP_DOTS));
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

/** Message of the check that fails with the mutant applied to its own copy; null if it survives. */
function mutantFailure(string $name): ?string
{
    [$file, $search, $replace, , $expected] = MUTANTS[$name];
    $group = match (true) {
        !str_starts_with($expected, 'DET-006') => 'detail',
        in_array($expected, ['DET-006 enlaces', 'DET-006 regreso'], true) => 'views',
        default => 'origin',
    };
    $copy = copyApp();
    try {
        $patched = str_replace($search, $replace, str_replace("\r\n", "\n", (string) file_get_contents("{$copy}/{$file}")), $count);
        if ($count !== 1) {
            return "FAIL: mutant not applied ({$count} matches)";
        }
        file_put_contents("{$copy}/{$file}", $patched);
        GROUPS[$group]($copy);
        return null;
    } catch (RuntimeException $e) {
        return $e->getMessage();
    } finally {
        removeCopy($copy);
    }
}

date_default_timezone_set('UTC');
foreach (GROUPS as $checks) {
    $checks(str_replace('\\', '/', (string) realpath(REPO)));
}

// ─── Mutations ───────────────────────────────────────────────────────────
$report = [];
$queue = array_keys(MUTANTS);
$running = [];
while ($queue !== [] || $running !== []) {
    while ($queue !== [] && count($running) < MUTANT_WORKERS) {
        $name = array_shift($queue);
        $file = tempnam(sys_get_temp_dir(), 'uid');
        $running[$name] = [proc_open([PHP_BINARY, __FILE__, '--mutant', $name], [['pipe', 'r'], ['file', $file, 'w'], ['redirect', 1]], $pipes), $file];
    }
    foreach ($running as $name => [$process, $file]) {
        if (!proc_get_status($process)['running']) {
            proc_close($process);
            $report[$name] = (string) file_get_contents($file);
            unlink($file);
            unset($running[$name]);
        }
    }
    usleep(20000);
}
ksort($report);
foreach ($report as $name => $output) {
    [, , , $description, $expected] = MUTANTS[$name];
    $pos = strrpos($output, RESULT_MARKER);
    check($pos !== false, "mutant {$name} did not run: " . substr($output, -600));
    $failure = json_decode(substr($output, $pos + strlen(RESULT_MARKER)), true, 512, JSON_THROW_ON_ERROR);
    check($failure !== null, "mutant {$name} ({$description}) survived");
    check(str_contains($failure, $expected), "mutant {$name} ({$description}) failed for another reason: {$failure}");
    $report[$name] = sprintf('mutación (%s) %s -> el test falla: "%s"', $name, $description, mb_strimwidth(substr($failure, 6), 0, 160, '…'));
}

echo implode("\n", $report), "\n";
echo 'PASS: DET-002/005/006 — milestones on 12 frozen days (before / same / after), no dates, cancelled; workflow on top; way back from 9 views with filters, 10 invalid origins, origin kept on edit, save, comment, status and delete, ' . count(MUTANTS) . " mutants killed (synthetic SQLite).\n";

// ═════════════════════════════════════════════════════════════════════════
//  Child process: each request against a fresh in-memory database.
// ═════════════════════════════════════════════════════════════════════════
function bootDatabase(string $role): PDO
{
    /** SQLite stand-in for the MySQL-only constructs on these pages. */
    $pdo = new class('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]) extends PDO {
        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            $query = preg_replace('/DATE_ADD\((.+?), INTERVAL (:\w+) DAY\)/', "date($1, '+' || $2 || ' days')", $query);
            return parent::prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $query), $options);
        }
    };
    $pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'), 0);
    $pdo->sqliteCreateFunction('FIELD', static fn(?string $value, string ...$list): int => (int) array_search($value, ['', ...$list], true), -1);
    $pdo->sqliteCreateFunction('CURDATE', static fn(): string => date('Y-m-d'), 0);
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
        is_active INTEGER DEFAULT 1, last_login_at TEXT, created_at TEXT, updated_at TEXT);
    CREATE TABLE cohort_comments (id INTEGER PRIMARY KEY AUTOINCREMENT, cohort_id INTEGER, section_id INTEGER,
        user_id INTEGER, category TEXT, body TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE marketing_stages (id INTEGER PRIMARY KEY AUTOINCREMENT, cohort_id INTEGER, stage_name TEXT,
        status TEXT, notes TEXT, risk_notes TEXT, updated_by INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE cohort_marketing_info (cohort_id INTEGER PRIMARY KEY, campaign_status TEXT DEFAULT 'Active');
    CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT, entity_type TEXT,
        entity_id INTEGER, entity_key TEXT, old_values TEXT, new_values TEXT, ip_address TEXT, created_at TEXT);");
    $insert = $pdo->prepare("INSERT INTO cohorts (id, cohort_code, name, start_date, end_date, training_status, total_admission_target,
        b2b_admission_target, b2c_admission_target, bootcamp_type, related_project, assigned_coach, area, assigned_class_schedule)
        VALUES (?, ?, ?, ?, ?, ?, 20, 10, 10, 'Data', ?, ?, 'academic', 'L-V 18:00')");
    $near = static fn(int $days): string => date('Y-m-d', strtotime("{$days} days"));
    foreach ([
        MAIN       => ['MAIN', '2026-03-02', '2026-06-10', 'not_started'],
        NO_DATES   => ['NO_DATES', null, null, 'not_started'],
        CANCELLED  => ['CANCELLED', '2026-03-02', '2026-06-10', 'cancelled'],
        ONLY_START => ['ONLY_START', '2026-03-02', null, 'not_started'],
        RUNNING    => ['RUNNING', $near(-30), $near(30), 'in_progress'],
        SOON       => ['SOON', $near(20), $near(120), 'not_started'],
    ] as $id => [$code, $start, $end, $stored]) {
        $insert->execute([$id, $code, "Cohorte {$code}", $start, $end, $stored, PROJECT, COACH]);
    }
    $pdo->prepare("INSERT INTO users (id, username, email, full_name, role) VALUES (1, 'probe', 'probe@example.test', 'Ñandú Peña', ?)")->execute([$role]);
    $pdo->exec("INSERT INTO cohort_comments (cohort_id, user_id, category, body, created_at) VALUES (1, 1, 'risk', 'Riesgo de prueba', '2026-03-05 10:00:00')");

    $reflection = new ReflectionClass(App\Core\Database::class);
    $db = $reflection->newInstanceWithoutConstructor();
    $reflection->getProperty('pdo')->setValue($db, $pdo);
    $reflection->getProperty('instance')->setValue(null, $db);
    return $pdo;
}

function runBatch(array $specs): void
{
    date_default_timezone_set('UTC');
    require REPO . '/vendor/autoload.php';
    // Prepended: classes always come from APP_ROOT (the mutated copy, if any).
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'App\\')) {
            require APP_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        }
    }, true, true);
    // CLI keeps no headers: record what Controller::redirect() sends.
    eval('namespace App\Core; function header(string $header): void { $GLOBALS["uiHeaders"][] = $header; }');
    (new ReflectionProperty(App\Core\Auth::class, 'booted'))->setValue(null, true);

    $results = [];
    $current = null;
    $pdo = null;
    $collect = static function () use (&$results, &$current, &$pdo): void {
        $body = '';
        while (ob_get_level() > 0) {
            $body = ob_get_clean() . $body;
        }
        $error = error_get_last();
        if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR], true)) {
            $body .= "\nFatal error: " . $error['message'];
        }
        $location = null;
        foreach ($GLOBALS['uiHeaders'] as $header) {
            $location = str_starts_with($header, 'Location: ') ? substr($header, 10) : $location;
        }
        $results[$current] = [
            'status' => http_response_code() ?: 200, // CLI reports false for the implicit 200
            'body' => $body,
            'location' => $location,
            'cohort' => $pdo->query('SELECT b2b_admissions, start_date, training_status FROM cohorts WHERE id = ' . MAIN)->fetch(),
        ];
        $current = null;
    };
    register_shutdown_function(static function () use (&$results, &$current, $collect): void {
        if ($current !== null) {
            $collect(); // the request ended with exit() or an error
        }
        echo RESULT_MARKER, json_encode($results, JSON_INVALID_UTF8_SUBSTITUTE);
    });

    foreach ($specs as $key => $spec) {
        $current = $key;
        $GLOBALS['uiHeaders'] = [];
        $pdo = bootDatabase($spec['role']);
        $name = $spec['name'] ?? 'Ñandú Peña';
        if (isset($spec['name'])) { // the same person as user and as coach
            $pdo->prepare('UPDATE users SET full_name = ?')->execute([$name]);
            $pdo->prepare('UPDATE cohorts SET assigned_coach = ?')->execute([$name]);
        }
        App\Services\CohortStatus::freezeNow($spec['now']);
        // Synthetic session (role '' = guest); authentication itself is outside this test.
        $_SESSION = [
            'user' => ['id' => 1, 'username' => 'probe', 'full_name' => $name, 'email' => 'probe@example.test', 'role' => $spec['role']],
            App\Core\Csrf::SESSION_KEY => 'test-csrf',
        ];
        if ($spec['role'] === '') {
            unset($_SESSION['user']);
        }
        $_SERVER['REQUEST_METHOD'] = $spec['post'] === [] ? 'GET' : 'POST';
        $_SERVER['REQUEST_URI'] = $spec['path'];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        parse_str((string) parse_url($spec['path'], PHP_URL_QUERY), $_GET);
        $_POST = $spec['post'];
        $_REQUEST = $_POST + $_GET;

        ob_start();
        $router = new App\Core\Router();
        require APP_ROOT . '/routes/web.php';
        $router->dispatch();
        $collect();
    }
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
