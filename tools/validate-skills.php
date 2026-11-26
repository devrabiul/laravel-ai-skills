<?php

declare(strict_types=1);

/**
 * validate-skills.php: validates this repository against the Agent Skills specification
 * (https://agentskills.io/specification) and repository conventions.
 *
 * Usage: php tools/validate-skills.php [--external-links]
 *
 * Checks:
 *   - each skills/<dir>/SKILL.md has YAML frontmatter with valid `name` and `description`
 *   - name: 1-64 chars, [a-z0-9-], no leading/trailing/consecutive hyphens, equals directory name
 *   - description: 1-1024 chars; compatibility <= 500 chars; metadata is a string->string map
 *   - only spec-defined top-level frontmatter keys are used
 *   - SKILL.md body under 500 lines (spec recommendation)
 *   - every relative Markdown link in every .md file resolves to an existing file
 *   - every scripts/*.php file passes `php -l`
 *   - no SKILL.md exists outside skills/ (prevents accidental discovery by the Skills CLI)
 *   - optional: external https links respond (HEAD/GET) when --external-links is passed
 *
 * Exit codes: 0 = all checks passed, 1 = at least one error.
 */

$root = dirname(__DIR__);
$checkExternal = in_array('--external-links', $argv, true);
$errors = [];
$warnings = [];
$ok = 0;

$allowedKeys = ['name', 'description', 'license', 'compatibility', 'metadata', 'allowed-tools'];

/** Minimal YAML subset parser for frontmatter: scalars, quoted scalars, one-level maps. */
function parseFrontmatter(string $yaml, array &$errs, string $file): array
{
    $data = [];
    $currentMap = null;
    foreach (preg_split('/\R/', $yaml) as $i => $line) {
        if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
            continue;
        }
        if (preg_match('/^([A-Za-z0-9_-]+):\s*(.*)$/', $line, $m)) {
            $currentMap = null;
            $val = $m[2];
            if ($val === '') {
                $data[$m[1]] = [];
                $currentMap = $m[1];
                continue;
            }
            $data[$m[1]] = unquote($val);
        } elseif ($currentMap !== null && preg_match('/^\s{2,}([A-Za-z0-9_.-]+):\s*(.*)$/', $line, $m)) {
            $raw = trim($m[2]);
            if ($raw === '' || preg_match('/^[\[{]/', $raw)) {
                $errs[] = "$file: metadata.{$m[1]} must be a string value";
            }
            if (!preg_match('/^["\']/', $raw) && preg_match('/^(?:\d+(?:\.\d+)?|true|false|null|yes|no)$/i', $raw)) {
                $errs[] = "$file: metadata.{$m[1]} value '$raw' would be parsed as a non-string by YAML; quote it";
            }
            $data[$currentMap][$m[1]] = unquote($raw);
        } else {
            $errs[] = "$file: unsupported or invalid frontmatter line " . ($i + 1) . ": $line";
        }
    }
    return $data;
}

function unquote(string $v): string
{
    $v = trim($v);
    if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
        return substr($v, 1, -1);
    }
    return $v;
}

// ---------- skills ----------
$skillDirs = glob("$root/skills/*", GLOB_ONLYDIR) ?: [];
if (!$skillDirs) {
    $errors[] = 'No skill directories found under skills/';
}
foreach ($skillDirs as $dir) {
    $dirName = basename($dir);
    $file = "skills/$dirName/SKILL.md";
    if (!is_file("$dir/SKILL.md")) {
        $errors[] = "$file missing";
        continue;
    }
    $content = (string) file_get_contents("$dir/SKILL.md");
    if (!preg_match('/^---\R(.*?)\R---\R(.*)$/s', $content, $m)) {
        $errors[] = "$file: missing or malformed YAML frontmatter";
        continue;
    }
    $fm = parseFrontmatter($m[1], $errors, $file);
    $body = $m[2];

    foreach (array_keys($fm) as $k) {
        if (!in_array($k, $allowedKeys, true)) {
            $errors[] = "$file: frontmatter key '$k' is not defined by the Agent Skills spec";
        }
    }
    $name = $fm['name'] ?? '';
    if ($name === '' || !is_string($name)) {
        $errors[] = "$file: name is required";
    } else {
        if (strlen($name) > 64) {
            $errors[] = "$file: name longer than 64 characters";
        }
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $name)) {
            $errors[] = "$file: name '$name' must be lowercase a-z, 0-9 and single hyphens, not starting/ending with a hyphen";
        }
        if ($name !== $dirName) {
            $errors[] = "$file: name '$name' must match directory name '$dirName'";
        }
    }
    $desc = $fm['description'] ?? '';
    if (!is_string($desc) || trim($desc) === '') {
        $errors[] = "$file: description is required";
    } elseif (mb_strlen($desc) > 1024) {
        $errors[] = "$file: description is " . mb_strlen($desc) . ' characters (max 1024)';
    } else {
        if (!preg_match('/\bUse when\b/i', $desc)) {
            $warnings[] = "$file: description should say when to use the skill ('Use when ...')";
        }
        $ok++;
    }
    if (isset($fm['compatibility']) && (!is_string($fm['compatibility']) || mb_strlen($fm['compatibility']) > 500 || $fm['compatibility'] === '')) {
        $errors[] = "$file: compatibility must be 1-500 characters";
    }
    if (isset($fm['metadata']) && !is_array($fm['metadata'])) {
        $errors[] = "$file: metadata must be a map";
    }
    $bodyLines = substr_count($body, "\n") + 1;
    if ($bodyLines >= 500) {
        $errors[] = "$file: body has $bodyLines lines (keep under 500; move detail to references/)";
    }
    printf("skill %-36s name ok, description %4d chars, body %3d lines\n", $dirName, mb_strlen((string) $desc), $bodyLines);

    // nested reference depth: references/ files should not require further chains (warn only)
    foreach (glob("$dir/scripts/*.php") ?: [] as $script) {
        $out = [];
        $code = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($script) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            $errors[] = 'php -l failed: ' . substr($script, strlen($root) + 1) . ': ' . implode(' ', $out);
        }
    }
}

