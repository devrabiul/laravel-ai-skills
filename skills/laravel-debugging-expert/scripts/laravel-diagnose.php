<?php

declare(strict_types=1);

/**
 * laravel-diagnose.php: read-only Laravel environment report for debugging.
 *
 * Usage:
 *   php laravel-diagnose.php [project-root] [--json] [--help]
 *
 * What it does (read-only, no network, no artisan boot, no database access):
 *   - Detects PHP CLI version and relevant extensions
 *   - Reads composer.json / composer.lock: Laravel version and key packages
 *   - Compares composer.lock with vendor/composer/installed.json (drift detection)
 *   - Detects app structure style (Laravel 10 Kernel files vs 11+ bootstrap/app.php)
 *   - Reads ONLY an allow-list of non-secret .env keys; secret keys are reported as set/empty
 *   - Reports framework cache files, storage permissions, storage link, log files
 *   - Prints red flags with explanations
 *
 * It never prints secret values (APP_KEY, passwords, tokens, DSNs, etc.).
 * Exit codes: 0 = report produced, 2 = usage error / not a Laravel project.
 */

const SAFE_ENV_KEYS = [
    'APP_ENV', 'APP_DEBUG', 'APP_URL', 'APP_TIMEZONE', 'APP_LOCALE', 'APP_MAINTENANCE_DRIVER',
    'LOG_CHANNEL', 'LOG_STACK', 'LOG_LEVEL',
    'DB_CONNECTION', 'DB_HOST', 'DB_PORT',
    'SESSION_DRIVER', 'SESSION_LIFETIME', 'SESSION_DOMAIN', 'SESSION_SECURE_COOKIE', 'SESSION_SAME_SITE', 'SESSION_ENCRYPT',
    'CACHE_STORE', 'CACHE_DRIVER', 'QUEUE_CONNECTION', 'BROADCAST_CONNECTION', 'BROADCAST_DRIVER',
    'FILESYSTEM_DISK', 'FILESYSTEM_DRIVER', 'MAIL_MAILER', 'REDIS_CLIENT', 'REDIS_HOST', 'REDIS_PORT',
    'SANCTUM_STATEFUL_DOMAINS', 'OCTANE_SERVER', 'BCRYPT_ROUNDS',
];

const SECRET_ENV_KEYS = [
    'APP_KEY', 'APP_PREVIOUS_KEYS', 'DB_PASSWORD', 'DB_URL', 'DATABASE_URL', 'REDIS_PASSWORD', 'REDIS_URL',
    'MAIL_PASSWORD', 'AWS_SECRET_ACCESS_KEY', 'PUSHER_APP_SECRET', 'REVERB_APP_SECRET',
];

const KEY_PACKAGES = [
    'laravel/framework', 'laravel/sanctum', 'laravel/passport', 'laravel/fortify', 'laravel/jetstream',
    'laravel/breeze', 'laravel/horizon', 'laravel/telescope', 'laravel/pulse', 'laravel/octane',
    'laravel/reverb', 'laravel/scout', 'laravel/cashier', 'laravel/socialite', 'laravel/pail',
    'livewire/livewire', 'livewire/volt', 'inertiajs/inertia-laravel', 'filament/filament',
    'spatie/laravel-permission', 'barryvdh/laravel-debugbar', 'spatie/laravel-ignition',
    'predis/predis', 'doctrine/dbal', 'pestphp/pest', 'phpunit/phpunit', 'larastan/larastan',
];

const RELEVANT_EXTENSIONS = [
    'openssl', 'pdo', 'pdo_mysql', 'pdo_pgsql', 'pdo_sqlite', 'mbstring', 'tokenizer', 'xml', 'ctype',
    'json', 'bcmath', 'fileinfo', 'curl', 'intl', 'zip', 'gd', 'imagick', 'redis', 'pcntl', 'posix',
    'Zend OPcache', 'swoole', 'openswoole',
];

function usage(): void
{
    fwrite(STDOUT, "Usage: php laravel-diagnose.php [project-root] [--json]\n");
    fwrite(STDOUT, "Read-only Laravel environment report. Never prints secret values.\n");
}

