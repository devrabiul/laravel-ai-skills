<?php

declare(strict_types=1);

/**
 * perf-scan.php: static, read-only scan of a Laravel project for likely performance problems.
 *
 * Usage:
 *   php perf-scan.php [project-root] [--json] [--max-per-rule=40] [--fail-on-findings] [--help]
 *
 * Scans app/, routes/, resources/views/, database/migrations/ (skips vendor/, node_modules/, storage/).
 * Reads composer.lock and ONLY these .env keys: APP_ENV, APP_DEBUG, DB_CONNECTION, QUEUE_CONNECTION,
 * CACHE_STORE, CACHE_DRIVER, SESSION_DRIVER, LOG_LEVEL. No values of other keys are read or printed.
 * No network access, no database access, does not boot the application.
 *
 * Every finding is a LEAD with a confidence level, not proof. Confirm with measurements
 * (query counts, EXPLAIN, timings) before changing code.
 *
 * Exit codes: 0 = scan completed, 1 = findings present and --fail-on-findings given, 2 = usage error.
 */

const ENV_KEYS = ['APP_ENV', 'APP_DEBUG', 'DB_CONNECTION', 'QUEUE_CONNECTION', 'CACHE_STORE', 'CACHE_DRIVER', 'SESSION_DRIVER', 'LOG_LEVEL'];
const SCAN_DIRS = ['app', 'routes', 'resources/views', 'database/migrations'];
const MAX_FILE_BYTES = 1048576;

// Query-ish calls that strongly indicate a database round trip.
const QUERY_IN_LOOP_PATTERNS = [
    '/\b[A-Z][A-Za-z0-9_]*::(?:where[A-Za-z]*|find[A-Za-z]*|query|first[A-Za-z]*|firstOr[A-Za-z]*|count|exists|sum|avg|max|min|pluck|value|get|with|select|latest|oldest|whereHas)\s*\(/',
    '/\bDB::(?:table|select|selectOne|insert|update|delete|statement|scalar)\s*\(/',
    '/->[a-z][A-Za-z0-9_]*\(\)\s*->\s*(?:count|exists|sum|get|first|pluck|latest|where[A-Za-z]*|orderBy)\s*\(/',
];
const WRITE_IN_LOOP_PATTERNS = [
    '/->save\(\s*\)/',
    '/\b[A-Z][A-Za-z0-9_]*::(?:create|updateOrCreate|firstOrCreate|insert|upsert)\s*\(/',
];

function usage(): void
{
    echo "Usage: php perf-scan.php [project-root] [--json] [--max-per-rule=N] [--fail-on-findings]\n";
}

function parseEnvAllowList(string $path): array
{
    $out = [];
    if (!is_file($path)) {
        return $out;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^\s*(?:export\s+)?([A-Z0-9_]+)\s*=\s*(.*)$/', $line, $m) && in_array($m[1], ENV_KEYS, true)) {
            $out[$m[1]] = strtolower(trim(trim($m[2]), "\"'"));
        }
    }
    return $out;
}

function snippet(string $line): string
{
    $line = trim($line);
    $line = (string) preg_replace('/((?:password|secret|token|key)[\'"]?\s*(?:=>|=|:)\s*)([\'"])[^\'"]*\2/i', '$1$2***$2', $line);
    return mb_strlen($line) > 160 ? mb_substr($line, 0, 157) . '...' : $line;
}

function listFiles(string $root): array
{
    $files = [];
    foreach (SCAN_DIRS as $d) {
        $dir = "$root/$d";
        if (!is_dir($dir)) {
            continue;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var SplFileInfo $f */
            $p = $f->getPathname();
            if (!$f->isFile() || !str_ends_with($p, '.php') || $f->getSize() > MAX_FILE_BYTES) {
                continue;
            }
            if (preg_match('#/(vendor|node_modules|storage)/#', $p)) {
                continue;
            }
            $files[] = $p;
        }
    }
    sort($files);
    return $files;
}

/**
 * Returns [startLine, endLine] ranges of loop bodies in a PHP file (foreach/for/while/do),
 * using the tokenizer so braces inside strings/comments are ignored.
 */
