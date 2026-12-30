<?php
declare(strict_types=1);

// ACC-001 / GLB-001 / GLB-003 regression on every view.
//  - The footer is the last block of the main column, and the markup is balanced (an
//    extra </div> in one view pushed the footer to the right of the content).
//  - Reportes is hidden: 404 for every role and no link to it anywhere.
//  - Visible texts keep their accents: text, title, placeholder, aria-label, alt and
//    confirmation messages of the rendered pages, plus every message in the source
//    (empty states, validation, JS) that a render does not reach.
//  - Avatar initials keep Á, É, Ó and Ñ (they came out as «�») and are uppercase.
//  - Mutation testing: each mutant is a patched COPY of the code in a temp folder.
// Pages are rendered by "ui_cohort_detail.php --page": real Router, synthetic SQLite in
// memory, never loads .env or an operational database.
// Run: php tests/ui_global_texts.php

const RENDERER = __DIR__ . '/ui_cohort_detail.php';
const RESULT_MARKER = '@@UIDETAIL@@';
const REPO = __DIR__ . '/..';
const PARALLEL = 8;

/** Views per role; '' is a visitor. */
const VIEWS = [
    'admin' => ['/', '/cohorts', '/cohorts?search=zzz', '/cohorts/master', '/cohorts/finance', '/cohorts/create', '/cohorts/import',
                '/cohorts/1', '/cohorts/3', '/cohorts/1/edit', '/cohorts/1/marketing', '/marketing', '/alerts', '/coaches',
                '/users', '/users/create', '/users/1/edit', '/admin/audit-log', '/admin/health', '/account'],
    'admissions_b2b' => ['/cohorts', '/cohorts/1/edit', '/alerts', '/account'],
    'admissions_b2c' => ['/cohorts', '/account'],
    'finance'        => ['/cohorts/master', '/cohorts/finance', '/account'],
    'marketing'      => ['/marketing', '/cohorts/master', '/account'],
    ''               => ['/login', '/no-existe'],
];
const REPORT_PATHS = ['/reports', '/reports/', '/reports?area=academic', '/reports/export/excel', '/reports/export/pdf', '/reports/export/pdf?mode=preview'];

/** Names whose initials need the multibyte functions: name => [user initials, coach initial]. */
const NAMES = [
    'Álvaro Núñez'  => ['ÁN', 'Á'],
    'élida ñurinda' => ['ÉÑ', 'É'],
    'óscar'         => ['Ó', 'Ó'],
    'Ñandú Ávila'   => ['ÑÁ', 'Ñ'],
];
/** Views with initials => class of the avatar. */
const AVATARS = ['/account' => 'account-avatar', '/users' => 'users-avatar', '/coaches' => 'coach-avatar-sm'];

/** Words that always need an accent or ñ; "-cion", "-sion", "-xion" and "-stion" endings are covered by the rule. */
const WORDS = 'academic[ao]s?|analisis|analitic[ao]s?|anos?|areas?|auditoria|aun|bitacora|busquedas?|categorias?|codigos?|contrasenas?|critic[ao]s?'
    . '|deberias?|despues|diagnosticos?|dias?|economic[ao]s?|espanol|estadisticas?|graficas?|historic[ao]s?|invalid[ao]s?|lineas?|mas|maxim[ao]s?|menu'
    . '|metodos?|minim[ao]s?|movil(?:es)?|numeros?|ocurrio|paginas?|proximamente|proxim[ao]s?|rapid[ao]s?|segun|semaforos?|tamanos?|tambien|tecnic[ao]s?'
    . '|telefonos?|todavia|ultim[ao]s?|valid[oa]s|valido|vaci[ao]s?|(?!sessions?\b)[a-z]+(?:c|s|x|st)ion';

/** Source strings without accents on purpose: [file, string, reason]. */
const EXCEPTIONS = [
    ['app/Controllers/CohortController.php', 'Dias', 'encabezado de CSV y XLSX: puede leerse por nombre (Power BI)'],
    ['app/Services/CohortService.php', 'en ejecucion', 'valor que se acepta al leer estados, no se muestra'],
    ['public/assets/js/app.js', "'question'", 'nombre de un ícono de SweetAlert2'],
];

