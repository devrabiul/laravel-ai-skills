<?php

declare(strict_types=1);

/**
 * Functional tests for the skill helper scripts.
 *
 * Usage: php tests/run-tests.php
 *
 * Runs every script against tests/fixtures/{vulnerable-app,clean-app} and asserts:
 *   - expected findings are detected in the vulnerable fixture
 *   - no high/critical security findings and no N+1 leads in the clean fixture
 *   - fake secrets from fixture .env/config files never appear in any output
 *   - JSON output is valid, exit codes follow the documented contract
 */

$repo = dirname(__DIR__);
$skills = "$repo/skills";
$fx = "$repo/tests/fixtures";
$secretMarkers = ['FIXTURE-SECRET-MUST-NEVER-BE-PRINTED', 'fixture-literal-secret-value', 'FIXTUREFIXTUREFIXTURE'];

$passed = 0;
$failed = 0;

function run(array $cmd): array
{
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($p);
    return [$code, (string) $out, (string) $err];
}

function check(bool $cond, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS  $name\n";
    } else {
        $failed++;
        echo "  FAIL  $name" . ($detail !== '' ? "\n        $detail" : '') . "\n";
    }
}

function rules(array $json): array
{
    return array_values(array_unique(array_column($json['findings'] ?? [], 'rule')));
}

$php = PHP_BINARY;
$scripts = [
    'diagnose' => "$skills/laravel-debugging-expert/scripts/laravel-diagnose.php",
    'logs' => "$skills/laravel-debugging-expert/scripts/log-summary.php",
    'perf' => "$skills/laravel-performance-optimization/scripts/perf-scan.php",
    'security' => "$skills/laravel-security-auditor/scripts/security-scan.php",
];

echo "Secret redaction (all scripts, text + JSON, both fixtures)\n";
foreach (['vulnerable-app', 'clean-app'] as $app) {
    foreach ($scripts as $name => $script) {
        foreach ([[], ['--json']] as $extra) {
            $args = $name === 'logs' ? ["$fx/$app", '--level=debug'] : ["$fx/$app"];
            [$code, $out, $err] = run(array_merge([$php, $script], $args, $extra));
            if ($name === 'logs' && $app === 'clean-app') {
                check($code === 2, "$name exits 2 when no log file exists ($app)", "exit=$code");
                continue;
            }
            $leaks = array_filter($secretMarkers, fn ($s) => str_contains($out . $err, $s));
            check(!$leaks, "$name " . ($extra ? 'json' : 'text') . " output contains no fixture secrets ($app)", implode(', ', $leaks));
        }
    }
}

echo "\nlaravel-diagnose.php\n";
[$code, $out] = run([$php, $scripts['diagnose'], "$fx/vulnerable-app", '--json']);
$j = json_decode($out, true);
check($code === 0 && is_array($j), 'valid JSON, exit 0');
check(($j['laravel']['framework_locked'] ?? null) === 'v11.9.0', 'detects locked Laravel version');
check(($j['structure']['style'] ?? '') === 'laravel-11+ (bootstrap/app.php)', 'detects Laravel 11+ structure');
check(($j['env']['secrets']['DB_PASSWORD'] ?? '') === 'set (value hidden)', 'reports secret presence only');
$flags = implode("\n", array_column($j['flags'] ?? [], 'message'));
check(str_contains($flags, 'APP_DEBUG=true with APP_ENV=production'), 'flags debug in production');
check(str_contains($flags, 'APP_KEY is empty'), 'flags empty APP_KEY');
check(str_contains($flags, 'SESSION_SECURE_COOKIE=true but APP_URL is http://'), 'flags secure cookie over http');
check(str_contains($flags, "queue.default: cached 'redis' vs .env QUEUE_CONNECTION='sync'"), 'detects cached config differing from .env (static read, no execution)');
[$code] = run([$php, $scripts['diagnose'], "$fx/does-not-exist"]);
check($code === 2, 'exit 2 for missing project');

echo "\nlog-summary.php\n";
[$code, $out] = run([$php, $scripts['logs'], "$fx/vulnerable-app", '--json']);
$j = json_decode($out, true);
check($code === 0 && is_array($j), 'valid JSON, exit 0');
$g = $j['groups'] ?? [];
check(($g[0]['count'] ?? 0) === 2 && ($g[0]['exception'] ?? '') === 'Illuminate\\Database\\QueryException', 'groups repeated QueryException (2x) with class name');
check(str_contains($g[0]['app_frame'] ?? '', 'app/Http/Controllers/UserController.php:31'), 'finds first application frame');
$all = json_encode($g);
check(!str_contains($all, 'jane@example.com') && !str_contains($all, 's3cr3t') && !str_contains($all, '203.0.113.9') && !str_contains($all, 'AbCdEfGh'), 'redacts emails, DSN passwords, IPs, bearer tokens');
check(str_contains($all, 'Target class [App\\\\Services\\\\PdfService]'), 'keeps class names in messages');
[$code] = run([$php, $scripts['logs'], "$fx/vulnerable-app", '--level=nope']);
check($code === 2, 'exit 2 for invalid --level');