function phpLoopRanges(string $code): array
{
    $tokens = @token_get_all($code);
    $ranges = [];
    $n = count($tokens);
    $line = 1;
    $lines = [];
    // pre-compute line of each token
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        $lines[$i] = $line;
        $text = is_array($t) ? $t[1] : $t;
        $line += substr_count($text, "\n");
    }
    $loopTokens = [T_FOREACH, T_FOR, T_WHILE, T_DO];
    $endTokens = [T_FOREACH => T_ENDFOREACH, T_FOR => T_ENDFOR, T_WHILE => T_ENDWHILE];
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if (!is_array($t) || !in_array($t[0], $loopTokens, true)) {
            continue;
        }
        $j = $i + 1;
        if ($t[0] !== T_DO) {
            // skip to matching ')' of the loop header
            while ($j < $n && $tokens[$j] !== '(') {
                $j++;
            }
            $depth = 0;
            for (; $j < $n; $j++) {
                if ($tokens[$j] === '(') {
                    $depth++;
                } elseif ($tokens[$j] === ')') {
                    $depth--;
                    if ($depth === 0) {
                        $j++;
                        break;
                    }
                }
            }
        }
        while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $j++;
        }
        if ($j >= $n) {
            continue;
        }
        if ($tokens[$j] === '{') {
            $depth = 0;
            for ($k = $j; $k < $n; $k++) {
                $tk = $tokens[$k];
                if ($tk === '{' || (is_array($tk) && in_array($tk[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                } elseif ($tk === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $ranges[] = [$lines[$j], $lines[$k]];
                        break;
                    }
                }
            }
        } elseif ($tokens[$j] === ':' && isset($endTokens[$t[0]])) {
            for ($k = $j; $k < $n; $k++) {
                if (is_array($tokens[$k]) && $tokens[$k][0] === $endTokens[$t[0]]) {
                    $ranges[] = [$lines[$j], $lines[$k]];
                    break;
                }
            }
        } else {
            // single-statement loop body: until next ';'
            for ($k = $j; $k < $n; $k++) {
                if ($tokens[$k] === ';') {
                    $ranges[] = [$lines[$j], $lines[$k]];
                    break;
                }
            }
        }
    }
    return $ranges;
}

/** Blade @foreach/@for/@while ranges with loop variable names. */
function bladeLoopRanges(array $lines): array
{
    $stack = [];
    $ranges = [];
    foreach ($lines as $idx => $l) {
        $ln = $idx + 1;
        if (preg_match_all('/@(foreach|forelse|for|while)\s*\((.*)\)/', $l, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $var = null;
                if (preg_match('/\bas\s+(?:\$\w+\s*=>\s*)?\$(\w+)/', $m[2], $vm)) {
                    $var = $vm[1];
                }
                $stack[] = ['type' => $m[1], 'start' => $ln, 'var' => $var];
            }
        }
        if (preg_match_all('/@(endforeach|endforelse|endfor|endwhile)\b/', $l, $em)) {
            foreach ($em[1] as $_) {
                $open = array_pop($stack);
                if ($open) {
                    $ranges[] = [$open['start'], $ln, $open['var']];
                }
            }
        }
    }
    return $ranges;
}

function inRanges(int $line, array $ranges): bool
{
    foreach ($ranges as $r) {
        if ($line > $r[0] && $line <= $r[1]) {
            return true;
        }
        if ($line === $r[0] && $r[0] === $r[1]) {
            return true;
        }
    }
    return false;
}

// ---------- args ----------
$json = false;
$failOn = false;
$maxPerRule = 40;
$root = null;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--json') {
        $json = true;
    } elseif ($a === '--fail-on-findings') {
        $failOn = true;
    } elseif (preg_match('/^--max-per-rule=(\d+)$/', $a, $m)) {
        $maxPerRule = max(1, (int) $m[1]);
    } elseif ($a === '--help' || $a === '-h') {
        usage();
        exit(0);
    } elseif (str_starts_with($a, '-')) {
        fwrite(STDERR, "Unknown option: $a\n");
        usage();
        exit(2);
    } else {
        $root = $a;
    }
}
$root = realpath($root ?? getcwd());
if ($root === false || !is_file("$root/composer.json")) {
    fwrite(STDERR, "Error: pass the Laravel project root (directory containing composer.json).\n");
    exit(2);
}