/** Mutants: [file, search => replacement, what it breaks, expected failing check, page to render or null = source scan, name of the person]. */
const MUTANTS = [
    'a' => ['app/Views/account/profile.php', ["<div class=\"kodigo-card__body\">\n                <form method=\"POST\" action=\"/account/password\"" => '<form method="POST" action="/account/password"'],
        'Mi cuenta vuelve a cerrar un </div> de más', 'ACC-001', '/account'],
    'b' => ['app/Views/layouts/main.php', ["        </main>\n" => '', "/partials/footer.php'; ?>\n" => "/partials/footer.php'; ?>\n        </main>\n"],
        'el footer queda dentro del contenido', 'ACC-001', '/cohorts'],
    'c' => ['routes/web.php', ['/* GLB-001' => '// GLB-001', "   rutas, los enlaces" => '// ', "   'hidden' en" => '// ', "'reports.export.pdf');\n*/" => "'reports.export.pdf');"],
        'la ruta de Reportes vuelve a responder', 'GLB-001 ruta', '/reports'],
    'd' => ['app/Views/partials/sidebar.php', ["<?php /* GLB-001: Reportes oculto; se retomará después.\n            if" => '<?php if', "<span>Reportes</span>\n                </a>\n            </li>\n            <?php endif; */ ?>" => "<span>Reportes</span>\n                </a>\n            </li>\n            <?php endif; ?>"],
        'Reportes vuelve al menú lateral', 'GLB-001 enlace', '/cohorts'],
    'e' => ['app/Views/dashboard/index.php', ['<?php /* GLB-001: Reportes oculto; se retomará después. ?>' => '', "<?php */ ?>\n" => "\n"],
        'Reportes vuelve a Acciones rápidas', 'GLB-001 enlace', '/'],
    'f' => ['app/Views/dashboard/index.php', ['Acciones rápidas' => 'Acciones rapidas'],
        'un título pierde la tilde', 'GLB-003 texto', '/'],
    'g' => ['app/Views/partials/sidebar.php', ['aria-label="Colapsar menú"' => 'aria-label="Colapsar menu"'],
        'un aria-label pierde la tilde', 'GLB-003 texto', '/cohorts'],
    'h' => ['app/Views/auth/login.php', ['placeholder="Contraseña"' => 'placeholder="Contrasena"'],
        'un placeholder pierde la eñe', 'GLB-003 texto', '/login'],
    'i' => ['app/Services/CohortService.php', ['Usa una acción controlada' => 'Usa una accion controlada'],
        'un mensaje del servidor pierde la tilde', 'GLB-003 código', null],
    'j' => ['public/assets/js/cohorts-import.js', ['tamaño máximo' => 'tamano maximo'],
        'un mensaje de JavaScript pierde la tilde', 'GLB-003 código', null],
    'k' => ['app/Views/errors/403.php', ['esta sección' => 'esta seccion'],
        'la página 403 pierde la tilde', 'GLB-003 código', null],
    'l' => ['app/Views/account/profile.php', ["mb_substr(\$nameParts[0] ?? 'U', 0, 1, 'UTF-8')" => "substr(\$nameParts[0] ?? 'U', 0, 1)"],
        'Mi cuenta corta la inicial por bytes', 'iniciales', '/account', 'Ñandú Ávila'],
    'm' => ['app/Views/users/index.php', ["mb_substr(\$parts[1] ?? '', 0, 1, 'UTF-8')" => "substr(\$parts[1] ?? '', 0, 1)"],
        'Usuarios corta la segunda inicial por bytes', 'iniciales', '/users', 'Ñandú Ávila'],
    'n' => ['app/Views/coaches/calendar.php', ["mb_substr(\$name !== '' ? \$name : 'C', 0, 1, 'UTF-8')" => "substr(\$name !== '' ? \$name : 'C', 0, 1)"],
        'Coaches corta la inicial por bytes', 'iniciales', '/coaches', 'Álvaro Núñez'],
    'o' => ['app/Views/account/profile.php', ['mb_strtoupper(' => 'strtoupper(', "'', 0, 1, 'UTF-8'), 'UTF-8')" => "'', 0, 1, 'UTF-8'))"],
        'Mi cuenta deja la inicial en minúscula', 'iniciales', '/account', 'óscar'],
    'p' => ['app/Views/users/index.php', ['mb_strtoupper(' => 'strtoupper(', "'', 0, 1, 'UTF-8'), 'UTF-8')" => "'', 0, 1, 'UTF-8'))"],
        'Usuarios deja las iniciales en minúscula', 'iniciales', '/users', 'élida ñurinda'],
    'q' => ['app/Views/coaches/calendar.php', ['mb_strtoupper(' => 'strtoupper(', "'C', 0, 1, 'UTF-8'), 'UTF-8')" => "'C', 0, 1, 'UTF-8'))"],
        'Coaches deja la inicial en minúscula', 'iniciales', '/coaches', 'óscar'],
];

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
}

