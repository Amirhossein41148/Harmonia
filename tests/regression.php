<?php
// Lightweight regression test for Harmonia (no external dependencies)
// Run: php tests/regression.php

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] $name\n";
    } else {
        $fail++;
        echo "[FAIL] $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

// 1. PHP syntax lint
foreach (['index.php', 'router.php'] as $f) {
    $path = $root . DIRECTORY_SEPARATOR . $f;
    $out = [];
    $code = 0;
    exec('php -l ' . escapeshellarg($path) . ' 2>&1', $out, $code);
    check("syntax lint: $f", $code === 0, implode(' ', $out));
}

// 2. Service worker cache version
$sw = @file_get_contents($root . DIRECTORY_SEPARATOR . 'sw.js') ?: '';
check('sw.js cache version harmonia-v3.1.1', strpos($sw, 'harmonia-v3.1.1') !== false);

// 3. Static checks for key v3.1.1 guards
$idx = @file_get_contents($root . DIRECTORY_SEPARATOR . 'index.php') ?: '';
check('index.php defines ALLOWED_ROOT', strpos($idx, "define('ALLOWED_ROOT'") !== false);
check('index.php uses prepared statement in ensureTrack()', strpos($idx, 'SELECT id FROM tracks WHERE path = :p') !== false);

// 4. Live HTTP smoke test against PHP built-in server (localhost only)
$port = 18765;
$cmd = sprintf('php -S 127.0.0.1:%d -t %s %s', $port, escapeshellarg($root), escapeshellarg($root . DIRECTORY_SEPARATOR . 'router.php'));
$desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$proc = proc_open($cmd, $desc, $pipes);
if (!is_resource($proc)) {
    check('start php built-in server', false, 'proc_open failed');
} else {
    usleep(600000);
    $httpGet = function (string $url): array {
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'ignore_errors' => true, 'timeout' => 5]]);
        $body = @file_get_contents($url, false, $ctx);
        $status = 0;
        if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $status = (int)$m[1];
        }
        return [$status, $body === false ? '' : $body];
    };

    [$s1, $b1] = $httpGet("http://127.0.0.1:$port/index.php?action=drives");
    check('GET action=drives returns 200 JSON', $s1 === 200 && json_decode($b1, true) !== null, "HTTP $s1");

    [$s2, $b2] = $httpGet("http://127.0.0.1:$port/index.php?action=explorer&path=");
    check('GET action=explorer returns 200 JSON', $s2 === 200 && json_decode($b2, true) !== null, "HTTP $s2");

    [$s3] = $httpGet("http://127.0.0.1:$port/index.php?action=scan&path=.");
    check('GET action=scan rejected with 405', $s3 === 405, "HTTP $s3");

    [$s4] = $httpGet("http://127.0.0.1:$port/index.php?action=cleanup");
    check('GET action=cleanup rejected with 405', $s4 === 405, "HTTP $s4");

    [$s5] = $httpGet("http://127.0.0.1:$port/index.php?action=stream_file&path=" . urlencode($root . '/index.php'));
    check('GET action=stream_file rejects non-audio file', $s5 >= 400, "HTTP $s5");

    foreach ($pipes as $p) @fclose($p);
    proc_terminate($proc);
    proc_close($proc);
}

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