$findings = [];
$counts = [];
$add = function (string $rule, string $impact, string $confidence, string $title, ?string $file, ?int $line, string $code, string $advice) use (&$findings, &$counts, $maxPerRule, $root): void {
    $counts[$rule] = ($counts[$rule] ?? 0) + 1;
    if ($counts[$rule] > $maxPerRule) {
        return;
    }
    $findings[] = [
        'rule' => $rule, 'impact' => $impact, 'confidence' => $confidence, 'title' => $title,
        'file' => $file !== null ? ltrim(str_replace($root, '', $file), '/') : null,
        'line' => $line, 'code' => $code, 'advice' => $advice,
    ];
};

$env = parseEnvAllowList("$root/.env");
$lock = json_decode((string) @file_get_contents("$root/composer.lock"), true) ?: [];
$prodPkgs = array_column($lock['packages'] ?? [], 'version', 'name');
$devPkgs = array_column($lock['packages-dev'] ?? [], 'version', 'name');
$laravelVersion = $prodPkgs['laravel/framework'] ?? null;
$isProd = ($env['APP_ENV'] ?? '') === 'production';
$dbDriver = $env['DB_CONNECTION'] ?? null;

// ---------- config checks ----------
if ($isProd && in_array($env['APP_DEBUG'] ?? '', ['true', '1'], true)) {
    $add('P100', 'high', 'high', 'APP_DEBUG=true in production', '.env', null, 'APP_DEBUG=true', 'Debug mode adds overhead and leaks data. Set APP_DEBUG=false.');
}
if ($isProd && ($env['QUEUE_CONNECTION'] ?? '') === 'sync') {
    $add('P101', 'medium', 'high', 'QUEUE_CONNECTION=sync in production', '.env', null, 'QUEUE_CONNECTION=sync', 'Queued jobs run inline during the request. Use redis/database/sqs with workers if jobs are slow.');
}
if ($isProd && ($env['LOG_LEVEL'] ?? '') === 'debug') {
    $add('P102', 'low', 'medium', 'LOG_LEVEL=debug in production', '.env', null, 'LOG_LEVEL=debug', 'Debug logging adds I/O on busy apps. Consider info/warning.');
}
foreach (['CACHE_STORE', 'CACHE_DRIVER', 'SESSION_DRIVER'] as $k) {
    if ($isProd && ($env[$k] ?? '') === 'file') {
        $add('P103', 'low', 'low', "$k=file in production", '.env', null, "$k=file", 'File stores are per-server and slow on network disks. For multi-server or high traffic use redis/memcached/database.');
    }
}
foreach (['barryvdh/laravel-debugbar', 'laravel/telescope'] as $p) {
    if (isset($prodPkgs[$p])) {
        $add('P104', 'medium', 'medium', "$p installed as a production dependency", 'composer.json', null, $p, 'Recording tools add per-request overhead. Move to require-dev or make sure they are disabled/filtered in production.');
    }
}
if ($isProd && !is_file("$root/bootstrap/cache/config.php")) {
    $add('P105', 'medium', 'low', 'Configuration is not cached (APP_ENV=production)', 'bootstrap/cache/config.php', null, '(absent)', 'If this checkout is the production server, run `php artisan optimize` during deploy. Ignore for local copies.');
}

// ---------- code scan ----------
$files = listFiles($root);
$hasLazyGuard = false;
$migrationText = '';
$fkColumns = []; // column => [file, line, code]

// Pre-pass: relation names that are eager loaded somewhere (with(), load(), loadMissing(), $with).
// Used to suppress Blade lazy-load leads for relations the project already eager loads.
$eagerLoaded = [];
foreach ($files as $file) {
    if (str_ends_with($file, '.blade.php')) {
        continue;
    }
    $src = (string) file_get_contents($file);
    if (preg_match_all('/(?:->|::)(?:with|load|loadMissing|withWhereHas)\(\s*(\[[^\]]*\]|[^)]*)\)|\$with\s*=\s*(\[[^\]]*\])/', $src, $wm, PREG_SET_ORDER)) {
        foreach ($wm as $w) {
            $args = ($w[1] ?? '') . ' ' . ($w[2] ?? '');
            if (preg_match_all('/[\'"]([a-zA-Z_][\w]*)(?:[.:][^\'"]*)?[\'"]/', $args, $nm)) {
                foreach ($nm[1] as $rel) {
                    $eagerLoaded[$rel] = true;
                }
            }
        }
    }
}