/**
 * One child per page: the views declare functions, so they cannot share a process.
 *
 * @param array<string, array{0: string, 1: string, 2: string, 3?: ?string}> $requests key => [root, role, path, name]
 * @return array<string, array{status: int, body: string}>
 */
function render(array $requests): array
{
    $results = [];
    $running = [];
    while ($requests !== [] || $running !== []) {
        while ($requests !== [] && count($running) < PARALLEL) {
            $key = array_key_first($requests);
            [$root, $role, $path] = $requests[$key];
            $name = $requests[$key][3] ?? null;
            unset($requests[$key]);
            $specs = [$key => ['path' => $path, 'role' => $role, 'now' => null, 'post' => [], 'name' => $name]];
            $file = tempnam(sys_get_temp_dir(), 'uig');
            $running[$key] = [proc_open([PHP_BINARY, RENDERER, '--page', base64_encode(json_encode(compact('root', 'specs')))], [['pipe', 'r'], ['file', $file, 'w'], ['redirect', 1]], $pipes), $file];
        }
        foreach ($running as $key => [$process, $file]) {
            if (proc_get_status($process)['running']) {
                continue;
            }
            proc_close($process);
            $output = (string) file_get_contents($file);
            unlink($file);
            unset($running[$key]);
            $pos = strrpos($output, RESULT_MARKER);
            check($pos !== false, "no result for {$key}: " . substr($output, -600));
            $results[$key] = json_decode(substr($output, $pos + strlen(RESULT_MARKER)), true, 512, JSON_THROW_ON_ERROR)[$key];
            check(!preg_match('/(Fatal error|Warning|Notice|Deprecated):/', $results[$key]['body']), "PHP error in {$key}: " . substr($results[$key]['body'], -600));
        }
        usleep(5000);
    }
    return $results;
}

function dom(string $html): DOMXPath
{
    $previous = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8"><body>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($dom);
}