function readJson(string $path): ?array
{
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

/** Minimal .env parser. Returns key => raw value (quotes stripped). */
function parseEnv(string $path): array
{
    $out = [];
    if (!is_file($path) || !is_readable($path)) {
        return $out;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (str_starts_with($line, 'export ')) {
            $line = substr($line, 7);
        }
        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }
        $key = trim(substr($line, 0, $pos));
        $val = trim(substr($line, $pos + 1));
        if ($val !== '' && ($val[0] === '"' || $val[0] === "'")) {
            $q = $val[0];
            $end = strpos($val, $q, 1);
            $val = $end === false ? substr($val, 1) : substr($val, 1, $end - 1);
        } else {
            $hash = strpos($val, ' #');
            if ($hash !== false) {
                $val = rtrim(substr($val, 0, $hash));
            }
        }
        $out[$key] = $val;
    }
    return $out;
}

function lockPackages(?array $lock): array
{
    $pkgs = [];
    foreach (['packages' => false, 'packages-dev' => true] as $section => $dev) {
        foreach ($lock[$section] ?? [] as $p) {
            if (isset($p['name'], $p['version'])) {
                $pkgs[$p['name']] = ['version' => $p['version'], 'dev' => $dev];
            }
        }
    }
    return $pkgs;
}

function installedPackages(string $root): ?array
{
    $data = readJson($root . '/vendor/composer/installed.json');
    if ($data === null) {
        return null;
    }
    $list = $data['packages'] ?? $data; // Composer 2 vs 1 format
    $out = [];
    foreach ($list as $p) {
        if (isset($p['name'], $p['version'])) {
            $out[$p['name']] = $p['version'];
        }
    }
    return $out;
}

function majorOf(?string $version): ?int
{
    if ($version === null || !preg_match('/(\d+)\./', ltrim($version, 'v'), $m)) {
        return null;
    }
    return (int) $m[1];
}

function relTime(int $ts): string
{
    $d = time() - $ts;
    if ($d < 3600) {
        return intdiv($d, 60) . ' min ago';
    }
    if ($d < 86400) {
        return intdiv($d, 3600) . ' h ago';
    }
    return intdiv($d, 86400) . ' days ago';
}

function humanBytes(int $b): string
{
    $u = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    $v = (float) $b;
    while ($v >= 1024 && $i < 3) {
        $v /= 1024;
        $i++;
    }
    return round($v, 1) . ' ' . $u[$i];
}

