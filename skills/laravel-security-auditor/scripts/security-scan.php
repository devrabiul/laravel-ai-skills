<?php

declare(strict_types=1);

/**
 * security-scan.php: defensive, read-only static scan of a Laravel codebase for security candidates.
 *
 * Usage:
 *   php security-scan.php [project-root] [--json] [--min-severity=info|low|medium|high|critical]
 *                         [--fail-on=high] [--max-per-rule=40] [--composer-audit] [--help]
 *
 * Scans: app/, routes/, config/, bootstrap/app.php, resources/views/, resources/js/, database/migrations/,
 *        public/ (file inventory only), composer.lock, .gitignore, .env (allow-listed keys only).
 *
 * Safety:
 *   - Read-only. Never modifies files. No requests to the application or any network host,
 *     EXCEPT when --composer-audit is passed: then it runs `composer audit --locked`, which queries
 *     Packagist's public advisory API.
 *   - Never prints secret values. .env is read only for APP_ENV, APP_DEBUG, SESSION_SECURE_COOKIE,
 *     BCRYPT_ROUNDS and the *presence* of APP_KEY. Code snippets are redacted and truncated.
 *
 * Every finding is a CANDIDATE. Verify data flow and existing controls before reporting it.
 * Exit codes: 0 = completed, 1 = findings at/above --fail-on severity, 2 = usage error.
 */