/** First badly nested tag of the page, or null. */
function unbalanced(string $html): ?string
{
    $html = preg_replace('#<!--.*?-->|<(script|style|textarea)\b.*?</\1>#s', '', $html);
    preg_match_all('#<(/?)([a-z][a-z0-9]*)\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>#i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    $open = [];
    foreach ($tags as [[$raw, $offset], [$slash], [$name]]) {
        if (in_array($name, ['area', 'br', 'col', 'hr', 'img', 'input', 'link', 'meta'], true)) {
            continue;
        }
        if ($slash === '') {
            $open[] = $name;
        } elseif (array_pop($open) !== $name) {
            return "{$raw} de más tras «" . trim(preg_replace('/\s+/', ' ', substr($html, max(0, $offset - 90), 90))) . '»';
        }
    }
    return $open === [] ? null : 'sin cerrar: ' . implode(', ', $open);
}

/** Texts a person reads or hears; code samples and stored payloads are not interface texts. */
function visibleTexts(string $html): array
{
    $x = dom($html);
    $texts = [];
    foreach ($x->query('//text()[not(ancestor::script or ancestor::style or ancestor::code or ancestor::pre)]'
        . '|//@title|//@placeholder|//@aria-label|//@alt|//@data-bs-title|//@data-bs-original-title|//@*[starts-with(name(), "data-confirm")]') as $node) {
        $texts[] = $node->nodeValue;
    }
    return $texts;
}

/** @return list<string> words without their accent */
function missingAccents(string $text, string $words = WORDS): array
{
    preg_match_all('/(?<![\p{L}\d_$\/.#-])(?:' . $words . ')(?![\p{L}\d_=(\/-])/iu', $text, $m);
    return $m[0];
}

function checkPage(string $key, string $path, array $page, ?string $name = null): void
{
    if (str_starts_with($path, '/reports')) {
        check($page['status'] === 404 && str_contains($page['body'], 'Página no encontrada') && !str_contains($page['body'], 'Análisis de cohortes'), "GLB-001 ruta: {$key} responde {$page['status']}");
        return;
    }
    check($page['status'] === ($path === '/no-existe' ? 404 : 200), "{$key}: status {$page['status']}");
    $x = dom($page['body']);
    if ($name !== null) {
        $expected = NAMES[$name][$path === '/coaches' ? 1 : 0];
        $avatars = $x->query('//*[contains(concat(" ", @class, " "), " ' . AVATARS[$path] . ' ")]');
        check($avatars->length > 0, "iniciales: no hay avatar en {$key}");
        foreach ($avatars as $avatar) {
            $shown = trim($avatar->textContent);
            check($shown === $expected, "iniciales de «{$name}» en {$key}: «{$shown}» en lugar de «{$expected}»");
        }
    }
    check(!str_contains($page['body'], '�'), "carácter roto en {$key}");
    check($x->query('//a[starts-with(@href, "/reports")]')->length === 0 && !preg_match('/>\s*Reportes\s*</', $page['body']), "GLB-001 enlace a Reportes en {$key}");
    $error = unbalanced($page['body']);
    check($error === null, "ACC-001 HTML mal cerrado en {$key}: {$error}");
    if (!in_array($path, ['/login', '/no-existe'], true)) {
        check($x->query('//footer')->length === 1
            && $x->query('//div[@id="main-content"]/*[last()][self::footer]')->length === 1
            && $x->query('//div[@id="main-content"]/footer/preceding-sibling::*[1][self::main]')->length === 1, "ACC-001 el footer no es el último bloque de la columna principal en {$key}");
        // No menu heading without options under it (Analítica used to hold Reportes).
        check($x->query('//nav[@id="sidebar"]//li[contains(@class, "nav-section-label")][not(following-sibling::li[1][contains(@class, "nav-item")])]')->length === 0, "GLB-001 enlace: título de menú vacío en {$key}");
    }
    foreach (visibleTexts($page['body']) as $text) {
        $found = missingAccents($text);
        check($found === [], "GLB-003 texto sin tilde en {$key}: «" . implode('», «', $found) . '» en «' . trim(preg_replace('/\s+/u', ' ', $text)) . '»');
    }
}

/** Messages in the code, whether or not a page shows them. */
function checkSource(string $root): int
{
    $used = [];
    $count = 0;
    // As a bare string "area" is the column and the field name; the pages cover the visible label.
    $words = str_replace('|areas?', '', WORDS);
    $files = [];
    foreach (['app', 'public/assets/js'] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$folder}", FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
        }
    }
    foreach ($files as $file) {
        $code = (string) file_get_contents("{$root}/{$file}");
        $strings = [];
        if (str_ends_with($file, '.php')) {
            $html = '';
            $tokens = array_values(array_filter(token_get_all($code), static fn($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
            foreach ($tokens as $i => $token) {
                $isKey = is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === T_DOUBLE_ARROW; // array keys are never shown
                if (is_array($token) && $token[0] === T_INLINE_HTML) {
                    $html .= $token[1] . ' ';
                } elseif (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) && !$isKey) {
                    $strings[] = trim($token[1], '\'"');
                }
            }
            $strings = [...$strings, ...($html === '' ? [] : visibleTexts($html))];
        } elseif (str_ends_with($file, '.js') && !str_contains($file, 'bootstrap')) {
            preg_match_all('/\'(?:[^\'\\\\\n]|\\\\.)*\'|"(?:[^"\\\\\n]|\\\\.)*"|`[^`]*`/', preg_replace('#^\s*(//|\*|/\*).*$#m', '', $code), $m);
            $strings = $m[0];
        }
        foreach ($strings as $string) {
            $count++;
            foreach (EXCEPTIONS as $i => [$inFile, $text]) {
                if ($inFile === $file && $text === $string) {
                    $used[$i] = true;
                    continue 2;
                }
            }
            $found = missingAccents($string, $words);
            check($found === [], "GLB-003 código sin tilde en {$file}: «" . implode('», «', $found) . '» en «' . mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $string)), 0, 120, '…') . '»');
        }
    }
    check(count($used) === count(EXCEPTIONS), 'GLB-003 excepciones que ya no hacen falta: revisar EXCEPTIONS');
    return $count;
}

