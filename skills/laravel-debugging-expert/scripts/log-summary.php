<?php

declare(strict_types=1);

/**
 * log-summary.php: summarize a Laravel log file, grouping recurring errors. Read-only.
 *
 * Usage:
 *   php log-summary.php [project-root] [--file=path] [--level=error] [--limit=15]
 *                       [--max-bytes=10485760] [--json] [--help]
 *
 * Defaults: newest storage/logs/*.log in the project, minimum level "error",
 * reads at most the last 10 MB of the file (large logs are safe to analyze).
 *
 * Output per group: count, level, first/last seen, exception class, normalized message,
 * first stack frame inside the application (not vendor/), and one redacted sample message.
 *
 * Redaction: emails, bearer/API tokens, password/secret/token query or JSON values,
 * credentials in DSNs/URLs, long hex/base64 strings, IP addresses, and quoted SQL literals.
 * Redaction is best-effort; review output before sharing it outside your team.
 *
 * Exit codes: 0 = success (even with zero entries), 2 = usage error / file not found.
 */

const LEVELS = ['debug' => 0, 'info' => 1, 'notice' => 2, 'warning' => 3, 'error' => 4, 'critical' => 5, 'alert' => 6, 'emergency' => 7];

function usage(): void
{
    echo "Usage: php log-summary.php [project-root] [--file=path] [--level=error] [--limit=15] [--max-bytes=N] [--json]\n";
}

function redact(string $s): string
{
    $rules = [
        // credentials in URLs/DSNs: scheme://user:pass@host
        '#([a-z][a-z0-9+.-]*://)[^/\s:@]+:[^/\s@]+@#i' => '$1***:***@',
        // Authorization headers / bearer tokens
        '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=|-]+/i' => '$1 ***',
        // key=value or "key":"value" for sensitive keys
        '/(["\']?(?:password|passwd|pwd|secret|token|api[_-]?key|access[_-]?key|authorization|cookie|session|client[_-]?secret|private[_-]?key)["\']?\s*[:=]\s*)("[^"]*"|\'[^\']*\'|[^\s,&}\]]+)/i' => '$1***',
        // emails
        '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i' => '[email]',
        // IPv4
        '/\b(?:\d{1,3}\.){3}\d{1,3}\b/' => '[ip]',
        // long hex / base64-ish blobs (keys, hashes, tokens)
        '/\b[A-Fa-f0-9]{32,}\b/' => '[hex]',
        '/\b(?:base64:)?[A-Za-z0-9+\/]{40,}={0,2}/' => '[blob]',
    ];
    $s = (string) preg_replace(array_keys($rules), array_values($rules), $s);
    // quoted literals inside the SQL portion of QueryException messages
    $s = (string) preg_replace_callback('/\(Connection: [^,]+, SQL: (.*)\)$/s', function ($m) {
        $sql = (string) preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "'?'", $m[1]);
        $sql = (string) preg_replace('/(=|>|<|in \(|, )\s*-?\d+(\.\d+)?/i', '$1 ?', $sql);
        return str_replace($m[1], $sql, $m[0]);
    }, $s);
    return $s;
}

function normalize(string $msg): string
{
    $msg = (string) preg_replace('/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', '{uuid}', $msg);
    $msg = (string) preg_replace('/\b\d+\b/', '{n}', $msg);
    return mb_substr(trim($msg), 0, 220);
}

// ---------- args ----------
$opts = ['file' => null, 'level' => 'error', 'limit' => 15, 'max-bytes' => 10 * 1024 * 1024, 'json' => false];
$root = null;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--help' || $a === '-h') {
        usage();
        exit(0);
    } elseif ($a === '--json') {
        $opts['json'] = true;
    } elseif (preg_match('/^--(file|level|limit|max-bytes)=(.+)$/', $a, $m)) {
        $opts[$m[1]] = $m[2];
    } elseif (str_starts_with($a, '-')) {
        fwrite(STDERR, "Unknown option: $a\n");
        usage();
        exit(2);
    } else {
        $root = $a;
    }
}
$level = strtolower((string) $opts['level']);
if (!isset(LEVELS[$level])) {
    fwrite(STDERR, "Invalid --level. Use one of: " . implode(', ', array_keys(LEVELS)) . "\n");
    exit(2);
}
$limit = max(1, (int) $opts['limit']);
$maxBytes = max(1024, (int) $opts['max-bytes']);

$file = $opts['file'];
$root = $root !== null ? (realpath($root) ?: $root) : getcwd();
if ($file === null) {
    $logs = glob(rtrim((string) $root, '/') . '/storage/logs/*.log') ?: [];
    usort($logs, fn ($a, $b) => filemtime($b) <=> filemtime($a));
    $file = $logs[0] ?? null;
}
if ($file === null || !is_file($file) || !is_readable($file)) {
    fwrite(STDERR, "Error: no readable log file found. Pass --file=path or the project root.\n");
    exit(2);
}