foreach ($files as $file) {
    $code = (string) file_get_contents($file);
    $lines = preg_split('/\R/', $code) ?: [];
    $isBlade = str_ends_with($file, '.blade.php');
    $isMigration = str_contains($file, '/database/migrations/');
    $isHttp = str_contains($file, '/app/Http/') || str_contains($file, '/app/Livewire/');

    if (preg_match('/preventLazyLoading|shouldBeStrict|automaticallyEagerLoadRelationships/', $code)) {
        $hasLazyGuard = true;
    }

    $loopRanges = $isBlade ? bladeLoopRanges($lines) : phpLoopRanges($code);

    if ($isMigration) {
        $migrationText .= "\n" . $code;
    }

    foreach ($lines as $idx => $l) {
        $ln = $idx + 1;
        $trim = ltrim($l);
        if ($trim === '' || str_starts_with($trim, '//') || str_starts_with($trim, '*') || str_starts_with($trim, '#')) {
            continue;
        }

        // P001: query inside loop
        if ($loopRanges && inRanges($ln, $loopRanges)) {
            foreach (QUERY_IN_LOOP_PATTERNS as $re) {
                if (preg_match($re, $l)) {
                    $add('P001', 'high', 'medium', 'Database query inside a loop (possible N+1)', $file, $ln, snippet($l),
                        'Load the data once before the loop (with()/withCount()/whereIn()->get()->keyBy()) and confirm with a query count.');
                    break;
                }
            }
            foreach (WRITE_IN_LOOP_PATTERNS as $re) {
                if (preg_match($re, $l)) {
                    $add('P002', 'medium', 'low', 'Per-row write inside a loop', $file, $ln, snippet($l),
                        'For large loops consider chunked insert()/upsert() or a single query update; note these skip model events, casts and mutators.');
                    break;
                }
            }
        }

        // P003: collection-side work after loading all rows
        if (preg_match('/->get\(\)\s*->\s*(count|isEmpty|isNotEmpty|first|sum|avg|pluck|where|filter|take|sortBy|sortByDesc|unique)\s*\(/', $l, $m)) {
            $add('P003', 'medium', 'high', "->get()->{$m[1]}() loads every row before {$m[1]}", $file, $ln, snippet($l),
                'Do it in SQL: ->count(), ->exists(), ->first(), ->sum(), ->pluck(), ->where(), ->orderBy()->limit().');
        }
        if (preg_match('/\bcount\(\s*[^;]*->get\(\)\s*\)/', $l)) {
            $add('P003', 'medium', 'high', 'count(...->get()) loads every row to count them', $file, $ln, snippet($l), 'Use ->count() on the query.');
        }

        // P004: Model::all()
        if (!$isMigration && preg_match('/\b([A-Z][A-Za-z0-9_]*)::all\(\)/', $l, $m) && !in_array($m[1], ['Arr', 'Collection', 'Request', 'Session', 'Cache', 'Config', 'Route'], true)) {
            $add('P004', 'medium', 'medium', "{$m[1]}::all() loads the entire table", $file, $ln, snippet($l),
                'Fine for small lookup tables. Otherwise paginate, filter, select columns, or iterate with chunkById()/lazyById().');
        }

        // P005: random ordering
        if (preg_match('/inRandomOrder\(|orderByRaw\(\s*[\'"]\s*RAND\(|ORDER BY RAND\(/i', $l)) {
            $add('P005', 'medium', 'medium', 'Random ordering sorts the whole result set', $file, $ln, snippet($l),
                'On large tables pick random IDs/ranges or precompute samples. Measure first.');
        }

        // P006: leading wildcard LIKE
        if (preg_match('/[\'"]\s*(?:i?like)\s*[\'"]\s*,\s*["\']%|LIKE\s+[\'"]%/i', $l)) {
            $add('P006', 'low', 'medium', 'Leading-wildcard LIKE cannot use a B-tree index', $file, $ln, snippet($l),
                'Acceptable on small tables. For search on large tables use a full-text index (whereFullText), Scout, or a search engine.');
        }

        // P007: functions on columns
        if (preg_match('/(?:->|::)(whereDate|whereYear|whereMonth|whereDay|whereTime)\s*\(/', $l, $m)) {
            $add('P007', 'low', 'medium', "{$m[1]}() wraps the column in a function (index not usable)", $file, $ln, snippet($l),
                'On large tables use a range on the raw column: where(col, ">=", $start)->where(col, "<", $end).');
        }

        // P008: uncapped per_page
        if (preg_match('/(?:paginate|simplePaginate|cursorPaginate)\(\s*(?:\$request->(?:input|get|query|integer)\(|request\()/', $l)) {
            $add('P008', 'medium', 'high', 'Page size taken directly from the request', $file, $ln, snippet($l),
                'Cap it: min($request->integer("per_page", 20), 100). Uncapped values allow huge queries.');
        }

        // P009: sleep in request code
        if ($isHttp && preg_match('/\b(?:u?sleep)\s*\(/', $l)) {
            $add('P009', 'medium', 'medium', 'sleep() in HTTP/Livewire code blocks a PHP worker', $file, $ln, snippet($l), 'Move waiting/retry logic to a queued job.');
        }

        // P010: synchronous HTTP in request path without timeout on the same line
        if ($isHttp && preg_match('/Http::(?:get|post|put|patch|delete|send|withHeaders|withToken|acceptJson|asJson)\s*\(/', $l) && !preg_match('/timeout\s*\(/', $l)) {
            $add('P010', 'low', 'low', 'External HTTP call in the request path (no timeout on this line)', $file, $ln, snippet($l),
                'The default client timeout is 30 seconds. Set ->timeout()/->connectTimeout(), and consider queueing or caching the call.');
        }

        // P011: rememberForever
        if (preg_match('/Cache::(?:[a-z]+\([^)]*\)->)?rememberForever\(/', $l)) {
            $add('P011', 'low', 'low', 'Cache::rememberForever(): confirm an invalidation path exists', $file, $ln, snippet($l),
                'Without explicit invalidation the value never refreshes. Make sure writes forget/version the key (after commit).');
        }

        // P012: queries in Blade views
        if ($isBlade && preg_match('/\b[A-Z][A-Za-z0-9_]*::(?:where[A-Za-z]*|find[A-Za-z]*|all|query|count|first|with|latest)\s*\(/', $l) && !preg_match('/\b(?:Str|Arr|Route|Auth|Gate|Js|Vite|Number|Carbon|Illuminate)::/', $l)) {
            $add('P012', 'medium', 'medium', 'Database query in a Blade view', $file, $ln, snippet($l),
                'Load data in the controller/component (with eager loading) so query counts are visible and testable.');
        }

        // P013: Blade possible lazy-loading of the loop variable
        if ($isBlade && $loopRanges) {
            foreach ($loopRanges as [$s, $e, $var]) {
                if ($var && $ln > $s && $ln <= $e) {
                    preg_match_all('/\$' . preg_quote($var, '/') . '->([a-z][A-Za-z0-9_]*)(?:\(\))?->(?!format\(|diff|toDateString|isoFormat|timezone|copy\(|value\b)[a-zA-Z_]/', $l, $mm);
                    foreach (array_unique($mm[1]) as $rel) {
                        if (isset($eagerLoaded[$rel]) || in_array($rel, ['created_at', 'updated_at', 'deleted_at', 'published_at', 'pivot'], true)) {
                            continue;
                        }
                        $add('P013', 'medium', 'low', "Possible lazy load of \${$var}->{$rel} inside @foreach", $file, $ln, snippet($l),
                            "If {$rel} is a relation, eager load it where the collection is queried (with('{$rel}')). Ignore if it is a cast/attribute object.");
                    }
                }
            }
        }

        // P014: chunk() + update/delete (skips rows)
        if (preg_match('/->chunk\(\s*\d+\s*,/', $l)) {
            $window = implode("\n", array_slice($lines, $idx, 20));
            if (preg_match('/->(?:update|delete)\s*\(/', $window)) {
                $add('P014', 'high', 'medium', 'chunk() combined with update/delete can skip rows', $file, $ln, snippet($l),
                    'When modifying rows matched by the chunked query, use chunkById()/lazyById(). This is a correctness issue, not just speed.');
            }
        }

        // P015: $with on models (always eager loads)
        if (str_contains($file, '/app/Models/') && preg_match('/protected\s+\$with\s*=\s*\[\s*[\'"]/', $l)) {
            $add('P015', 'low', 'low', 'Model $with always eager loads relations', $file, $ln, snippet($l),
                'Every query on this model loads these relations. Fine if almost always needed; otherwise use with() per query.');
        }

        // FK columns in migrations (for P016)
        if ($isMigration && preg_match('/->(?:foreignId|foreignUuid|foreignUlid)\(\s*[\'"](\w+)[\'"]/', $l, $m)) {
            $fkColumns[$m[1]] ??= [$file, $ln, snippet($l)];
        }
        if ($isMigration && preg_match('/->foreignIdFor\(\s*([A-Za-z\\\\]+)::class\s*(?:,\s*[\'"](\w+)[\'"])?/', $l, $m)) {
            $base = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', substr(strrchr('\\' . $m[1], '\\'), 1)));
            $fkColumns[$m[2] ?? ($base . '_id')] ??= [$file, $ln, snippet($l)];
        }
    }
}