// ---------- argument parsing ----------
$args = array_slice($argv, 1);
$json = false;
$root = null;
foreach ($args as $a) {
    if ($a === '--json') {
        $json = true;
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
$root = rtrim(realpath($root ?? getcwd()) ?: ($root ?? ''), DIRECTORY_SEPARATOR);
if ($root === '' || !is_dir($root)) {
    fwrite(STDERR, "Error: project root not found.\n");
    exit(2);
}
if (!is_file("$root/composer.json")) {
    fwrite(STDERR, "Error: no composer.json in $root. Pass the Laravel project root.\n");
    exit(2);
}

$report = ['project_root' => $root, 'php' => [], 'laravel' => [], 'packages' => [], 'structure' => [],
    'env' => [], 'caches' => [], 'storage' => [], 'logs' => [], 'flags' => []];
$flag = function (string $level, string $msg) use (&$report): void {
    $report['flags'][] = ['level' => $level, 'message' => $msg];
};

// ---------- PHP ----------
$report['php']['cli_version'] = PHP_VERSION;
$report['php']['ini_file'] = php_ini_loaded_file() ?: null;
$report['php']['memory_limit'] = ini_get('memory_limit');
$exts = [];
foreach (RELEVANT_EXTENSIONS as $e) {
    $exts[$e] = extension_loaded($e);
}
$report['php']['extensions'] = $exts;
$report['php']['note'] = 'This is the CLI PHP. PHP-FPM may use a different version, php.ini and extensions.';

// ---------- composer ----------
$composer = readJson("$root/composer.json") ?? [];
$lock = readJson("$root/composer.lock");
$lockPkgs = lockPackages($lock);
$installed = installedPackages($root);

$report['laravel']['php_constraint'] = $composer['require']['php'] ?? null;
$report['laravel']['framework_constraint'] = $composer['require']['laravel/framework'] ?? null;
$report['laravel']['framework_locked'] = $lockPkgs['laravel/framework']['version'] ?? null;
$report['laravel']['framework_installed'] = $installed['laravel/framework'] ?? null;
$major = majorOf($report['laravel']['framework_installed'] ?? $report['laravel']['framework_locked']);
$report['laravel']['major'] = $major;

if (!isset($composer['require']['laravel/framework'])) {
    $flag('warn', 'laravel/framework is not a direct requirement in composer.json; this may not be a Laravel application.');
}
if ($lock === null) {
    $flag('warn', 'composer.lock missing: installs are not reproducible.');
}
if ($installed === null) {
    $flag('error', 'vendor/composer/installed.json missing: dependencies are not installed (run `composer install`).');
}
$support = [10 => 'EOL (security fixes ended 2025-02-04)', 11 => 'EOL (security fixes ended 2026-03-12)',
    12 => 'security fixes only (until 2027-02-24)', 13 => 'supported'];
if ($major !== null) {
    $report['laravel']['support_status'] = $support[$major] ?? 'unknown to this script; check https://laravel.com/docs/master/releases';
    if ($major <= 11) {
        $flag('info', "Laravel $major no longer receives security fixes. Note this in findings; do not upgrade unasked.");
    }
}

foreach (KEY_PACKAGES as $p) {
    if (isset($lockPkgs[$p]) || isset($installed[$p])) {
        $report['packages'][$p] = [
            'locked' => $lockPkgs[$p]['version'] ?? null,
            'installed' => $installed[$p] ?? null,
            'dev' => $lockPkgs[$p]['dev'] ?? null,
        ];
    }
}
if ($installed !== null) {
    $drift = [];
    foreach ($lockPkgs as $name => $info) {
        if (isset($installed[$name]) && $installed[$name] !== $info['version']) {
            $drift[] = "$name (lock {$info['version']}, installed {$installed[$name]})";
        }
    }
    if ($drift) {
        $report['laravel']['lock_vs_vendor_drift'] = array_slice($drift, 0, 20);
        $flag('warn', count($drift) . ' package(s) in vendor/ differ from composer.lock. Run `composer install` to sync (not `composer update`).');
    }
}
foreach (['barryvdh/laravel-debugbar', 'laravel/telescope'] as $p) {
    if (isset($lockPkgs[$p]) && $lockPkgs[$p]['dev'] === false) {
        $flag('info', "$p is a production (non-dev) dependency. Make sure it is disabled or gated in production.");
    }
}

// ---------- structure ----------
$s = [
    'bootstrap_app_with_middleware' => false,
    'bootstrap_app_with_exceptions' => false,
    'http_kernel' => is_file("$root/app/Http/Kernel.php"),
    'exception_handler' => is_file("$root/app/Exceptions/Handler.php"),
    'console_kernel' => is_file("$root/app/Console/Kernel.php"),
    'bootstrap_providers' => is_file("$root/bootstrap/providers.php"),
    'routes_api' => is_file("$root/routes/api.php"),
    'artisan' => is_file("$root/artisan"),
];
if (is_file("$root/bootstrap/app.php")) {
    $bootstrap = (string) file_get_contents("$root/bootstrap/app.php");
    $s['bootstrap_app_with_middleware'] = str_contains($bootstrap, 'withMiddleware');
    $s['bootstrap_app_with_exceptions'] = str_contains($bootstrap, 'withExceptions');
}
$s['style'] = $s['bootstrap_app_with_middleware'] ? 'laravel-11+ (bootstrap/app.php)'
    : ($s['http_kernel'] ? 'laravel-10 (app/Http/Kernel.php)' : 'unknown');
$report['structure'] = $s;
if (!$s['artisan']) {
    $flag('warn', 'No artisan file in project root.');
}

// ---------- env (allow-listed) ----------
$envPath = "$root/.env";
$env = parseEnv($envPath);
$report['env']['file_present'] = is_file($envPath);
$values = [];
foreach (SAFE_ENV_KEYS as $k) {
    if (array_key_exists($k, $env)) {
        $values[$k] = $env[$k];
    }
}
$report['env']['values'] = $values;
$secrets = [];
foreach (SECRET_ENV_KEYS as $k) {
    if (array_key_exists($k, $env)) {
        $secrets[$k] = $env[$k] === '' ? 'empty' : 'set (value hidden)';
    }
}
$report['env']['secrets'] = $secrets;

$appEnv = strtolower($env['APP_ENV'] ?? '');
$isProd = $appEnv === 'production';
$debug = strtolower($env['APP_DEBUG'] ?? '');
if (!$report['env']['file_present']) {
    $flag('info', 'No .env file. Values may come from real environment variables or a cached config.');
}
if (($env['APP_KEY'] ?? '') === '' && $report['env']['file_present']) {
    $flag('error', 'APP_KEY is empty in .env → MissingAppKeyException / encryption failures (unless set by the real environment).');
}
if ($isProd && in_array($debug, ['true', '1'], true)) {
    $flag('error', 'APP_DEBUG=true with APP_ENV=production exposes stack traces and environment details.');
}
if ($isProd && strtolower($env['QUEUE_CONNECTION'] ?? '') === 'sync') {
    $flag('info', 'QUEUE_CONNECTION=sync in production runs jobs inline during requests.');
}
if (isset($env['CACHE_DRIVER']) && !isset($env['CACHE_STORE']) && ($major ?? 0) >= 11) {
    $cacheConfig = is_file("$root/config/cache.php") ? (string) file_get_contents("$root/config/cache.php") : '';
    if (!str_contains($cacheConfig, 'CACHE_DRIVER')) {
        $flag('warn', 'CACHE_DRIVER is set but Laravel 11+ reads CACHE_STORE; the cache driver setting may be ignored.');
    }
}
if (strtolower($env['SESSION_SECURE_COOKIE'] ?? '') === 'true' && str_starts_with(strtolower($env['APP_URL'] ?? ''), 'http://')) {
    $flag('warn', 'SESSION_SECURE_COOKIE=true but APP_URL is http://. Browsers will not send the session cookie over HTTP (419 / login loops).');
}

// ---------- framework caches ----------
$cacheFiles = ['config.php', 'routes-v7.php', 'events.php', 'services.php', 'packages.php'];
foreach ($cacheFiles as $f) {
    $p = "$root/bootstrap/cache/$f";
    $report['caches'][$f] = is_file($p) ? 'present, modified ' . relTime((int) filemtime($p)) : 'absent';
}
if (is_file("$root/bootstrap/cache/config.php")) {
    $cfgTime = (int) filemtime("$root/bootstrap/cache/config.php");
    $envTime = is_file($envPath) ? (int) filemtime($envPath) : 0;
    $flag('info', 'Configuration is cached: .env is NOT read at runtime and env() outside config/ returns null.');
    // Compare a few non-secret cached values with .env WITHOUT executing the cache file (static regex).
    $cached = (string) file_get_contents("$root/bootstrap/cache/config.php");
    $pairs = [
        'QUEUE_CONNECTION' => ['queue', 'default'], 'CACHE_STORE' => ['cache', 'default'], 'CACHE_DRIVER' => ['cache', 'default'],
        'SESSION_DRIVER' => ['session', 'driver'], 'DB_CONNECTION' => ['database', 'default'], 'APP_ENV' => ['app', 'env'],
        'LOG_CHANNEL' => ['logging', 'default'], 'MAIL_MAILER' => ['mail', 'default'], 'FILESYSTEM_DISK' => ['filesystems', 'default'],
    ];
    $diffs = [];
    foreach ($pairs as $envKey => [$file, $key]) {
        if (!isset($env[$envKey]) || $env[$envKey] === '') {
            continue;
        }
        if (preg_match("/^  '" . preg_quote($file, '/') . "' => \s*\n?\s*array \(\s*\n(.*?)\n  \),/ms", $cached, $blk)
            && preg_match("/^    '" . preg_quote($key, '/') . "' => '([^']*)',/m", $blk[1], $vm)
            && $vm[1] !== $env[$envKey]) {
            $diffs[] = "$file.$key: cached '{$vm[1]}' vs .env $envKey='{$env[$envKey]}'";
        }
    }
    $report['caches']['config_vs_env_differences'] = $diffs;
    if ($diffs) {
        $flag('warn', 'Cached config differs from .env (' . implode('; ', $diffs) . '). Run `php artisan config:clear` (safe) or `config:cache` to apply .env.');
    } elseif ($envTime > $cfgTime) {
        $flag('info', '.env is newer than the config cache, but no difference was found in the compared non-secret keys. Re-run `php artisan config:cache` if other values changed.');
    }
}
if (is_file("$root/bootstrap/cache/routes-v7.php")) {
    $newest = 0;
    foreach (glob("$root/routes/*.php") ?: [] as $rf) {
        $newest = max($newest, (int) filemtime($rf));
    }
    if ($newest > (int) filemtime("$root/bootstrap/cache/routes-v7.php")) {
        $flag('warn', 'A routes/*.php file is newer than the route cache → new/changed routes may 404 until `php artisan route:cache` (or route:clear).');
    }
}
if (is_file("$root/public/hot") && $isProd) {
    $flag('warn', 'public/hot exists in production: Laravel will load assets from the Vite dev server URL.');
}

// ---------- storage ----------
$dirs = ['storage', 'storage/logs', 'storage/framework', 'storage/framework/cache', 'storage/framework/sessions',
    'storage/framework/views', 'bootstrap/cache'];
foreach ($dirs as $d) {
    $p = "$root/$d";
    if (!is_dir($p)) {
        $report['storage'][$d] = 'missing';
        $flag('error', "$d directory is missing (Laravel needs it; recreate it with correct ownership).");
        continue;
    }
    $owner = function_exists('posix_getpwuid') ? (posix_getpwuid((int) fileowner($p))['name'] ?? (string) fileowner($p)) : (string) fileowner($p);
    $perms = substr(sprintf('%o', fileperms($p)), -4);
    $writable = is_writable($p);
    $report['storage'][$d] = "perms $perms, owner $owner, " . ($writable ? 'writable' : 'NOT writable') . ' by current user';
    if ($perms === '0777') {
        $flag('warn', "$d is world-writable (0777). Use correct ownership/group permissions instead.");
    }
}
$report['storage']['note'] = 'Writability is checked for the user running this script, which may differ from the PHP-FPM user.';
$link = "$root/public/storage";
if (is_link($link)) {
    $target = readlink($link);
    $report['storage']['public/storage'] = 'symlink → ' . $target . (is_dir($link) ? '' : ' (BROKEN)');
    if (!is_dir($link)) {
        $flag('warn', 'public/storage symlink is broken (common after release-directory deploys). Re-run `php artisan storage:link`.');
    }
} elseif (is_dir($link)) {
    $report['storage']['public/storage'] = 'real directory (not a symlink)';
} else {
    $report['storage']['public/storage'] = 'absent (run `php artisan storage:link` if the app serves public disk files)';
}

// ---------- logs ----------
$logs = glob("$root/storage/logs/*.log") ?: [];
usort($logs, fn ($a, $b) => filemtime($b) <=> filemtime($a));
foreach (array_slice($logs, 0, 5) as $lf) {
    $report['logs'][basename($lf)] = humanBytes((int) filesize($lf)) . ', modified ' . relTime((int) filemtime($lf));
    if (filesize($lf) > 500 * 1024 * 1024) {
        $flag('warn', basename($lf) . ' is larger than 500 MB; consider the daily channel / log rotation.');
    }
}
if (!$logs) {
    $report['logs']['(none)'] = 'No log files in storage/logs (check LOG_CHANNEL and permissions).';
}

// ---------- output ----------
if ($json) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

$out = function (string $title, array $rows): void {
    echo "\n== $title ==\n";
    foreach ($rows as $k => $v) {
        if (is_array($v)) {
            $v = json_encode($v, JSON_UNESCAPED_SLASHES);
        } elseif (is_bool($v)) {
            $v = $v ? 'yes' : 'no';
        } elseif ($v === null) {
            $v = '-';
        }
        echo str_pad((string) $k, 34) . " $v\n";
    }
};
echo "Laravel diagnose report (read-only; secrets hidden)\nProject: $root\n";
$phpRows = $report['php'];
$phpRows['extensions'] = implode(', ', array_map(fn ($e, $on) => ($on ? '+' : '-') . $e, array_keys($exts), $exts));
$out('PHP (CLI)', $phpRows);
$out('Laravel', $report['laravel']);
$pk = [];
foreach ($report['packages'] as $n => $i) {
    $pk[$n] = ($i['installed'] ?? $i['locked'] ?? '?') . ($i['dev'] ? ' (dev)' : '');
}
$out('Key packages', $pk);
$out('Structure', $report['structure']);
$out('.env (allow-listed non-secret keys)', $report['env']['values'] + ['(file present)' => $report['env']['file_present']]);
$out('.env secrets (presence only)', $report['env']['secrets']);
$out('Framework caches (bootstrap/cache)', $report['caches']);
$out('Storage', $report['storage']);
$out('Logs (newest first)', $report['logs']);
echo "\n== Flags ==\n";
if (!$report['flags']) {
    echo "No red flags detected by static checks.\n";
}
foreach ($report['flags'] as $f) {
    echo '[' . strtoupper($f['level']) . '] ' . $f['message'] . "\n";
}
exit(0);