// ---------- read tail ----------
$size = (int) filesize($file);
$fh = fopen($file, 'rb');
if ($fh === false) {
    fwrite(STDERR, "Error: cannot open $file\n");
    exit(2);
}
$truncated = $size > $maxBytes;
if ($truncated) {
    fseek($fh, -$maxBytes, SEEK_END);
    fgets($fh); // drop partial line
}
$content = stream_get_contents($fh) ?: '';
fclose($fh);

// ---------- parse ----------
$headerRe = '/^\[(\d{4}-\d{2}-\d{2}[ T][0-9:.]+[^\]]*)\]\s+([A-Za-z0-9_-]+)\.([A-Za-z]+):\s?(.*)$/';
$entries = [];
$current = null;
foreach (preg_split('/\R/', $content) ?: [] as $line) {
    if (preg_match($headerRe, $line, $m)) {
        if ($current) {
            $entries[] = $current;
        }
        $current = ['time' => $m[1], 'env' => $m[2], 'level' => strtolower($m[3]), 'message' => $m[4], 'body' => []];
    } elseif ($current !== null) {
        if (count($current['body']) < 400) {
            $current['body'][] = $line;
        }
    }
}
if ($current) {
    $entries[] = $current;
}

$minLevel = LEVELS[$level];
$groups = [];
$total = 0;
foreach ($entries as $e) {
    if ((LEVELS[$e['level']] ?? 0) < $minLevel) {
        continue;
    }
    $total++;
    $all = $e['message'] . "\n" . implode("\n", $e['body']);
    $class = null;
    if (preg_match('/\[object\]\s*\(([A-Za-z0-9_\\\\]+)\(code:\s*([^)]*)\)/', $all, $cm)) {
        $class = str_replace('\\\\', '\\', $cm[1]);
    }
    // message without trailing JSON context
    $msg = preg_replace('/\s\{".*$/s', '', $e['message']) ?? $e['message'];
    $frame = null;
    if (preg_match_all('/#\d+\s+(\S+?\.php)\((\d+)\)/', $all, $fm, PREG_SET_ORDER)) {
        foreach ($fm as $f) {
            if (!str_contains($f[1], '/vendor/') && !str_contains($f[1], '\\vendor\\') && !str_contains($f[1], 'storage/framework/views')) {
                $frame = $f[1] . ':' . $f[2];
                break;
            }
        }
    }
    if ($frame === null && preg_match('/ at (\S+?\.php):(\d+)\)/', $all, $am) && !str_contains($am[1], '/vendor/')) {
        $frame = $am[1] . ':' . $am[2];
    }
    if ($frame !== null && is_string($root) && str_starts_with($frame, rtrim($root, '/') . '/')) {
        $frame = substr($frame, strlen(rtrim($root, '/')) + 1);
    }
    $key = md5(($class ?? '') . '|' . normalize(redact($msg)) . '|' . ($frame ?? ''));
    if (!isset($groups[$key])) {
        $groups[$key] = ['count' => 0, 'level' => $e['level'], 'first_seen' => $e['time'], 'last_seen' => $e['time'],
            'exception' => $class, 'message' => normalize(redact($msg)), 'app_frame' => $frame,
            'sample' => mb_substr(redact($msg), 0, 400)];
    }
    $groups[$key]['count']++;
    $groups[$key]['last_seen'] = $e['time'];
}
uasort($groups, fn ($a, $b) => $b['count'] <=> $a['count']);
$groups = array_slice(array_values($groups), 0, $limit);

$result = [
    'file' => $file,
    'file_size_bytes' => $size,
    'analyzed_bytes' => min($size, $maxBytes),
    'truncated_to_tail' => $truncated,
    'min_level' => $level,
    'entries_total_parsed' => count($entries),
    'entries_matching_level' => $total,
    'groups' => $groups,
    'note' => 'Redaction is best-effort. Review before sharing outside your team.',
];

if ($opts['json']) {
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

echo "Log summary: {$file}\n";
echo 'Analyzed ' . $result['analyzed_bytes'] . ' of ' . $size . ' bytes' . ($truncated ? ' (tail only; use --max-bytes to read more)' : '') . "\n";
echo "Entries parsed: {$result['entries_total_parsed']}, at level >= {$level}: {$total}\n";
if (!$groups) {
    echo "No entries at or above level '{$level}'.\n";
    exit(0);
}
$i = 0;
foreach ($groups as $g) {
    $i++;
    echo "\n#{$i}  {$g['count']}x  [" . strtoupper($g['level']) . "]  first {$g['first_seen']}  last {$g['last_seen']}\n";
    if ($g['exception']) {
        echo "    exception: {$g['exception']}\n";
    }
    echo "    message:   {$g['message']}\n";
    if ($g['sample'] !== $g['message']) {
        echo "    sample:    {$g['sample']}\n";
    }
    echo '    app frame: ' . ($g['app_frame'] ?? '(none found; error raised in vendor code or no trace)') . "\n";
}
echo "\n{$result['note']}\n";
exit(0);