echo "\nperf-scan.php\n";
[$code, $out] = run([$php, $scripts['perf'], "$fx/vulnerable-app", '--json']);
$j = json_decode($out, true);
check($code === 0 && is_array($j), 'valid JSON, exit 0');
$r = rules($j);
foreach (['P001' => 'query in loop', 'P003' => 'get()->count()', 'P004' => 'Model::all()', 'P005' => 'random order', 'P006' => 'leading wildcard',
    'P007' => 'whereYear', 'P008' => 'uncapped per_page', 'P012' => 'query in Blade', 'P013' => 'Blade lazy load', 'P014' => 'chunk + update',
    'P015' => '$with', 'P016' => 'PostgreSQL FK index', 'P020' => 'no lazy-loading guard', 'P100' => 'debug in prod', 'P101' => 'sync queue', 'P104' => 'debugbar in prod'] as $rule => $label) {
    check(in_array($rule, $r, true), "detects $rule ($label)");
}
$p016 = array_values(array_filter($j['findings'], fn ($f) => $f['rule'] === 'P016'));
check(count($p016) === 1 && str_contains($p016[0]['title'], "'user_id'"), 'P016 skips already-indexed team_id');
$p013 = implode(' ', array_column(array_filter($j['findings'], fn ($f) => $f['rule'] === 'P013'), 'title'));
check(str_contains($p013, 'category') && !str_contains($p013, 'author'), 'P013 suppresses relations eager loaded via $with');
[$code] = run([$php, $scripts['perf'], "$fx/vulnerable-app", '--fail-on-findings']);
check($code === 1, '--fail-on-findings exits 1 when findings exist');
[$code, $out] = run([$php, $scripts['perf'], "$fx/clean-app", '--json']);
$j = json_decode($out, true);
check(($j['findings_total'] ?? -1) === 0, 'clean fixture: zero findings', json_encode(rules($j ?? [])));

echo "\nsecurity-scan.php\n";
[$code, $out] = run([$php, $scripts['security'], "$fx/vulnerable-app", '--json']);
$j = json_decode($out, true);
check($code === 0 && is_array($j), 'valid JSON, exit 0');
$r = rules($j);
foreach (['S001' => 'raw SQL', 'S002' => 'identifier injection', 'S003' => 'unescaped Blade', 'S004' => 'innerHTML', 'S005' => '$guarded = []',
    'S006' => '$request->all()', 'S007' => 'is_admin fillable', 'S008' => 'command injection', 'S010' => 'unserialize', 'S011' => 'SSRF',
    'S012' => 'path traversal', 'S013' => 'client filename', 'S015' => 'open redirect', 'S020' => 'CSRF exclusions', 'S027' => 'phpinfo route',
    'S030' => 'IDOR candidate', 'S100' => 'debug in prod', 'S101' => 'empty APP_KEY', 'S103' => 'bcrypt rounds', 'S104' => '.env not ignored',
    'S107' => 'phpinfo in public', 'S110' => 'EOL Laravel', 'S111' => 'debugbar in prod', 'S120' => 'CORS * + credentials',
    'S121' => 'unanchored CORS pattern', 'S122' => 'http_only false', 'S125' => 'Sanctum no expiry', 'S131' => 'literal config secret'] as $rule => $label) {
    check(in_array($rule, $r, true), "detects $rule ($label)");
}
$s150 = array_values(array_filter($j['findings'], fn ($f) => $f['rule'] === 'S150'));
check(count($s150) === 1 && str_contains($s150[0]['code'], 'values not shown'), 'S150 detects secrets in logs (counts only)');
check(!str_contains($out, 's3cr3t') && !str_contains($out, 'AbCdEfGh') && !str_contains($out, 'jane@example.com'), 'S150 never prints log secret values');
$reach = [];
foreach ($j['findings'] as $f) {
    if (isset($f['reachability'])) {
        $reach[$f['reachability']] = true;
    }
}
check(isset($reach['routed (InvoiceController@show)']), 'reachability: routed method detected');
check(isset($reach['no route found for InvoiceController@import (static check; verify with route:list)']), 'reachability: unrouted method detected');
$idor = array_filter($j['findings'], fn ($f) => $f['rule'] === 'S030');
check(count($idor) === 1, 'S030 flags only show() (methods without ID lookups are skipped)', json_encode(array_column($idor, 'title')));
[$code] = run([$php, $scripts['security'], "$fx/vulnerable-app", '--fail-on=critical']);
check($code === 1, '--fail-on=critical exits 1 on critical findings');
[$code, $out] = run([$php, $scripts['security'], "$fx/vulnerable-app", '--min-severity=high', '--json']);
$j2 = json_decode($out, true);
$sevs = array_unique(array_column($j2['findings'] ?? [], 'severity'));
check(!array_diff($sevs, ['high', 'critical']), '--min-severity=high filters lower severities');
[$code, $out] = run([$php, $scripts['security'], "$fx/clean-app", '--json']);
$j = json_decode($out, true);
check(($j['summary']['critical'] ?? 1) === 0 && ($j['summary']['high'] ?? 1) === 0, 'clean fixture: no high/critical findings', json_encode($j['summary'] ?? null));
check(array_sum($j['summary'] ?? [1]) === 0, 'clean fixture: zero findings', json_encode(rules($j ?? [])));
[$code] = run([$php, $scripts['security'], "$fx/clean-app", '--fail-on=high']);
check($code === 0, '--fail-on=high exits 0 on clean fixture');
[$code] = run([$php, $scripts['security'], '--bogus']);
check($code === 2, 'exit 2 for unknown option');

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