/** Copies what the checks need, so mutants never touch the repository. */
function copyApp(): string
{
    $target = str_replace('\\', '/', sys_get_temp_dir()) . '/ui_texts_' . bin2hex(random_bytes(6));
    foreach (['app', 'routes', 'public/assets/js'] as $folder) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(REPO . '/' . $folder, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $to = $target . '/' . $folder . '/' . $files->getSubPathname();
            is_dir(dirname($to)) || mkdir(dirname($to), 0777, true);
            copy($file->getPathname(), $to);
        }
    }
    return $target;
}

/** Only ever called with a folder created by copyApp(). */
function removeCopy(string $folder): void
{
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($folder);
}

// The word list itself: catches the reported words, ignores correct ones and technical names.
foreach (['Informacion', 'Contrasena', 'Bitacora', 'Poblacion', 'Proximos', 'Distribucion', 'Acciones rapidas', 'segun', 'Operacion', 'Analitica', 'Administracion', 'Vision', 'Ultimos', 'dias'] as $word) {
    check(missingAccents("Texto {$word} de prueba") !== [], "la lista no detecta «{$word}»");
}
check(missingAccents('Información, contraseña, días, más, válida; valida estructura; /admin/session-x $dias') === [], 'la lista marca textos correctos');

// ─── Pages of the app and the copies with mutants, in one parallel run ───
$root = str_replace('\\', '/', (string) realpath(REPO));
$requests = [];
foreach (VIEWS as $role => $paths) {
    foreach ([...$paths, ...REPORT_PATHS] as $path) {
        $requests[($role ?: 'visitante') . " {$path}"] = [$root, $role, $path];
    }
}
foreach (array_keys(NAMES) as $name) {
    foreach (array_keys(AVATARS) as $path) {
        $requests["admin {$path} ({$name})"] = [$root, 'admin', $path, $name];
    }
}
$total = count($requests);
$copies = [];
$report = [];
try {
    foreach (MUTANTS as $name => $mutant) {
        [$file, $changes, , , $path] = $mutant;
        $copies[$name] = copyApp();
        $code = str_replace("\r\n", "\n", (string) file_get_contents("{$copies[$name]}/{$file}"));
        foreach ($changes as $search => $replace) {
            check(substr_count($code, $search) === 1, "mutant {$name} not applied (" . substr_count($code, $search) . " matches of {$search})");
            $code = str_replace($search, $replace, $code);
        }
        file_put_contents("{$copies[$name]}/{$file}", $code);
        if ($path !== null) {
            $requests["mutante {$name}"] = [$copies[$name], $path === '/login' ? '' : 'admin', $path, $mutant[5] ?? null];
        }
    }
    $pages = render($requests);

    foreach (array_slice($requests, 0, $total, true) as $key => $request) {
        checkPage($key, $request[2], $pages[$key], $request[3] ?? null);
    }
    $strings = checkSource($root);

    foreach (MUTANTS as $name => $mutant) {
        [, , $description, $expected, $path] = $mutant;
        $failure = null;
        try {
            $path === null ? checkSource($copies[$name]) : checkPage("mutante {$name}", $path, $pages["mutante {$name}"], $mutant[5] ?? null);
        } catch (RuntimeException $e) {
            $failure = $e->getMessage();
        }
        check($failure !== null, "mutant {$name} ({$description}) survived");
        check(str_contains($failure, $expected), "mutant {$name} ({$description}) failed for another reason: {$failure}");
        $report[] = sprintf('mutación (%s) %s -> el test falla: "%s"', $name, $description, mb_strimwidth(substr($failure, 6), 0, 160, '…'));
    }
} finally {
    array_map('removeCopy', $copies);
}

echo implode("\n", $report), "\n";
echo "PASS: ACC-001 / GLB-001 / GLB-003 — {$total} pages (footer last, balanced markup, Reportes 404 for every role and unlinked, accents, avatar initials), {$strings} source texts, " . count(MUTANTS) . " mutants killed (synthetic SQLite).\n";