if (!$hasLazyGuard && is_dir("$root/app/Models")) {
    $add('P020', 'low', 'medium', 'Lazy-loading protection not enabled', 'app/Providers/AppServiceProvider.php', null, '(not found in app/)',
        'Add Model::preventLazyLoading(! app()->isProduction()) in AppServiceProvider::boot() to surface N+1 queries in local/testing.');
}

// P016: PostgreSQL FK columns without an index
if ($dbDriver === 'pgsql') {
    foreach ($fkColumns as $col => [$f, $ln, $c]) {
        $indexed = preg_match('/(?:index|unique|primary)\(\s*\[?[^)]*[\'"]' . preg_quote($col, '/') . '[\'"]/', $migrationText)
            || preg_match('/[\'"]' . preg_quote($col, '/') . '[\'"]\)[^;]*->(?:index|unique)\(/', $migrationText)
            || preg_match('/(?:morphs|nullableMorphs)\(/', $c);
        if (!$indexed) {
            $add('P016', 'medium', 'medium', "PostgreSQL does not index foreign key column '$col' automatically", $f, $ln, $c,
                'If this column is used in joins/whereHas/deletes of the parent, add an index (verify with EXPLAIN). MySQL InnoDB creates FK indexes automatically.');
        }
    }
}

// ---------- output ----------
$order = ['high' => 0, 'medium' => 1, 'low' => 2];
usort($findings, fn ($a, $b) => [$order[$a['impact']], $a['rule'], $a['file'], $a['line']] <=> [$order[$b['impact']], $b['rule'], $b['file'], $b['line']]);
$truncated = array_filter($counts, fn ($c) => $c > $maxPerRule);