const SEVERITIES = ['info' => 0, 'low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4];
const CODE_DIRS = ['app', 'routes', 'config', 'resources/views', 'resources/js', 'database/migrations'];
const CODE_EXT = ['php', 'js', 'ts', 'vue', 'jsx', 'tsx', 'svelte'];
const MAX_FILE_BYTES = 1048576;
const INPUT = '(?:\$request->|request\(\)|request\(|\$_(?:GET|POST|REQUEST|COOKIE|SERVER)|Request::(?:input|get|query|all))';

function usage(): void
{
    echo "Usage: php security-scan.php [project-root] [--json] [--min-severity=low] [--fail-on=high] [--max-per-rule=N] [--composer-audit]\n";
}

function redact(string $line): string
{
    $line = trim($line);
    $line = (string) preg_replace('/(-----BEGIN [A-Z ]*PRIVATE KEY-----).*/', '$1 ***', $line);
    $line = (string) preg_replace('/((?:password|passwd|secret|token|api[_-]?key|private[_-]?key|client[_-]?secret|key)[\'"]?\s*(?:=>|=|:)\s*)([\'"])[^\'"]*\2/i', '$1$2***$2', $line);
    $line = (string) preg_replace('/\b(AKIA|ASIA)[0-9A-Z]{16}\b/', '$1***', $line);
    $line = (string) preg_replace('/\b(sk|pk|rk)_(live|test)_[0-9A-Za-z]{8,}/', '$1_$2_***', $line);
    $line = (string) preg_replace('/\bgh[pousr]_[A-Za-z0-9]{20,}/', 'gh*_***', $line);
    $line = (string) preg_replace('/base64:[A-Za-z0-9+\/=]{20,}/', 'base64:***', $line);
    return mb_strlen($line) > 170 ? mb_substr($line, 0, 167) . '...' : $line;
}

function envAllowList(string $path): array
{
    $out = ['_present' => is_file($path)];
    if (!is_file($path)) {
        return $out;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (!preg_match('/^\s*(?:export\s+)?([A-Z0-9_]+)\s*=\s*(.*)$/', $line, $m)) {
            continue;
        }
        $v = trim(trim($m[2]), "\"'");
        if (in_array($m[1], ['APP_ENV', 'APP_DEBUG', 'SESSION_SECURE_COOKIE', 'BCRYPT_ROUNDS'], true)) {
            $out[$m[1]] = strtolower($v);
        } elseif ($m[1] === 'APP_KEY') {
            $out['APP_KEY_SET'] = $v !== '';
        }
    }
    return $out;
}

function codeFiles(string $root): array
{
    $files = [];
    foreach (CODE_DIRS as $d) {
        if (!is_dir("$root/$d")) {
            continue;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$d", FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var SplFileInfo $f */
            $p = $f->getPathname();
            if (!$f->isFile() || $f->getSize() > MAX_FILE_BYTES || preg_match('#/(vendor|node_modules|storage)/#', $p)) {
                continue;
            }
            if (in_array(strtolower($f->getExtension()), CODE_EXT, true)) {
                $files[] = $p;
            }
        }
    }
    if (is_file("$root/bootstrap/app.php")) {
        $files[] = "$root/bootstrap/app.php";
    }
    sort($files);
    return array_values(array_unique($files));
}

// ---------- args ----------
$json = false;
$min = 'info';
$failOn = null;
$maxPerRule = 40;
$composerAudit = false;
$root = null;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--json') {
        $json = true;
    } elseif ($a === '--composer-audit') {
        $composerAudit = true;
    } elseif (preg_match('/^--min-severity=(\w+)$/', $a, $m) && isset(SEVERITIES[$m[1]])) {
        $min = $m[1];
    } elseif (preg_match('/^--fail-on=(\w+)$/', $a, $m) && isset(SEVERITIES[$m[1]])) {
        $failOn = $m[1];
    } elseif (preg_match('/^--max-per-rule=(\d+)$/', $a, $m)) {
        $maxPerRule = max(1, (int) $m[1]);
    } elseif ($a === '--help' || $a === '-h') {
        usage();
        exit(0);
    } else if (str_starts_with($a, '-')) {
        fwrite(STDERR, "Unknown or invalid option: $a\n");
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
$add = function (string $rule, string $sev, string $conf, string $title, ?string $file, ?int $line, string $code, string $advice, string $owasp = '') use (&$findings, &$counts, $root, $maxPerRule, $min): void {
    if (SEVERITIES[$sev] < SEVERITIES[$min]) {
        return;
    }
    $counts[$rule] = ($counts[$rule] ?? 0) + 1;
    if ($counts[$rule] > $maxPerRule) {
        return;
    }
    $findings[] = ['rule' => $rule, 'severity' => $sev, 'confidence' => $conf, 'title' => $title, 'owasp' => $owasp,
        'file' => $file !== null ? ltrim(str_replace($root, '', $file), '/') : null, 'line' => $line,
        'code' => $code, 'advice' => $advice];
};

// ---------- environment & config ----------
$env = envAllowList("$root/.env");
$isProd = ($env['APP_ENV'] ?? '') === 'production';
if ($isProd && in_array($env['APP_DEBUG'] ?? '', ['true', '1'], true)) {
    $add('S100', 'critical', 'high', 'APP_DEBUG=true with APP_ENV=production', '.env', null, 'APP_DEBUG=true',
        'Debug pages expose stack traces, queries and environment details. Set APP_DEBUG=false in production.', 'A05');
}
if ($env['_present'] && isset($env['APP_KEY_SET']) && !$env['APP_KEY_SET']) {
    $add('S101', 'medium', 'medium', 'APP_KEY is empty in .env', '.env', null, 'APP_KEY=', 'Generate a key for new installs (php artisan key:generate). Do not regenerate on a live app without planning (invalidates encrypted data/sessions).', 'A02');
}
if ($isProd && ($env['SESSION_SECURE_COOKIE'] ?? '') !== 'true') {
    $add('S102', 'medium', 'medium', 'SESSION_SECURE_COOKIE is not true in production', '.env', null, 'SESSION_SECURE_COOKIE=' . ($env['SESSION_SECURE_COOKIE'] ?? '(unset)'),
        'Set SESSION_SECURE_COOKIE=true for HTTPS sites so session cookies are never sent over HTTP (unless config/session.php hard-codes secure=true).', 'A05');
}
if (isset($env['BCRYPT_ROUNDS']) && ctype_digit($env['BCRYPT_ROUNDS']) && (int) $env['BCRYPT_ROUNDS'] < 10) {
    $add('S103', 'medium', 'high', 'BCRYPT_ROUNDS below 10', '.env', null, 'BCRYPT_ROUNDS=' . $env['BCRYPT_ROUNDS'], 'Use the framework default (12) or higher in production; low values are only for tests.', 'A02');
}
$gitignore = is_file("$root/.gitignore") ? (string) file_get_contents("$root/.gitignore") : '';
if (!preg_match('/^\/?\.env\s*$/m', $gitignore)) {
    $add('S104', 'medium', 'medium', '.env is not listed in .gitignore', '.gitignore', null, '(no .env entry)', 'Add .env to .gitignore and check git history for committed secrets (rotate any found).', 'A05');
}
if (is_dir("$root/.git") && function_exists('proc_open')) {
    $p = @proc_open(['git', '-C', $root, 'ls-files', '--', '.env', '*.pem', '*.key', 'auth.json', 'storage/oauth-private.key'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (is_resource($p)) {
        $tracked = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($p);
        foreach (array_filter(explode("\n", $tracked)) as $t) {
            $add('S105', 'critical', 'high', "Secret-bearing file tracked by git: $t", $t, null, '(file name only)', 'Remove from the repository, purge from history if needed, and rotate every secret it contained.', 'A05');
        }
    }
}
if (is_file("$root/.env.example") && preg_match('/^APP_KEY=base64:\S{20,}/m', (string) file_get_contents("$root/.env.example"))) {
    $add('S106', 'medium', 'high', '.env.example contains an APP_KEY value', '.env.example', null, 'APP_KEY=base64:***', 'Ship an empty APP_KEY in .env.example; if this key is used anywhere, rotate it.', 'A05');
}

// public/ inventory
if (is_dir("$root/public")) {
    foreach (['.env', '.git', 'composer.json', 'composer.lock', '.env.bak', 'phpinfo.php', 'info.php'] as $bad) {
        if (file_exists("$root/public/$bad")) {
            $add('S107', in_array($bad, ['.env', '.env.bak', '.git'], true) ? 'critical' : 'high', 'high', "Sensitive file in web root: public/$bad", "public/$bad", null, '(file present)', 'Remove it from public/. Anything in public/ is downloadable.', 'A05');
        }
    }
    foreach (glob("$root/public/*.{sql,zip,tar,gz,bak,dump,log}", GLOB_BRACE) ?: [] as $f) {
        $add('S107', 'high', 'high', 'Backup/dump/log file in web root: public/' . basename($f), 'public/' . basename($f), null, '(file present)', 'Remove it from public/ and treat its contents as exposed.', 'A05');
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/public", FilesystemIterator::SKIP_DOTS));
    $extraPhp = 0;
    foreach ($it as $f) {
        /** @var SplFileInfo $f */
        if ($f->isFile() && strtolower($f->getExtension()) === 'php' && $f->getPathname() !== "$root/public/index.php" && !str_contains($f->getPathname(), '/vendor/')) {
            if (++$extraPhp <= 10) {
                $add('S108', 'medium', 'medium', 'PHP file in public/ besides index.php', ltrim(str_replace($root, '', $f->getPathname()), '/'), null, '(file present)', 'Review why it exists. Uploaded or leftover PHP files in public/ may be executable.', 'A05');
            }
        }
    }
}

// composer.lock
$lock = json_decode((string) @file_get_contents("$root/composer.lock"), true) ?: [];
$prod = array_column($lock['packages'] ?? [], 'version', 'name');
$fw = $prod['laravel/framework'] ?? null;
if ($fw && preg_match('/^v?(\d+)\./', $fw, $m)) {
    $major = (int) $m[1];
    if ($major <= 11) {
        $add('S110', 'medium', 'high', "Laravel $major is end of life (no security fixes)", 'composer.lock', null, "laravel/framework $fw",
            'Plan an upgrade to a supported version (13.x; 12.x receives security fixes until 2027-02-24).', 'A06');
    }
}
foreach (['barryvdh/laravel-debugbar' => 'high', 'laravel/telescope' => 'low'] as $pkg => $sev) {
    if (isset($prod[$pkg])) {
        $add('S111', $sev, 'low', "$pkg is a production dependency", 'composer.json', null, $pkg,
            'Ensure it is disabled in production or protected by an authorization gate; prefer require-dev.', 'A05');
    }
}
if (!$lock) {
    $add('S112', 'low', 'high', 'composer.lock missing', 'composer.lock', null, '(absent)', 'Commit composer.lock so deployed dependency versions are reproducible and auditable.', 'A06');
}

// config files
$cfg = fn (string $f) => is_file("$root/config/$f") ? (string) file_get_contents("$root/config/$f") : null;
if (($cors = $cfg('cors.php')) !== null) {
    $wild = preg_match("/'allowed_origins'\s*=>\s*\[\s*'\*'\s*\]/", $cors);
    $creds = preg_match("/'supports_credentials'\s*=>\s*true/", $cors);
    if ($wild && $creds) {
        $add('S120', 'high', 'high', 'CORS allows any origin with credentials', 'config/cors.php', null, "allowed_origins ['*'] + supports_credentials true",
            'With credentials enabled the CORS layer reflects the request Origin. List exact trusted origins.', 'A05');
    }
    if (preg_match("/'allowed_origins_patterns'\s*=>\s*\[(.*?)\]\s*,?\s*$/ms", $cors, $m)) {
        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'|\"((?:[^\"\\\\]|\\\\.)*)\"/", $m[1], $pm, PREG_SET_ORDER);
        foreach ($pm as $pp) {
            $pat = $pp[2] ?? '' ?: $pp[1];
            if ($pat !== '' && (!str_contains($pat, '^') || !str_contains($pat, '$'))) {
                $add('S121', 'medium', 'medium', 'Unanchored CORS origin pattern', 'config/cors.php', null, $pat, 'Anchor patterns (^...$) so attacker domains containing your domain do not match.', 'A05');
            }
        }
    }
}
if (($sess = $cfg('session.php')) !== null) {
    if (preg_match("/'http_only'\s*=>\s*false/", $sess)) {
        $add('S122', 'medium', 'high', 'Session cookie http_only disabled', 'config/session.php', null, "'http_only' => false", 'Set http_only true so JavaScript (and XSS) cannot read the session cookie.', 'A05');
    }
    if (preg_match("/'same_site'\s*=>\s*'none'/i", $sess)) {
        $add('S123', 'medium', 'medium', "Session cookie SameSite=none", 'config/session.php', null, "'same_site' => 'none'", 'Use lax (default) or strict unless cross-site cookies are required; none requires secure.', 'A01');
    }
    if (preg_match("/'secure'\s*=>\s*false/", $sess)) {
        $add('S124', 'medium', 'high', 'Session cookie secure flag hard-coded false', 'config/session.php', null, "'secure' => false", "Use env('SESSION_SECURE_COOKIE') and true in production.", 'A05');
    }
}
if (($sanctum = $cfg('sanctum.php')) !== null && preg_match("/'expiration'\s*=>\s*null/", $sanctum)) {
    $add('S125', 'low', 'medium', 'Sanctum API tokens never expire by default config', 'config/sanctum.php', null, "'expiration' => null",
        'Set an expiration (minutes) or per-token expiresAt for sensitive APIs, and schedule sanctum:prune-expired.', 'A07');
}
if (($hashing = $cfg('hashing.php')) !== null && preg_match("/'rounds'\s*=>\s*(\d+)/", $hashing, $m) && (int) $m[1] < 10) {
    $add('S103', 'medium', 'high', 'Hard-coded bcrypt rounds below 10', 'config/hashing.php', null, "'rounds' => {$m[1]}", 'Use 12 (default) or higher.', 'A02');
}

// ---------- code rules ----------
$files = codeFiles($root);
$isMultiTenant = false;
foreach (glob("$root/database/migrations/*.php") ?: [] as $mf) {
    if (preg_match('/[\'"](tenant_id|team_id|company_id|organization_id|account_id)[\'"]/', (string) file_get_contents($mf))) {
        $isMultiTenant = true;
        break;
    }
}

$I = INPUT;
foreach ($files as $file) {
    $code = (string) file_get_contents($file);
    $lines = preg_split('/\R/', $code) ?: [];
    $isBlade = str_ends_with($file, '.blade.php');
    $isJs = (bool) preg_match('/\.(js|ts|vue|jsx|tsx|svelte)$/', $file);
    $isPhp = str_ends_with($file, '.php');
    $isConfig = str_contains($file, '/config/');
    $isController = str_contains($file, '/app/Http/Controllers/') || str_contains($file, '/app/Livewire/');
    $isRoutes = str_contains($file, '/routes/');

    foreach ($lines as $idx => $l) {
        $ln = $idx + 1;
        $t = ltrim($l);
        if ($t === '' || str_starts_with($t, '//') || str_starts_with($t, '*') || str_starts_with($t, '/*') || str_starts_with($t, '#')) {
            continue;
        }
        $snip = redact($l);

        // Hard-coded secrets (any file type)
        if (preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----|\b(?:AKIA|ASIA)[0-9A-Z]{16}\b|\b(?:sk|rk)_live_[0-9A-Za-z]{8,}|\bgh[pousr]_[A-Za-z0-9]{20,}|xox[baprs]-[0-9A-Za-z-]{10,}/', $l)) {
            $add('S130', 'critical', 'high', 'Hard-coded secret or private key', $file, $ln, $snip, 'Move to environment configuration, remove from git history, and rotate the secret.', 'A02');
        }
        if ($isConfig && preg_match("/'(?:password|secret|key|token|api_key|client_secret)'\s*=>\s*'[^'\s]{6,}'/i", $l) && !preg_match("/env\(/", $l)) {
            $add('S131', 'high', 'medium', 'Literal credential in config file', $file, $ln, $snip, "Use env('...') and keep the value out of version control; rotate if real.", 'A05');
        }

        if ($isJs || $isBlade) {
            if (preg_match('/\bv-html\s*=|dangerouslySetInnerHTML|\bx-html\s*=|\.innerHTML\s*=|\.outerHTML\s*=|insertAdjacentHTML\(/', $l)) {
                $add('S004', 'medium', 'low', 'Raw HTML rendering in frontend code', $file, $ln, $snip, 'Confirm the content is trusted or sanitized (e.g. DOMPurify). User-controlled HTML here is XSS.', 'A03');
            }
        }
        if ($isJs) {
            continue;
        }

        // S001 raw SQL with interpolation/concatenation
        if (preg_match('/(?:whereRaw|orWhereRaw|havingRaw|orHavingRaw|orderByRaw|selectRaw|groupByRaw|fromRaw|DB::raw|DB::select|DB::selectOne|DB::statement|DB::unprepared|DB::insert|DB::update|DB::delete|DB::scalar)\s*\(\s*(?:"[^"]*\$|\'[^\']*\'\s*\.\s*\$|\$\w+\s*\.|"[^"]*"\s*\.\s*\$|sprintf\()/', $l)) {
            $sev = preg_match("/$I/", $l) ? 'high' : 'medium';
            $add('S001', $sev, $sev === 'high' ? 'medium' : 'low', 'Raw SQL built with string interpolation/concatenation', $file, $ln, $snip,
                'Use bindings (whereRaw("col = ?", [$v])). Allow-list identifiers. Trace whether the variable can contain user input.', 'A03');
        }
        // S002 identifiers from input
        if (preg_match("/->(?:orderBy|orderByDesc|groupBy|select|addSelect|pluck|latest|oldest|where|orWhere|whereIn|having|sortBy)\(\s*$I/", $l)) {
            $add('S002', 'high', 'medium', 'Column/identifier taken from request input', $file, $ln, $snip,
                'Column names cannot be bound as parameters. Map input to an allow-list of columns and directions.', 'A03');
        }
        if (preg_match("/Rule::unique\([^)]*\)->ignore\(\s*$I/", $l)) {
            $add('S014', 'medium', 'high', 'Rule::unique()->ignore() with request input', $file, $ln, $snip,
                'The Laravel docs warn never to pass user-controlled input to ignore(); use the authenticated model ID.', 'A03');
        }

        // S003 Blade unescaped output
        if ($isBlade && preg_match('/\{!!\s*(.+?)\s*!!\}/', $l, $m) && !preg_match('/^(?:csrf_field\(\)|method_field\(|\$slot\b|\$attributes|json_encode|Js::from|\$errors->|__\(|trans\(|config\(|\$paginator|\$\w+->links\(|\$\w+->render\()/', $m[1])) {
            $sev = preg_match("/$I/", $m[1]) ? 'high' : 'medium';
            $add('S003', $sev, 'low', 'Unescaped Blade output {!! !!}', $file, $ln, $snip,
                'Use {{ }} unless the HTML is trusted or sanitized. Check whether any user-controlled data reaches it.', 'A03');
        }
        if ($isBlade && preg_match('/href\s*=\s*["\']\{\{\s*\$\w+->(?:url|website|link|homepage|site|profile_url|avatar_url)\b/', $l)) {
            $add('S023', 'low', 'low', 'User-provided URL in href', $file, $ln, $snip, 'Blade escaping does not block javascript: URLs. Validate the scheme (http/https) on input.', 'A03');
        }
        if (preg_match('/Str::markdown\(|->markdown\(\)/', $l) && !preg_match('/html_input/', $l)) {
            $add('S022', 'medium', 'low', 'Markdown rendered without html_input restriction', $file, $ln, $snip,
                "Str::markdown allows raw HTML by default. Pass ['html_input' => 'strip', 'allow_unsafe_links' => false] for user content.", 'A03');
        }
        if (preg_match('/Blade::render\(\s*\$/', $l)) {
            $add('S024', 'high', 'low', 'Blade::render() with a variable template', $file, $ln, $snip, 'Rendering user-controlled templates executes PHP. Never compile untrusted strings.', 'A03');
        }

        if (!$isPhp) {
            continue;
        }

        // S005 mass assignment
        if (preg_match('/(?:protected|public)\s+\$guarded\s*=\s*\[\s*\]/', $l)) {
            $add('S005', 'medium', 'medium', 'Model is fully unguarded ($guarded = [])', $file, $ln, $snip,
                'Every attribute is mass-assignable. Use $fillable, and make sure no code passes raw request input to create/update/fill.', 'A01');
        }
        if (preg_match('/\b(?:Model::)?unguard\(\)/', $l) && !str_contains($file, '/database/')) {
            $add('S005', 'medium', 'medium', 'Model::unguard() disables mass-assignment protection', $file, $ln, $snip, 'Avoid outside seeders/tests.', 'A01');
        }
        if (preg_match('/(?:::|->)(?:create|update|fill|forceFill|forceCreate|insert|updateOrCreate|firstOrCreate|firstOrNew|make|upsert)\(\s*(?:\$request->(?:all|input|post|json)\(\s*\)|request\(\)->(?:all|input)\(\s*\)|Request::all\(\)|\$request->except\()/', $l)) {
            $add('S006', 'high', 'medium', 'Raw request input passed to a mass-assignment method', $file, $ln, $snip,
                'Use $request->validated() or $request->safe()->only([...]). Check $fillable for sensitive columns (role, is_admin, tenant_id).', 'A01');
        }
        if (str_contains($file, '/app/Models/') && preg_match('/\$fillable\s*=/', $l)) {
            $block = implode(' ', array_slice($lines, $idx, 15));
            if (preg_match('/\$fillable\s*=\s*\[[^\]]*[\'"](is_admin|is_super_admin|role|role_id|roles|permissions|is_staff|email_verified_at|balance|credits)[\'"]/', $block, $fm)) {
                $add('S007', 'medium', 'medium', "Sensitive attribute '{$fm[1]}' is mass-assignable", $file, $ln, $snip,
                    'Remove from $fillable and set it explicitly in trusted code paths, or confirm every create/update uses validated, authorized input.', 'A01');
            }
        }

        // S008 command execution
        if (preg_match('/(?<![\w>:$])(?:exec|shell_exec|system|passthru|proc_open|popen|pcntl_exec)\s*\(\s*[^)]*\$/', $l)) {
            $sev = preg_match("/$I/", $l) ? 'critical' : 'high';
            $add('S008', $sev, 'medium', 'Shell command built with a variable', $file, $ln, $snip,
                'Avoid the shell; use Process::run([...]) with an argument array, or escapeshellarg() per argument plus allow-list validation.', 'A03');
        }
        if (preg_match('/Process::(?:run|start|pipe|timeout\([^)]*\)->run)\(\s*(?:"[^"]*\$|[^\[\]\)]*\.\s*\$)/', $l)) {
            $add('S008', 'high', 'medium', 'Process::run() with an interpolated string command (runs through a shell)', $file, $ln, $snip, 'Pass the command as an array: Process::run(["cmd", $arg]).', 'A03');
        }
        if (preg_match('/(?<![\w>:$])eval\s*\(/', $l)) {
            $add('S009', 'critical', 'low', 'eval() usage', $file, $ln, $snip, 'Remove eval. If any input reaches it this is remote code execution.', 'A03');
        }
        if (preg_match('/(?:new\s+\$\w+\s*\(|app\(\s*' . $I . '|call_user_func(?:_array)?\(\s*' . $I . ')/', $l)) {
            $add('S009', 'high', 'low', 'Dynamic class/function selection', $file, $ln, $snip, 'Never instantiate or call classes/functions named by user input; map input to an allow-list.', 'A03');
        }

        // S010 deserialization
        if (preg_match('/(?<![\w>:$])unserialize\s*\(/', $l) && !preg_match('/allowed_classes[\'"]\s*=>\s*false/', $l)) {
            $sev = preg_match("/$I|\\\$_COOKIE|base64_decode/", $l) ? 'high' : 'medium';
            $add('S010', $sev, 'low', 'unserialize() without allowed_classes => false', $file, $ln, $snip,
                "Use json_decode for data, or unserialize(\$x, ['allowed_classes' => false]). Untrusted serialized data can lead to object injection/RCE.", 'A08');
        }
        if (str_contains($l, 'LIBXML_NOENT') || str_contains($l, 'LIBXML_DTDLOAD')) {
            $add('S026', 'high', 'medium', 'XML parsed with entity substitution/DTD loading', $file, $ln, $snip, 'Remove LIBXML_NOENT/LIBXML_DTDLOAD for untrusted XML (XXE).', 'A05');
        }

        // S011 SSRF
        if (preg_match("/(?:Http::(?:\w+\([^)]*\)->)*(?:get|post|put|patch|delete|head|send)|file_get_contents|fopen|curl_init|get_headers|getimagesize|simplexml_load_file|Image::make|Image::read)\s*\(\s*[^;]*$I/", $l)) {
            $add('S011', 'high', 'medium', 'Outbound request/file read to a user-controlled location', $file, $ln, $snip,
                'SSRF / local file read risk. Allow-list hosts or block private/link-local ranges after DNS resolution, disable redirects, set timeouts. For paths, use IDs instead.', 'A10');
        }
        // S012 path traversal
        if (preg_match("/(?:response\(\)->(?:download|file)|Storage::(?:disk\([^)]*\)->)?(?:get|download|delete|readStream|path|response|exists|put)|readfile|unlink|file_get_contents|(?<![\w>])(?:include|require)(?:_once)?)\s*\(?[^;]*$I/", $l)) {
            $add('S012', 'high', 'medium', 'File path built from user input', $file, $ln, $snip,
                'Path traversal risk. Look files up by database ID with authorization, or reduce to basename + allow-list and confirm realpath() stays in the base directory.', 'A01');
        }
        // S013 uploads
        if (preg_match('/getClientOriginalName\(\)/', $l)) {
            $inPath = preg_match('/(?:storeAs|storePubliclyAs|putFileAs|move|copy|rename)\s*\(/', $l);
            $add('S013', $inPath ? 'high' : 'low', 'medium', $inPath ? 'Client-supplied filename used as storage path' : 'Client-supplied filename used',
                $file, $ln, $snip, 'Use store() (random hashName) and keep the original name only as sanitized display metadata.', 'A04');
        }
        if (preg_match('/->move\(\s*public_path\(/', $l)) {
            $add('S013', 'high', 'medium', 'Upload moved directly into public/', $file, $ln, $snip,
                'Files in public/ are served (and possibly executed). Use a storage disk; validate type/size; serve via an authorized route.', 'A04');
        }
        if (preg_match('/getClientOriginalExtension\(\)|getClientMimeType\(\)/', $l)) {
            $add('S013', 'low', 'medium', 'Client-supplied extension/MIME type used', $file, $ln, $snip, 'Use extension()/guessExtension() and mimes/File::types() validation (content-based).', 'A04');
        }

        // S015 open redirect
        if (preg_match("/(?:redirect\(\s*|redirect\(\)->(?:to|away)\(\s*|Redirect::(?:to|away)\(\s*)$I/", $l)) {
            $add('S015', 'medium', 'medium', 'Redirect target from user input (open redirect)', $file, $ln, $snip,
                "Allow only relative paths (starts with '/' but not '//') or allow-listed hosts; or use redirect()->intended().", 'A01');
        }
        // S016 weak password hashing
        if (preg_match('/(?:md5|sha1|crc32)\s*\(\s*[^)]*pass|hash\(\s*[\'"](?:md5|sha1|sha256|sha512)[\'"]\s*,\s*[^)]*pass/i', $l)) {
            $add('S016', 'high', 'medium', 'Fast hash used for passwords', $file, $ln, $snip, 'Use Hash::make() / the "hashed" cast (bcrypt/argon2id).', 'A02');
        }
        // S017 weak randomness for secrets
        if (preg_match('/(?:\b(?:rand|mt_rand|uniqid|lcg_value|str_shuffle)\s*\()/', $l) && preg_match('/token|otp|code|secret|password|reset|verify|nonce/i', $l)) {
            $add('S017', 'medium', 'low', 'Non-cryptographic randomness for a security value', $file, $ln, $snip, 'Use random_int(), random_bytes() or Str::random() (CSPRNG).', 'A02');
        }
        // S018 timing-unsafe comparison
        if (preg_match('/(?:signature|token|hmac|secret|api_key)\w*\s*(?:===?|!==?)\s*\$|\$\w*(?:signature|token|hmac)\w*\s*(?:===?|!==?)/i', $l) && !preg_match('/hash_equals|null|empty|isset|\bif\s*\(\s*!\s*\$/', $l)) {
            $add('S018', 'low', 'low', 'Possible timing-unsafe secret comparison', $file, $ln, $snip, 'Compare secrets/signatures with hash_equals().', 'A02');
        }
        // S019 logging request data
        if (preg_match('/(?:Log::\w+|logger\(\)->\w+|\blogger|\binfo)\s*\([^;]*(?:\$request->all\(\)|request\(\)->all\(\)|\$request->input\(\)|password)/', $l)) {
            $add('S019', 'medium', 'medium', 'Request data or password logged', $file, $ln, $snip, 'Logs may capture passwords, tokens and PII. Log specific, non-sensitive fields.', 'A09');
        }
        // S020 CSRF / middleware exclusions
        if (preg_match('/withoutMiddleware\([^)]*(?:Csrf|RequestForgery|Authenticate|auth|throttle)/i', $l)) {
            $add('S020', 'medium', 'medium', 'Security middleware removed from route', $file, $ln, $snip, 'Confirm this route has an alternative protection (signature verification, token auth).', 'A01');
        }
        if (preg_match('/(?:validateCsrfTokens|preventRequestForgery)\(\s*except\s*:/', $l) || (str_contains($file, 'VerifyCsrfToken') && preg_match('/\$except\s*=\s*\[\s*[\'"]/', implode('', array_slice($lines, $idx, 3))))) {
            $add('S020', 'low', 'medium', 'CSRF exclusions configured', $file, $ln, $snip, 'Each excluded route must be a third-party webhook with its own signature verification, not a user-facing form.', 'A01');
        }
        if (preg_match("/trustProxies\(\s*at:\s*'\*'|\\\$proxies\s*=\s*'\*'/", $l)) {
            $add('S021', 'low', 'low', "All proxies trusted ('*')", $file, $ln, $snip, 'Acceptable only if the app is reachable exclusively through your proxy/load balancer; otherwise clients can spoof X-Forwarded-* (IP, scheme).', 'A05');
        }
        if (preg_match('/Gate::before\(/', $l)) {
            $add('S025', 'info', 'low', 'Gate::before() override present', $file, $ln, $snip, 'Review how the bypass role is determined (must not be mass-assignable or user-controlled).', 'A01');
        }
        if ($isRoutes && preg_match('/phpinfo\s*\(/', $l)) {
            $add('S027', 'high', 'high', 'phpinfo() exposed in routes', $file, $ln, $snip, 'Remove it; phpinfo leaks environment variables and server configuration.', 'A05');
        }
        if (preg_match('/withoutGlobalScopes?\(/', $l)) {
            $add('S028', $isMultiTenant ? 'medium' : 'info', 'low', 'Global scope bypass', $file, $ln, $snip, 'If tenant/ownership scopes are global scopes, confirm this bypass cannot expose other tenants\' data.', 'A01');
        }
        if ($isMultiTenant && $isController && preg_match('/DB::table\(/', $l)) {
            $add('S029', 'medium', 'low', 'Query builder used in a multi-tenant app (global scopes do not apply)', $file, $ln, $snip, 'Add an explicit tenant constraint or use the tenant-scoped Eloquent model.', 'A01');
        }
    }

    // S030 IDOR candidates: controller methods that look up by id without any authorization call
    if ($isController && $isPhp) {
        if (preg_match_all('/function\s+(\w+)\s*\(([^)]*)\)[^{]*\{/', $code, $mm, PREG_OFFSET_CAPTURE)) {
            $starts = array_map(fn ($m) => $m[1], $mm[0]);
            foreach ($mm[0] as $i => $m) {
                $name = $mm[1][$i][0];
                if (in_array($name, ['__construct', 'middleware', 'rules', 'messages', 'authorize', 'boot'], true)) {
                    continue;
                }
                $bodyStart = $m[1];
                $bodyEnd = $starts[$i + 1] ?? strlen($code);
                $body = substr($code, $bodyStart, $bodyEnd - $bodyStart);
                if (preg_match('/\b[A-Z]\w*::(?:find|findOrFail|findMany|where\(\s*[\'"]id[\'"])\s*\(?\s*\$(?:id|\w+Id|\w+_id|request|this->\w+)/', $body)
                    && !preg_match('/authorize|Gate::|->can\(|->cannot\(|->allows\(|->denies\(|abort_(?:if|unless)|->user\(\)->\w+\(\)|auth\(\)->user\(\)->\w+\(\)|Auth::user\(\)->\w+\(\)|->where\(\s*[\'"](?:user_id|owner_id|tenant_id|team_id)[\'"]/', $body)) {
                    $line = substr_count(substr($code, 0, $bodyStart), "\n") + 1;
                    $add('S030', 'medium', 'low', "Possible IDOR: {$name}() loads a record by ID without a visible authorization check", $file, $line, redact(trim(strtok(substr($code, $bodyStart, 200), "\n"))),
                        'Verify a policy/gate, can: route middleware, or owner-scoped query protects this action. If not, add Gate::authorize() or scope through $request->user().', 'A01');
                }
            }
        }
    }
}

// ---------- log artifacts: count secret-like patterns, never print values ----------
$logPatterns = [
    'bearer/basic auth header' => '/\b(?:Bearer|Basic)\s+[A-Za-z0-9._~+\/=|-]{12,}/',
    'password/secret/token key-value' => '/["\']?(?:password|passwd|secret|api[_-]?key|access[_-]?token|client[_-]?secret)["\']?\s*[:=]\s*["\']?[^\s"\',}]{4,}/i',
    'credentials in URL/DSN' => '#[a-z][a-z0-9+.-]*://[^/\s:@]+:[^/\s@]+@#i',
    'private key block' => '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
    'cloud access key id' => '/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/',
    'email address (PII)' => '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
];
$logFiles = glob("$root/storage/logs/*.log") ?: [];
usort($logFiles, fn ($a, $b) => filemtime($b) <=> filemtime($a));
foreach (array_slice($logFiles, 0, 5) as $lf) {
    $fh = @fopen($lf, 'rb');
    if ($fh === false) {
        continue;
    }
    $size = (int) filesize($lf);
    if ($size > 5242880) {
        fseek($fh, -5242880, SEEK_END);
    }
    $chunk = (string) stream_get_contents($fh);
    fclose($fh);
    $hits = [];
    foreach ($logPatterns as $label => $re) {
        $n = preg_match_all($re, $chunk);
        if ($n) {
            $hits[] = "$label x$n";
        }
    }
    if ($hits) {
        $onlyPii = count($hits) === 1 && str_starts_with($hits[0], 'email');
        $add('S150', $onlyPii ? 'low' : 'medium', 'medium', 'Secrets or PII written to log file', $lf, null, implode(', ', $hits) . ' (values not shown)',
            'Stop logging auth headers, request bodies and DSNs; restrict log access; rotate any credential that appears; purge or rotate the log. Inspect with redaction (do not cat the file into shared output).', 'A09');
    }
}

// ---------- route reachability for controller findings (static, best effort) ----------
$routed = [];
$controllerGroups = [];
foreach (glob("$root/routes/*.php") ?: [] as $rf) {
    $rt = (string) file_get_contents($rf);
    if (preg_match_all('/\[\s*\\\\?(?:[A-Za-z0-9_]+\\\\)*(\w+)::class\s*,\s*[\'"](\w+)[\'"]\s*\]/', $rt, $rm, PREG_SET_ORDER)) {
        foreach ($rm as $x) {
            $routed[$x[1] . '@' . $x[2]] = true;
        }
    }
    if (preg_match_all('/Route::(resource|apiResource|resources|apiResources)\(\s*[\'"][^\'"]*[\'"]\s*,\s*\\\\?(?:[A-Za-z0-9_]+\\\\)*(\w+)::class/', $rt, $rm, PREG_SET_ORDER)) {
        foreach ($rm as $x) {
            $actions = str_starts_with($x[1], 'api') ? ['index', 'store', 'show', 'update', 'destroy'] : ['index', 'create', 'store', 'show', 'edit', 'update', 'destroy'];
            foreach ($actions as $act) {
                $routed[$x[2] . '@' . $act] = true;
            }
        }
    }
    if (preg_match_all('/(?:Route::\w+\([^;]*?,\s*|Route::controller\(\s*)\\\\?(?:[A-Za-z0-9_]+\\\\)*(\w+)::class\s*\)/', $rt, $rm, PREG_SET_ORDER)) {
        foreach ($rm as $x) {
            $routed[$x[1] . '@__invoke'] = true;
            $controllerGroups[$x[1]] = true; // Route::controller(...)->group(): methods referenced by name only
        }
    }
}
$methodCache = [];
foreach ($findings as &$f) {
    if (!$f['file'] || !str_starts_with($f['file'], 'app/Http/Controllers/') || !$f['line']) {
        continue;
    }
    $class = basename($f['file'], '.php');
    if (!isset($methodCache[$f['file']])) {
        $methodCache[$f['file']] = [];
        foreach (preg_split('/\R/', (string) file_get_contents("$root/{$f['file']}")) ?: [] as $i => $l) {
            if (preg_match('/function\s+(\w+)\s*\(/', $l, $mm)) {
                $methodCache[$f['file']][$i + 1] = $mm[1];
            }
        }
    }
    $method = null;
    foreach ($methodCache[$f['file']] as $ln => $name) {
        if ($ln <= $f['line']) {
            $method = $name;
        }
    }
    if ($method === null) {
        continue;
    }
    $f['reachability'] = isset($routed["$class@$method"]) ? "routed ($class@$method)"
        : (isset($controllerGroups[$class]) ? "unknown ($class uses Route::controller/invokable registration)" : "no route found for $class@$method (static check; verify with route:list)");
}
unset($f);

// ---------- optional composer audit ----------
$audit = null;
if ($composerAudit) {
    $cmd = ['composer', 'audit', '--locked', '--format=json', '--no-interaction', '--working-dir=' . $root];
    $p = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (is_resource($p)) {
        $outText = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($p);
        $data = json_decode($outText, true);
        if (is_array($data)) {
            $adv = $data['advisories'] ?? [];
            $n = 0;
            foreach ($adv as $pkg => $list) {
                foreach ((array) $list as $a) {
                    $n++;
                    $add('S140', 'high', 'high', "Known advisory in $pkg: " . ($a['title'] ?? 'advisory'), 'composer.lock', null,
                        ($a['cve'] ?? $a['advisoryId'] ?? '') . ' affected ' . ($a['affectedVersions'] ?? '?'), 'Upgrade to a fixed version; read the advisory for exploitability in this app.', 'A06');
                }
            }
            $audit = ['ran' => true, 'advisories' => $n, 'abandoned' => count($data['abandoned'] ?? [])];
        } else {
            $audit = ['ran' => false, 'error' => 'composer audit did not return JSON (composer missing, offline, or Composer < 2.4).'];
        }
    } else {
        $audit = ['ran' => false, 'error' => 'could not start composer'];
    }
}

// ---------- output ----------
usort($findings, fn ($a, $b) => [-SEVERITIES[$a['severity']], $a['rule'], $a['file'], $a['line']] <=> [-SEVERITIES[$b['severity']], $b['rule'], $b['file'], $b['line']]);
$bySev = array_fill_keys(array_reverse(array_keys(SEVERITIES)), 0);
foreach ($findings as $f) {
    $bySev[$f['severity']]++;
}
$result = [
    'project_root' => $root,
    'laravel_version' => $fw,
    'files_scanned' => count($files),
    'multi_tenant_hint' => $isMultiTenant,
    'min_severity' => $min,
    'summary' => $bySev,
    'findings' => $findings,
    'truncated_rules' => array_filter($counts, fn ($c) => $c > $maxPerRule),
    'composer_audit' => $audit ?? ['ran' => false, 'note' => 'Run with --composer-audit, or run `composer audit` yourself.'],
    'disclaimer' => 'Static candidates only. Verify data flow and existing controls before reporting. Absence of findings is not proof of security.',
];

if ($json) {
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
} else {
    echo "Laravel security scan (static, read-only, secrets redacted)\n";
    echo "Project: $root | Laravel: " . ($fw ?? 'unknown') . " | Files: " . count($files) . ($isMultiTenant ? ' | multi-tenant columns detected' : '') . "\n";
    echo 'Summary: ' . implode(', ', array_map(fn ($k, $v) => "$k=$v", array_keys($bySev), $bySev)) . "\n";
    foreach ($findings as $f) {
        echo "\n[" . strtoupper($f['severity']) . "] {$f['rule']} ({$f['owasp']}, confidence {$f['confidence']})  {$f['title']}\n";
        echo '  at:     ' . ($f['file'] ?? '-') . ($f['line'] ? ':' . $f['line'] : '') . "\n";
        if (isset($f['reachability'])) {
            echo "  reach:  {$f['reachability']}\n";
        }
        echo "  code:   {$f['code']}\n";
        echo "  advice: {$f['advice']}\n";
    }
    foreach ($result['truncated_rules'] as $r => $c) {
        echo "\n($r: showing $maxPerRule of $c; use --max-per-rule)\n";
    }
    if ($audit) {
        echo "\nComposer audit: " . json_encode($audit) . "\n";
    }
    echo "\n{$result['disclaimer']}\n";
}

if ($failOn !== null) {
    foreach ($findings as $f) {
        if (SEVERITIES[$f['severity']] >= SEVERITIES[$failOn]) {
            exit(1);
        }
    }
}
exit(0);