// ---------- stray SKILL.md files ----------
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$mdFiles = [];
foreach ($it as $f) {
    /** @var SplFileInfo $f */
    $p = $f->getPathname();
    if (preg_match('#/(\.git|node_modules|vendor)/#', $p)) {
        continue;
    }
    $rel = substr($p, strlen($root) + 1);
    if ($f->getFilename() === 'SKILL.md' && !preg_match('#^skills/[^/]+/SKILL\.md$#', $rel)) {
        $errors[] = "Stray SKILL.md outside skills/<name>/: $rel (the Skills CLI may discover it)";
    }
    if (str_ends_with($p, '.md')) {
        $mdFiles[] = $p;
    }
}

// ---------- links ----------
$external = [];
$linkCount = 0;
foreach ($mdFiles as $md) {
    $rel = substr($md, strlen($root) + 1);
    $text = (string) file_get_contents($md);
    // ignore fenced code blocks
    $text = (string) preg_replace('/```.*?```/s', '', $text);
    preg_match_all('/\[[^\]]*\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $text, $mm);
    foreach ($mm[1] as $target) {
        $linkCount++;
        if (preg_match('#^https?://#', $target)) {
            $external[$target][] = $rel;
            continue;
        }
        if (str_starts_with($target, '#') || str_starts_with($target, 'mailto:')) {
            continue;
        }
        $path = preg_replace('/#.*$/', '', $target);
        $resolved = realpath(dirname($md) . '/' . $path);
        if ($resolved === false) {
            $errors[] = "$rel: broken relative link -> $target";
        }
    }
    // bare https URLs in text (references list them as plain URLs); ignore inline code spans
    $prose = (string) preg_replace('/`[^`\n]*`/', '', $text);
    preg_match_all('#(?<![(\[])\bhttps://[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+[^\s)>\]`"\']*#', $prose, $um);
    foreach ($um[0] as $u) {
        $external[rtrim($u, '.,;:')][] = $rel;
    }
}
echo "Markdown files: " . count($mdFiles) . ", links checked: $linkCount, unique external URLs: " . count($external) . "\n";

if ($checkExternal) {
    $skipHosts = ['skills.sh/b/', 'github.com/devrabiul/laravel-ai-skills', 'github.com/devrabiul/laravel-ai-skills/'];
    foreach (array_keys($external) as $url) {
        foreach ($skipHosts as $s) {
            if (str_contains($url, $s)) {
                continue 2; // the repository is not public yet
            }
        }
        $status = httpStatus($url);
        if ($status === 0 || $status >= 400) {
            $where = implode(', ', array_unique($external[$url]));
            if (in_array($status, [401, 403, 429], true)) {
                $warnings[] = "External link returned HTTP $status (likely bot protection): $url ($where)";
            } else {
                $errors[] = "External link failed (HTTP $status): $url ($where)";
            }
        }
    }
}

function httpStatus(string $url): int
{
    foreach (['HEAD', 'GET'] as $method) {
        $ctx = stream_context_create(['http' => ['method' => $method, 'timeout' => 15, 'ignore_errors' => true,
            'follow_location' => 1, 'max_redirects' => 5, 'header' => "User-Agent: laravel-ai-skills-link-check\r\n"]]);
        $h = @get_headers($url, false, $ctx);
        if ($h === false) {
            continue;
        }
        $status = 0;
        foreach ($h as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1]; // last status after redirects
            }
        }
        if ($status && ($status < 400 || $method === 'GET')) {
            return $status;
        }
    }
    return 0;
}

foreach ($warnings as $w) {
    echo "WARN  $w\n";
}
foreach ($errors as $e) {
    echo "ERROR $e\n";
}
echo $errors ? "\nValidation FAILED (" . count($errors) . " errors)\n" : "\nValidation passed ($ok skills, " . count($warnings) . " warnings)\n";
exit($errors ? 1 : 0);