$result = [
    'project_root' => $root,
    'laravel_version' => $laravelVersion,
    'env' => $env,
    'files_scanned' => count($files),
    'findings_total' => array_sum($counts),
    'findings' => $findings,
    'truncated_rules' => $truncated,
    'disclaimer' => 'Static heuristics. Each finding is a lead to verify with measurements, not proof of a problem.',
];

if ($json) {
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
} else {
    echo "Laravel performance scan (static, read-only)\n";
    echo "Project: $root\nLaravel: " . ($laravelVersion ?? 'unknown') . " | DB: " . ($dbDriver ?? 'unknown') . " | APP_ENV: " . ($env['APP_ENV'] ?? 'unknown') . "\n";
    echo "Files scanned: " . count($files) . " | Findings: " . array_sum($counts) . "\n";
    if (!$findings) {
        echo "\nNo heuristic findings. This does not prove the app is fast: measure the slow paths.\n";
    }
    foreach ($findings as $f) {
        $loc = $f['file'] . ($f['line'] ? ':' . $f['line'] : '');
        echo "\n[{$f['rule']}] impact={$f['impact']} confidence={$f['confidence']}  {$f['title']}\n";
        echo "  at:     $loc\n";
        echo "  code:   {$f['code']}\n";
        echo "  advice: {$f['advice']}\n";
    }
    foreach ($truncated as $rule => $c) {
        echo "\n($rule: showing $maxPerRule of $c; use --max-per-rule to see more)\n";
    }
    echo "\n{$result['disclaimer']}\n";
}
exit($failOn && $findings ? 1 : 0);
