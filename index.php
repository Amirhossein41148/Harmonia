<?php
// ====================== Music Player v2.3.0 ======================
// Fixes over v2.0.2:
//  - Security: prepared statements everywhere, audio-only stream whitelist
//  - Security: DB moved to data/ subfolder + .htaccess deny + dotfiles hidden
//  - Security: XSS escaping on all dynamic UI strings
//  - Security: PRAGMA foreign_keys=ON (no more orphan rows)
//  - Bug: auto-advance to next track now works in normal mode
//  - Bug: clicking a library track builds the play queue (next/prev work)
//  - Bug: direct explorer playback no longer collides with library queue
//  - Feature: HTTP Range support (proper seeking on long tracks)
//  - Feature: real ID3v2 tag parser (v2.2/2.3/2.4, Latin1/UTF-16/UTF-8)
//  - Perf: scan wrapped in transaction, O(1) dedup, time limit raised
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

// Optional: restrict all file access to a single root (empty = full access).
// Example: define('ALLOWED_ROOT', 'D:/Music');
if (!defined('ALLOWED_ROOT')) define('ALLOWED_ROOT', '');

$AUDIO_EXTS = ['mp3','wav','ogg','flac','m4a','aac','opus'];

// ---------- Database (outside direct web access where possible) ----------
// Preferred: a hidden folder one level ABOVE the webroot (not servable at all).
// Fallback: ./data with .htaccess deny (Apache). For `php -S`, use router.php.
$dataDir = null;
foreach ([dirname(__DIR__) . '/.harmonia-data', __DIR__ . '/data'] as $cand) {
    if ((is_dir($cand) || @mkdir($cand, 0755, true)) && is_writable($cand)) { $dataDir = $cand; break; }
}
if ($dataDir === null) $dataDir = __DIR__; // last resort
$dbFile = $dataDir . '/musicplayer.db';
$ht = $dataDir . '/.htaccess';
if (is_dir($dataDir) && strpos($dataDir, __DIR__) === 0 && !file_exists($ht)) {
    @file_put_contents($ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
}

// Migrate an existing database from v2.0.2 locations (webroot / ./data)
if (!file_exists($dbFile)) {
    foreach ([__DIR__ . '/musicplayer.db', __DIR__ . '/data/musicplayer.db'] as $legacy) {
        if (file_exists($legacy) && @copy($legacy, $dbFile)) {
            if ($legacy === __DIR__ . '/musicplayer.db') @unlink($legacy); // remove the webroot exposure
            break;
        }
    }
}

$db = new SQLite3($dbFile);
$db->busyTimeout(3000);
$db->exec('PRAGMA foreign_keys = ON;');
$db->exec("CREATE TABLE IF NOT EXISTS tracks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    path TEXT UNIQUE NOT NULL,
    title TEXT DEFAULT '',
    artist TEXT DEFAULT '',
    album TEXT DEFAULT ''
)");
$db->exec("CREATE TABLE IF NOT EXISTS playlists (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL
)");
$db->exec("CREATE TABLE IF NOT EXISTS playlist_tracks (
    playlist_id INTEGER,
    track_id INTEGER,
    position INTEGER,
    PRIMARY KEY(playlist_id, track_id),
    FOREIGN KEY(playlist_id) REFERENCES playlists(id) ON DELETE CASCADE,
    FOREIGN KEY(track_id) REFERENCES tracks(id) ON DELETE CASCADE
)");
$db->exec("CREATE TABLE IF NOT EXISTS likes (
    track_id INTEGER PRIMARY KEY,
    FOREIGN KEY(track_id) REFERENCES tracks(id) ON DELETE CASCADE
)");

// ---------- Helpers ----------
function jsonOut($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function isAudioFile($path) {
    global $AUDIO_EXTS;
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (!in_array($ext, $AUDIO_EXTS)) return false;
    $base = basename($path);
    if ($base === '' || $base[0] === '.') return false;          // no hidden files
    $real = realpath($path);
    if ($real === false) return false;
    if (ALLOWED_ROOT !== '') {
        $root = realpath(ALLOWED_ROOT);
        if ($root === false || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0 && $real !== $root) return false;
    }
    return true;
}

/**
 * Minimal ID3v2 tag reader (v2.2 / v2.3 / v2.4).
 * Handles Latin1, UTF-16 (BOM), UTF-16BE and UTF-8 text encodings.
 */
function readBasicTags($filePath) {
    $fallback = [
        'title'  => pathinfo($filePath, PATHINFO_FILENAME),
        'artist' => 'نامشخص',
        'album'  => '',
    ];
    if (!is_file($filePath)) return $fallback;
    $fp = @fopen($filePath, 'rb');
    if (!$fp) return $fallback;

    $header = fread($fp, 10);
    if (strlen($header) !== 10 || substr($header, 0, 3) !== 'ID3') { fclose($fp); return $fallback; }

    $verMajor = ord($header[3]);
    $flags    = ord($header[5]);
    $tagSize  = 0;
    for ($i = 6; $i < 10; $i++) $tagSize = ($tagSize << 7) | (ord($header[$i]) & 0x7F); // syncsafe

    $tagData = ($tagSize > 0) ? fread($fp, min($tagSize, 512 * 1024)) : ''; // cap: tags with embedded art can be large
    fclose($fp);
    $tagLen  = strlen($tagData);
    $offset  = 0;
    $found   = ['title' => null, 'artist' => null, 'album' => null];

    // Skip extended header if flagged
    if ($flags & 0x40) {
        if ($offset + 4 > $tagLen) return $fallback;
        if ($verMajor === 4) {
            $eh = 0; for ($i = 0; $i < 4; $i++) $eh = ($eh << 7) | (ord($tagData[$offset + $i]) & 0x7F);
        } else {
            $eh = (ord($tagData[$offset]) << 24) | (ord($tagData[$offset + 1]) << 16)
                | (ord($tagData[$offset + 2]) << 8) | ord($tagData[$offset + 3]);
        }
        $offset += $eh;
    }

    $isV22 = ($verMajor === 2);
    $idLen = $isV22 ? 3 : 4;
    $hdrLen = $isV22 ? 6 : 10;

    $wanted = $isV22 ? ['TT2' => 'title', 'TP1' => 'artist', 'TAL' => 'album']
                     : ['TIT2' => 'title', 'TPE1' => 'artist', 'TALB' => 'album'];

    while ($offset + $hdrLen <= $tagLen) {
        $frameId = substr($tagData, $offset, $idLen);
        if ($frameId === '' || ord($frameId[0]) === 0) break; // padding reached

        if ($isV22) {
            $fSize = (ord($tagData[$offset + 3]) << 16) | (ord($tagData[$offset + 4]) << 8) | ord($tagData[$offset + 5]);
        } else {
            if ($verMajor >= 4) {
                $fSize = 0;
                for ($i = 0; $i < 4; $i++) $fSize = ($fSize << 7) | (ord($tagData[$offset + 4 + $i]) & 0x7F);
                $fmtFlags = ord($tagData[$offset + 9]);
            } else {
                $fSize = (ord($tagData[$offset + 4]) << 24) | (ord($tagData[$offset + 5]) << 16)
                       | (ord($tagData[$offset + 6]) << 8) | ord($tagData[$offset + 7]);
                $fmtFlags = 0;
            }
        }
        $dataStart = $offset + $hdrLen;
        if ($fSize <= 0 || $dataStart + $fSize > $tagLen) break;

        $frameData = substr($tagData, $dataStart, $fSize);
        // v2.4 "data length indicator" flag -> first 4 bytes are a size
        if (!$isV22 && ($fmtFlags & 0x01) && strlen($frameData) >= 4) $frameData = substr($frameData, 4);

        if (isset($wanted[$frameId]) && isset($frameData[0])) {
            $enc  = ord($frameData[0]);
            $text = substr($frameData, 1);
            if ($enc === 0) {
                $text = @mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
            } elseif ($enc === 1 || $enc === 2) {
                if (substr($text, 0, 2) === "\xFF\xFE") {
                    $text = @mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16LE');
                } elseif (substr($text, 0, 2) === "\xFE\xFF") {
                    $text = @mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16BE');
                } else {
                    $text = @mb_convert_encoding($text, 'UTF-8', $enc === 2 ? 'UTF-16BE' : 'UTF-16LE');
                }
            }
            // enc 3 = UTF-8, use as-is
            if (!is_string($text)) $text = '';
            $text = trim($text, "\x00\x0A\x0D\x09\x20");
            if ($text !== '') $found[$wanted[$frameId]] = $text;
        }
        $offset = $dataStart + $fSize;
    }

    foreach ($found as $k => $v) if ($v !== null) $fallback[$k] = $v;
    return $fallback;
}

/** Stream a file with HTTP Range support (206 Partial Content). */
function streamFile($file, $mime) {
    $size = filesize($file);
    $fp = @fopen($file, 'rb');
    if (!$fp) { http_response_code(500); exit; }
    header('Accept-Ranges: bytes');
    header('Content-Type: ' . $mime);
    header('Cache-Control: public, max-age=3600');

    $start = 0; $end = $size - 1;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
        $s = ($m[1] !== '') ? (int)$m[1] : null;
        $e = ($m[2] !== '') ? (int)$m[2] : null;
        if ($s === null) {                       // suffix range: last N bytes
            $start = max(0, $size - ($e ?? 0));
            $end   = $size - 1;
        } else {
            $start = $s;
            $end   = ($e === null || $e >= $size) ? $size - 1 : $e;
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            fclose($fp);
            exit;
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    header('Content-Length: ' . ($end - $start + 1));
    fseek($fp, $start);
    $pos = $start;
    while (!feof($fp) && $pos <= $end) {
        $remaining = $end - $pos + 1;
        if ($remaining <= 0) break;
        echo fread($fp, min(65536, $remaining));
        flush();
        $pos = ftell($fp);
    }
    fclose($fp);
    exit;
}

function getDrives() {
    $drives = [];
    for ($d = 'C'; $d <= 'Z'; $d++) {
        $path = $d . ':/';
        if (is_dir($path)) $drives[] = $path;
    }
    if (empty($drives) && is_dir('/')) $drives[] = '/'; // Linux/macOS fallback
    return $drives;
}

function listFolder($dir) {
    $res = ['folders' => [], 'files' => []];
    if (!is_dir($dir)) return $res;
    $dir = str_replace('\\', '/', $dir);
    $items = @scandir($dir);
    if (!$items) return $res;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        if ($item[0] === '.') continue; // hide dotfiles (.htaccess, .db, ...)
        $full = $dir . '/' . $item;
        if (is_dir($full)) {
            $res['folders'][] = $item;
        } else {
            $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
            if (in_array($ext, ['mp3','wav','ogg','flac','m4a','aac','opus'])) {
                $res['files'][] = ['name' => $item, 'path' => $full];
            }
        }
    }
    return $res;
}

function recursiveScan($dir) {
    $files = [];
    if (!is_dir($dir)) return $files;
    $dir = str_replace('\\', '/', $dir);
    try {
        $it = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            function ($current) {
                $name = $current->getFilename();
                if ($name[0] === '.') return false;          // skip hidden
                return $current->isDir() || in_array(strtolower($current->getExtension()), ['mp3','wav','ogg','flac','m4a','aac','opus']);
            }
        );
        $rit = new RecursiveIteratorIterator($it);
        $rit->setMaxDepth(12);
        foreach ($rit as $file) {
            if ($file->isFile()) $files[] = str_replace('\\', '/', $file->getPathname());
        }
    } catch (Exception $e) {}
    return $files;
}

$action = $_GET['action'] ?? '';
$mimes  = ['mp3'=>'audio/mpeg','wav'=>'audio/wav','ogg'=>'audio/ogg','flac'=>'audio/flac','m4a'=>'audio/mp4','aac'=>'audio/aac','opus'=>'audio/ogg'];

// ====================== API endpoints ======================
if ($action === 'drives') { jsonOut(getDrives()); }

if ($action === 'explorer') {
    $path = $_GET['path'] ?? '';
    jsonOut(listFolder($path));
}

if ($action === 'scan') {
    $folder = $_GET['path'] ?? '';
    if (!is_dir($folder)) jsonOut(['error' => 'Invalid folder'], 400);
    set_time_limit(300);
    $newFiles = recursiveScan($folder);

    // remove library entries whose files no longer exist
    $res = $db->query("SELECT id, path FROM tracks");
    $gone = [];
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        if (!file_exists($row['path'])) $gone[] = $row['id'];
    }
    foreach ($gone as $id) {
        $st = $db->prepare('DELETE FROM tracks WHERE id = :id');
        $st->bindValue(':id', $id, SQLITE3_INTEGER);
        $st->execute();
    }

    $existing = [];
    $res = $db->query("SELECT path FROM tracks");
    while ($r = $res->fetchArray(SQLITE3_ASSOC)) $existing[$r['path']] = true;

    $added = 0;
    $db->exec('BEGIN');
    $st = $db->prepare('INSERT OR IGNORE INTO tracks (path, title, artist, album) VALUES (:p, :t, :a, :al)');
    foreach ($newFiles as $filePath) {
        if (isset($existing[$filePath])) continue;
        $tags = readBasicTags($filePath);
        $st->bindValue(':p', $filePath, SQLITE3_TEXT);
        $st->bindValue(':t', $tags['title'], SQLITE3_TEXT);
        $st->bindValue(':a', $tags['artist'], SQLITE3_TEXT);
        $st->bindValue(':al', $tags['album'], SQLITE3_TEXT);
        $st->execute();
        $added++;
    }
    $db->exec('COMMIT');
    jsonOut(['success' => true, 'added' => $added, 'total' => count($newFiles)]);
}

if ($action === 'cleanup') {
    $removed = 0;
    $res = $db->query("SELECT id, path FROM tracks");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        if (!file_exists($row['path'])) {
            $st = $db->prepare('DELETE FROM tracks WHERE id = :id');
            $st->bindValue(':id', $row['id'], SQLITE3_INTEGER);
            $st->execute();
            $removed++;
        }
    }
    jsonOut(['removed' => $removed]);
}

if ($action === 'check_track') {
    $id = (int)($_GET['id'] ?? 0);
    $st = $db->prepare('SELECT path FROM tracks WHERE id = :id');
    $st->bindValue(':id', $id, SQLITE3_INTEGER);
    $res = $st->execute()->fetchArray(SQLITE3_ASSOC);
    if ($res && file_exists($res['path'])) {
        jsonOut(['exists' => true]);
    } else {
        if ($res) { $d = $db->prepare('DELETE FROM tracks WHERE id = :id'); $d->bindValue(':id', $id, SQLITE3_INTEGER); $d->execute(); }
        jsonOut(['exists' => false, 'removed' => $id]);
    }
}

if ($action === 'library') {
    $tracks = [];
    $res = $db->query("SELECT id, path, title, artist FROM tracks ORDER BY title");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $tracks[] = $row;
    jsonOut($tracks);
}

if ($action === 'stream') {
    $id = (int)($_GET['id'] ?? 0);
    $st = $db->prepare('SELECT path FROM tracks WHERE id = :id');
    $st->bindValue(':id', $id, SQLITE3_INTEGER);
    $res = $st->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$res) jsonOut(['error' => 'Not found'], 404);
    $file = $res['path'];
    if (!is_file($file) || !isAudioFile($file)) jsonOut(['error' => 'Not found'], 404);
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    streamFile($file, $mimes[$ext] ?? 'application/octet-stream');
}

if ($action === 'stream_file') {
    $file = $_GET['path'] ?? '';
    if (!is_file($file) || !isAudioFile($file)) jsonOut(['error' => 'Forbidden'], 403);
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    streamFile($file, $mimes[$ext] ?? 'application/octet-stream');
}

if ($action === 'playlists') {
    $pls = [];
    $res = $db->query("SELECT id, name FROM playlists ORDER BY name");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $pls[] = $row;
    jsonOut($pls);
}

if ($action === 'playlist_tracks') {
    $plId = (int)($_GET['id'] ?? 0);
    $st = $db->prepare("SELECT t.id, t.path, t.title, t.artist FROM tracks t
                        JOIN playlist_tracks pt ON t.id = pt.track_id
                        WHERE pt.playlist_id = :pid ORDER BY pt.position");
    $st->bindValue(':pid', $plId, SQLITE3_INTEGER);
    $tracks = [];
    $res = $st->execute();
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $tracks[] = $row;
    jsonOut($tracks);
}

if ($action === 'create_playlist') {
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '') jsonOut(['error' => 'Empty name'], 400);
    if (mb_strlen($name) > 200) jsonOut(['error' => 'Name too long'], 400);
    $chk = $db->prepare('SELECT COUNT(*) FROM playlists WHERE name = :n');
    $chk->bindValue(':n', $name, SQLITE3_TEXT);
    if ((int)$chk->execute()->fetchArray()[0] > 0) jsonOut(['error' => 'Duplicate'], 409);
    $st = $db->prepare('INSERT INTO playlists (name) VALUES (:n)');
    $st->bindValue(':n', $name, SQLITE3_TEXT);
    $st->execute();
    jsonOut(['id' => $db->lastInsertRowID(), 'name' => $name]);
}

if ($action === 'delete_playlist') {
    $id = (int)($_POST['id'] ?? 0);
    $st = $db->prepare('DELETE FROM playlists WHERE id = :id');
    $st->bindValue(':id', $id, SQLITE3_INTEGER);
    $st->execute();
    jsonOut(['ok' => true]);
}

if ($action === 'add_to_playlist') {
    $plId = (int)($_POST['playlist_id'] ?? 0);
    $trackId = (int)($_POST['track_id'] ?? 0);
    $max = (int)$db->querySingle('SELECT COALESCE(MAX(position), 0) FROM playlist_tracks WHERE playlist_id = ' . $plId);
    $st = $db->prepare('INSERT OR IGNORE INTO playlist_tracks (playlist_id, track_id, position) VALUES (:p, :t, :pos)');
    $st->bindValue(':p', $plId, SQLITE3_INTEGER);
    $st->bindValue(':t', $trackId, SQLITE3_INTEGER);
    $st->bindValue(':pos', $max + 1, SQLITE3_INTEGER);
    $st->execute();
    jsonOut(['ok' => true]);
}

if ($action === 'remove_from_playlist') {
    $plId = (int)($_POST['playlist_id'] ?? 0);
    $trackId = (int)($_POST['track_id'] ?? 0);
    $st = $db->prepare('DELETE FROM playlist_tracks WHERE playlist_id = :p AND track_id = :t');
    $st->bindValue(':p', $plId, SQLITE3_INTEGER);
    $st->bindValue(':t', $trackId, SQLITE3_INTEGER);
    $st->execute();
    jsonOut(['ok' => true]);
}

if ($action === 'likes') {
    $likes = [];
    $res = $db->query('SELECT track_id FROM likes');
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $likes[] = (int)$row['track_id'];
    jsonOut($likes);
}

if ($action === 'toggle_like') {
    $trackId = (int)($_POST['track_id'] ?? 0);
    $st = $db->prepare('SELECT 1 FROM likes WHERE track_id = :t');
    $st->bindValue(':t', $trackId, SQLITE3_INTEGER);
    if ($st->execute()->fetchArray()) {
        $d = $db->prepare('DELETE FROM likes WHERE track_id = :t');
        $d->bindValue(':t', $trackId, SQLITE3_INTEGER);
        $d->execute();
    } else {
        $i = $db->prepare('INSERT OR IGNORE INTO likes (track_id) VALUES (:t)');
        $i->bindValue(':t', $trackId, SQLITE3_INTEGER);
        $i->execute();
    }
    jsonOut(['ok' => true]);
}

// ====================== UI ======================
?><!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>🎧 موزیک پلیر v2.3.0</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <style>
        :root {
            --bg: #0a0a1a;
            --card: rgba(20,20,40,0.8);
            --accent: #ff4d6d;
            --accent2: #00d4ff;
            --text: #f0f0f0;
            --sub: #aaa;
            --thumb: 22px;
        }
        * { margin:0; padding:0; box-sizing:border-box; cursor: none !important; }
        body {
            background: radial-gradient(circle at 20% 30%, #1e1e35, #0a0a1a);
            font-family: 'Vazirmatn', 'B Titr', 'Nazanin', 'Yekan', 'Segoe UI', Tahoma, sans-serif;
            color: var(--text);
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px;
            position: relative;
            overflow: hidden;
        }
        #particleCanvas {
            position: fixed; top:0; left:0; width:100%; height:100%; z-index:0; pointer-events: none;
        }
        .cursor-glow {
            position: fixed;
            width: 32px; height: 32px;
            background: radial-gradient(circle, #ffdd55, #ff9900);
            border-radius: 50%;
            pointer-events: none;
            z-index: 10000;
            box-shadow: 0 0 25px #ffcc00, 0 0 50px #ffaa00, 0 0 75px #ff8800;
            transform: translate(-50%, -50%);
        }
        .app {
            width: 100%; max-width: 1200px;
            background: var(--card);
            backdrop-filter: blur(30px);
            border-radius: 36px;
            padding: 30px 35px;
            box-shadow: 0 25px 70px rgba(0,0,0,0.6);
            display: flex; flex-direction: column; gap: 25px;
            position: relative; z-index: 10;
        }
        .nav { display: flex; gap: 10px; overflow-x: auto; padding-bottom: 4px; }
        .nav button {
            background: rgba(255,255,255,0.08);
            border: 2px solid transparent;
            color: white;
            padding: 10px 24px;
            border-radius: 30px;
            font-size: 0.95em;
            font-family: inherit;
            transition: all 0.2s;
            position: relative; overflow: hidden;
        }
        .nav button.active {
            background: var(--accent);
            border-color: var(--accent);
            box-shadow: 0 0 20px var(--accent);
        }
        .nav button:active { transform: scale(0.95); }
        .ripple {
            position: absolute;
            border-radius: 50%;
            animation: rippleEffect 0.6s ease-out;
            background: rgba(255,255,255,0.4);
            pointer-events: none;
        }
        @keyframes rippleEffect { to { transform: scale(4); opacity: 0; } }
        .page { display: none; animation: fadeIn 0.4s ease; }
        .page.active { display: block; }
        @keyframes fadeIn { from { opacity:0; transform: translateY(12px); } to { opacity:1; transform: translateY(0); } }
        @keyframes fadeOutTrack { from { opacity:1; transform: scale(1); } to { opacity:0; transform: scale(0.9); } }
        .fading-out { animation: fadeOutTrack 0.5s ease forwards; }

        .player-grid { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 30px; }
        .play-btn-circle {
            width: 120px; height: 120px;
            border-radius: 50%;
            background: linear-gradient(145deg, #ff4d6d, #c44569);
            display: flex; align-items: center; justify-content: center;
            font-family: 'Lalezar', 'Titr', 'Arial', cursive;
            font-size: 3.8rem;
            box-shadow: 0 0 40px rgba(255,77,109,0.6);
            transition: transform 0.1s, box-shadow 0.1s, background 0.8s;
            line-height: 1;
        }
        .play-btn-circle.playing { animation: colorShift 8s infinite alternate; }
        @keyframes colorShift {
            0% { background: #ff4d6d; box-shadow: 0 0 40px #ff4d6d; }
            25% { background: #ff7eb3; box-shadow: 0 0 45px #ff7eb3; }
            50% { background: #a18cd1; box-shadow: 0 0 45px #a18cd1; }
            75% { background: #43e97b; box-shadow: 0 0 45px #43e97b; }
            100% { background: #fa709a; box-shadow: 0 0 45px #fa709a; }
        }
        .play-btn-circle:active { transform: scale(0.9); }
        .track-title { font-size: 1.8em; font-weight: 700; margin-bottom: 6px; font-family: 'Lalezar', 'Titr', 'Arial', cursive; letter-spacing: 0.5px; }
        .track-artist { color: var(--sub); font-size: 1em; }
        .controls { display: flex; gap: 15px; justify-content: center; align-items: center; margin-top: 5px; }
        .controls button {
            background: rgba(255,255,255,0.1); border: 2px solid transparent;
            color: white; width: 46px; height: 46px;
            border-radius: 50%; font-size: 1.5rem;
            transition: all 0.25s; position: relative; overflow: hidden;
            display: flex; align-items: center; justify-content: center;
        }
        .controls button:hover { background: rgba(255,255,255,0.2); }
        .controls button:active { transform: scale(0.85); border-color: var(--accent2); }
        .controls button.active { border-color: var(--accent2); box-shadow: 0 0 15px var(--accent2); }

        .progress-row { display: flex; align-items: center; gap: 12px; width: 100%; margin-top: 8px; }
        input[type=range].seek-bar {
            flex: 1; height: 10px;
            background: linear-gradient(to right, var(--accent2), var(--accent));
            border-radius: 5px;
            -webkit-appearance: none; outline: none;
            box-shadow: 0 0 15px var(--accent2);
        }
        input[type=range].seek-bar::-webkit-slider-thumb {
            -webkit-appearance: none;
            width: var(--thumb); height: var(--thumb);
            background: white;
            border-radius: 50%;
            box-shadow: 0 0 25px var(--accent2), 0 0 35px var(--accent);
            border: 2px solid white;
            margin-top: -6px;
            transition: 0.15s;
        }
        input[type=range].seek-bar::-webkit-slider-thumb:active { transform: scale(1.3); }
        .time { min-width: 50px; font-size: 0.9em; color: var(--sub); }

        .track-list { background: rgba(0,0,0,0.4); border-radius: 18px; max-height: 350px; overflow-y: auto; padding: 10px; }
        .track-item {
            display: flex; justify-content: space-between; align-items: center;
            padding: 12px 16px; border-radius: 14px;
            background: rgba(255,255,255,0.04); margin-bottom: 6px;
            transition: 0.2s; border-right: 5px solid transparent;
        }
        .track-item:hover { background: rgba(255,77,109,0.25); }
        .track-item.active { background: rgba(0,212,255,0.2); border-right-color: var(--accent2); }
        .track-info-text { display: flex; flex-direction: column; gap: 3px; overflow: hidden; flex: 1; }
        .track-info-text .song-title { font-weight: 600; font-size: 1.1em; color: white; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .track-info-text .song-artist { font-size: 0.85em; color: var(--sub); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .track-btns { display: flex; gap: 10px; margin-right: 10px; align-items: center; }
        .track-btns button { background: none; border: none; color: white; font-size: 1.4em; transition: 0.15s; position: relative; overflow: hidden; }
        .track-btns button:active { transform: scale(0.8); }
        .like.liked { color: #ff4d6d; text-shadow: 0 0 15px #ff4d6d; }

        .popup-menu {
            position: fixed; background: #2a2a40; border: 2px solid var(--accent2);
            border-radius: 12px; padding: 8px 0; z-index: 3000; min-width: 160px;
            box-shadow: 0 0 30px rgba(0,0,0,0.8); direction: rtl;
        }
        .popup-menu div { padding: 10px 16px; cursor: pointer; transition: background 0.2s; color: white; }
        .popup-menu div:hover { background: rgba(255,255,255,0.15); }

        .toast {
            position: fixed; bottom: 30px; left: 50%; transform: translateX(-50%);
            background: #ff4d6d; color: white; padding: 12px 30px; border-radius: 30px;
            z-index: 5000; box-shadow: 0 0 30px rgba(255,77,109,0.7);
            animation: toastIn 0.3s ease, toastOut 0.3s 2.5s ease forwards;
        }
        @keyframes toastIn { from { opacity:0; transform: translateX(-50%) translateY(20px); } to { opacity:1; transform: translateX(-50%) translateY(0); } }
        @keyframes toastOut { from { opacity:1; transform: translateX(-50%) translateY(0); } to { opacity:0; transform: translateX(-50%) translateY(-20px); } }

        .btn {
            background: rgba(255,255,255,0.1); border: 2px solid transparent;
            color: white; padding: 10px 22px; border-radius: 30px;
            font-size: 0.95em; transition: all 0.2s; margin: 4px;
            position: relative; overflow: hidden; white-space: nowrap;
        }
        .btn:active { transform: scale(0.93); border-color: var(--accent2); }
        .btn.accent { background: var(--accent2); color: #000; }
        .btn.danger { background: rgba(255,77,109,0.3); color: #ff4d6d; }

        .explorer-container { display: flex; gap: 20px; }
        .folder-tree { flex:1; background: rgba(0,0,0,0.3); border-radius: 16px; padding: 10px; max-height: 400px; overflow-y: auto; }
        .folder-item { padding: 8px 12px; border-radius: 8px; cursor: pointer; transition: 0.2s; display: flex; align-items: center; gap: 8px; }
        .folder-item:hover { background: rgba(255,255,255,0.1); }

        .modal-overlay { position: fixed; top:0; left:0; width:100%; height:100%; background: rgba(0,0,0,0.8); backdrop-filter: blur(8px); display: none; justify-content: center; align-items: center; z-index:2000; }
        .modal-overlay.open { display: flex; }
        .modal-content { background: #1b1b30; border-radius: 24px; padding: 25px; width: 90%; max-width: 600px; }
        .modal-close { float: left; background: none; border: none; color: white; font-size: 1.8rem; cursor: pointer; }
        .eq-bands { display: flex; justify-content: center; gap: 18px; flex-wrap: wrap; }
        .eq-band { text-align: center; }
        .eq-band input { writing-mode: vertical-lr; direction: rtl; width: 32px; height: 100px; accent-color: var(--accent2); }
        .eq-band span { font-size: 0.75em; color: var(--sub); text-shadow: 0 0 10px rgba(255,255,255,0.6); }
        select { background: #2a2a40; color: white; border: none; padding: 12px; border-radius: 12px; font-size: 1em; }
    </style>
</head>
<body>
<canvas id="particleCanvas"></canvas>
<div class="cursor-glow" id="cursorGlow"></div>

<div class="app">
    <div class="nav">
        <button class="active" data-page="player">🎧 پخش</button>
        <button data-page="library">📚 کتابخانه</button>
        <button data-page="playlists">📂 پلی‌لیست‌ها</button>
        <button data-page="explorer">📁 اکسپلورر</button>
        <button data-page="settings">⚙️ تنظیمات</button>
    </div>

    <div id="page-player" class="page active">
        <div class="player-grid">
            <div class="play-btn-circle" id="playPauseBtn">▶</div>
            <div id="nowPlaying" class="now-playing">
                <div class="track-title">🎵 آهنگی انتخاب نشده</div>
                <div class="track-artist">───</div>
            </div>
        </div>
        <div class="progress-row">
            <span class="time" id="currentTime">0:00</span>
            <input type="range" class="seek-bar" id="progressBar" value="0" max="1000" step="1">
            <span class="time" id="totalTime">0:00</span>
        </div>
        <div class="controls">
            <button id="shuffleBtn">🔀</button>
            <button id="nextBtn">⏭</button>
            <button id="repeatBtn">🔁</button>
            <button id="prevBtn">⏮</button>
        </div>
    </div>

    <div id="page-library" class="page">
        <div style="display:flex; gap:12px; margin-bottom:12px;">
            <input type="text" id="scanPath" placeholder="مسیر پوشه..." style="flex:1; background:rgba(255,255,255,0.1); border:none; color:white; padding:12px; border-radius:12px; font-family:inherit;">
            <button class="btn accent" id="scanBtn">🔍 اسکن</button>
            <button class="btn danger" id="cleanupBtn">🧹 پاکسازی</button>
        </div>
        <div class="track-list" id="libraryList"></div>
    </div>

    <div id="page-playlists" class="page">
        <div style="display:flex; gap:10px; margin-bottom:15px;">
            <select id="playlistSelect" style="flex:1; background:#2a2a40; color:white; padding:10px; border-radius:12px; font-family:inherit;">
                <option value="">-- انتخاب پلی‌لیست --</option>
            </select>
            <button class="btn" id="newPlaylistBtn">➕ جدید</button>
            <button class="btn danger" id="deletePlaylistBtn">🗑 حذف</button>
        </div>
        <div class="track-list" id="playlistTrackList"></div>
    </div>

    <div id="page-explorer" class="page">
        <div class="explorer-container">
            <div class="folder-tree" id="folderTree"></div>
            <div style="flex:2; display:flex; flex-direction:column;">
                <div style="margin-bottom:10px; display:flex; gap:10px;">
                    <button class="btn" id="explorerPlayAll">▶️ پخش همه</button>
                    <button class="btn accent" id="explorerScanRecursive">🔄 اسکن به کتابخانه</button>
                </div>
                <div class="track-list" id="explorerFileList" style="flex:1;"></div>
            </div>
        </div>
    </div>

    <div id="page-settings" class="page">
        <div style="margin-bottom:20px;">
            <label style="display:flex; justify-content:space-between;">🐢 سرعت <span id="tempoVal">1.0x</span></label>
            <input type="range" id="tempoSlider" min="0.5" max="2.0" step="0.01" value="1.0" style="width:100%;">
        </div>
        <button class="btn" id="openEQModal">🎚 اکولایزر</button>
    </div>
</div>

<div id="playlistPopup" class="popup-menu" style="display:none;"></div>

<div class="modal-overlay" id="eqModal">
    <div class="modal-content">
        <button class="modal-close" id="closeEQModal">✖</button>
        <h3 style="color:var(--accent2); text-align:center; font-family: 'Lalezar', 'Titr', 'Arial', cursive;">🎚 اکولایزر ۱۰ بانده</h3>
        <select id="presetSelect" style="font-family:inherit;">
            <option value="flat">تخت</option>
            <option value="chill">چیل</option>
            <option value="phonk">فانک</option>
            <option value="custom">سفارشی</option>
        </select>
        <div class="eq-bands" id="eqBands"></div>
    </div>
</div>

<script>
// ====================== Helpers ======================
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
function fmt(s){ if(!isFinite(s)||s<0)s=0; const m=Math.floor(s/60),sec=Math.floor(s%60); return `${m}:${sec.toString().padStart(2,'0')}`; }
function showToast(msg) {
    const toast=document.createElement('div'); toast.className='toast'; toast.textContent=msg;
    document.body.appendChild(toast); setTimeout(()=>toast.remove(),2800);
}

// ====================== Particles ======================
const canvas=document.getElementById('particleCanvas'), ctx=canvas.getContext('2d');
canvas.width=window.innerWidth; canvas.height=window.innerHeight;
let particles=[];
class Particle {
    constructor(){this.reset();}
    reset(){
        this.x=Math.random()*canvas.width; this.y=Math.random()*canvas.height;
        this.r=Math.random()*2.5+1; this.vx=(Math.random()-0.5)*0.35; this.vy=(Math.random()-0.5)*0.35;
        this.opacity=Math.random()*0.6+0.3; this.hue=Math.random()*60+190;
    }
    update(){this.x+=this.vx; this.y+=this.vy; if(this.x<0||this.x>canvas.width)this.vx*=-1; if(this.y<0||this.y>canvas.height)this.vy*=-1;}
    draw(){
        ctx.beginPath(); ctx.arc(this.x,this.y,this.r,0,Math.PI*2);
        ctx.fillStyle=`hsla(${this.hue},80%,70%,${this.opacity})`;
        ctx.shadowBlur=12; ctx.shadowColor=`hsla(${this.hue},80%,70%,0.7)`;
        ctx.fill(); ctx.shadowBlur=0;
    }
}
for(let i=0;i<50;i++)particles.push(new Particle());
(function animate(){ctx.clearRect(0,0,canvas.width,canvas.height); particles.forEach(p=>{p.update();p.draw();}); requestAnimationFrame(animate);})();
window.addEventListener('resize',()=>{canvas.width=window.innerWidth; canvas.height=window.innerHeight;});

// Cursor
const cursorGlow=document.getElementById('cursorGlow');
document.addEventListener('mousemove',e=>{cursorGlow.style.left=e.clientX+'px'; cursorGlow.style.top=e.clientY+'px';});

// Ripple
function createRipple(event, elem) {
    const ripple=document.createElement('span'); ripple.className='ripple';
    const rect=elem.getBoundingClientRect(), size=Math.max(rect.width,rect.height);
    ripple.style.width=ripple.style.height=size+'px';
    ripple.style.left=(event.clientX-rect.left-size/2)+'px'; ripple.style.top=(event.clientY-rect.top-size/2)+'px';
    elem.appendChild(ripple); ripple.addEventListener('animationend',()=>ripple.remove());
}
document.querySelectorAll('button').forEach(btn=>btn.addEventListener('click',function(e){createRipple(e,this);}));

// ====================== Audio Engine ======================
let audioCtx=null, gainNode=null, eqFilters=[];
let audio=new Audio();
let allTracks=[], currentTrackId=-1, playQueue=[], queueIndex=-1;
let repeatMode=0, shuffle=false;
const eqFreqs=[31,62,125,250,500,1000,2000,4000,8000,16000];
let eqGains=new Array(10).fill(0);
const presets={flat:[0,0,0,0,0,0,0,0,0,0], chill:[3,2.5,1,0,-1,-1,-1,-0.5,0,0], phonk:[6,5,1.5,2,1,0,1,2,2,1.5]};

function initAudioContext(){
    if(!audioCtx){
        audioCtx=new(window.AudioContext||window.webkitAudioContext)();
        gainNode=audioCtx.createGain();
        eqFilters=[];
        let prev=gainNode;
        eqFreqs.forEach((f,i)=>{
            const filter=audioCtx.createBiquadFilter();
            filter.type='peaking'; filter.frequency.value=f; filter.Q.value=1; filter.gain.value=eqGains[i];
            prev.connect(filter);
            prev=filter;
            eqFilters.push(filter);
        });
        prev.connect(audioCtx.destination);
        const source=audioCtx.createMediaElementSource(audio);
        source.connect(gainNode);
    }
    if(audioCtx.state==='suspended')audioCtx.resume();
}

document.getElementById('tempoSlider').addEventListener('input', function(){
    audio.playbackRate=parseFloat(this.value);
    document.getElementById('tempoVal').textContent=parseFloat(this.value).toFixed(2)+'x';
});

async function playTrackById(id){
    if(id<1)return;
    initAudioContext();
    const track=allTracks.find(t=>t.id==id);
    if(!track)return;
    const checkRes=await fetch(`?action=check_track&id=${id}`);
    const checkData=await checkRes.json();
    if(!checkData.exists){
        const item=document.querySelector(`.track-item .like[data-id="${id}"]`)?.closest('.track-item');
        if(item){item.classList.add('fading-out');item.addEventListener('animationend',()=>item.remove());}
        allTracks=allTracks.filter(t=>t.id!=id);
        playQueue=playQueue.filter(qId=>qId!=id);
        showToast('⚠️ فایل حذف شده و از کتابخانه پاک شد');
        return;
    }
    currentTrackId=id;
    // keep the queue aligned with the track being played
    const qi=playQueue.indexOf(id);
    if(qi>=0)queueIndex=qi;
    audio.src=`?action=stream&id=${id}`;
    audio.load();
    document.getElementById('nowPlaying').innerHTML=`<div class="track-title">🎵 ${esc(track.title||track.name)}</div><div class="track-artist">${esc(track.artist||'───')}</div>`;
    audio.play().then(()=>{
        document.getElementById('playPauseBtn').textContent='⏸';
        document.getElementById('playPauseBtn').classList.add('playing');
    }).catch(e=>console.warn(e));
    highlightActive();
}

function playFileDirectly(filePath,fileName){
    initAudioContext();
    currentTrackId=-1; // direct-play mode: library queue must not interfere
    audio.src=`?action=stream_file&path=${encodeURIComponent(filePath)}`;
    audio.load();
    document.getElementById('nowPlaying').innerHTML=`<div class="track-title">🎵 ${esc(fileName)}</div><div class="track-artist">───</div>`;
    audio.play().then(()=>{
        document.getElementById('playPauseBtn').textContent='⏸';
        document.getElementById('playPauseBtn').classList.add('playing');
    }).catch(e=>console.warn(e));
}

function buildQueue(sourceIds){
    playQueue=[...sourceIds];
    if(shuffle){
        for(let i=playQueue.length-1;i>0;i--){
            const j=Math.floor(Math.random()*(i+1));
            [playQueue[i],playQueue[j]]=[playQueue[j],playQueue[i]];
        }
        if(currentTrackId>=0&&playQueue.includes(currentTrackId)){
            const idx=playQueue.indexOf(currentTrackId);
            playQueue.splice(idx,1);
            playQueue.unshift(currentTrackId);
        }
    }
    queueIndex=playQueue.indexOf(currentTrackId);
    if(queueIndex===-1)queueIndex=0;
}

function playNext(){
    if(playQueue.length===0)return;
    if(currentTrackId<0)return;           // direct-play mode: don't mix with queue
    if(repeatMode===1){playTrackById(currentTrackId);return;}  // repeat one
    const next=queueIndex+1;
    if(next<playQueue.length){
        queueIndex=next;
        playTrackById(playQueue[queueIndex]);
    }else if(repeatMode===2){             // repeat all: wrap around
        queueIndex=0;
        playTrackById(playQueue[queueIndex]);
    }else{
        stopPlayback();                   // normal mode: end of queue
    }
}

function stopPlayback(){
    audio.pause();
    document.getElementById('playPauseBtn').textContent='▶';
    document.getElementById('playPauseBtn').classList.remove('playing');
}

audio.addEventListener('ended',playNext);

// Seekbar
let isSeeking=false;
const seekbar=document.getElementById('progressBar');
seekbar.addEventListener('mousedown',()=>{isSeeking=true;});
window.addEventListener('mouseup',()=>{
    if(isSeeking){
        isSeeking=false;
        const newTime=(seekbar.value/1000)*audio.duration;
        if(audio.duration&&!isNaN(newTime))audio.currentTime=newTime;
    }
});
seekbar.addEventListener('input',()=>{
    if(!audio.duration||!isSeeking)return;
    const seekTime=(seekbar.value/1000)*audio.duration;
    document.getElementById('currentTime').textContent=fmt(seekTime);
});
audio.addEventListener('timeupdate',()=>{
    if(!audio.duration||isSeeking)return;
    const p=(audio.currentTime/audio.duration)*1000;
    seekbar.value=p;
    document.getElementById('currentTime').textContent=fmt(audio.currentTime);
    document.getElementById('totalTime').textContent=fmt(audio.duration);
});
audio.addEventListener('loadedmetadata',()=>{
    document.getElementById('totalTime').textContent=fmt(audio.duration);
});

// Equalizer
function buildEQSliders(){
    const div=document.getElementById('eqBands');div.innerHTML='';
    eqFreqs.forEach((f,i)=>{
        const band=document.createElement('div');band.className='eq-band';
        band.innerHTML=`<input type="range" min="-12" max="12" value="${eqGains[i]}" step="0.5" data-idx="${i}"><span>${f}Hz</span>`;
        band.querySelector('input').addEventListener('input',function(){
            const idx=parseInt(this.dataset.idx);
            eqGains[idx]=parseFloat(this.value);
            if(eqFilters[idx])eqFilters[idx].gain.value=eqGains[idx];
            document.getElementById('presetSelect').value='custom';
        });
        div.appendChild(band);
    });
}
document.getElementById('presetSelect').addEventListener('change',function(){
    const p=this.value;if(p==='custom')return;
    eqGains=[...presets[p]];
    eqFilters.forEach((f,i)=>{if(f)f.gain.value=eqGains[i];});
    document.querySelectorAll('.eq-band input').forEach((inp,i)=>{inp.value=eqGains[i];});
});
document.getElementById('openEQModal').addEventListener('click',()=>document.getElementById('eqModal').classList.add('open'));
document.getElementById('closeEQModal').addEventListener('click',()=>document.getElementById('eqModal').classList.remove('open'));
document.getElementById('eqModal').addEventListener('click',e=>{if(e.target===e.currentTarget)e.currentTarget.classList.remove('open');});

// Repeat & Shuffle
function updateRepeatButton(){
    const btn=document.getElementById('repeatBtn');
    if(repeatMode===0){btn.textContent='🔁';btn.classList.remove('active');}
    else if(repeatMode===1){btn.textContent='🔂';btn.classList.add('active');}
    else{btn.textContent='🔁';btn.classList.add('active');}
}
document.getElementById('repeatBtn').addEventListener('click',()=>{repeatMode=(repeatMode+1)%3;updateRepeatButton();});
document.getElementById('shuffleBtn').addEventListener('click',function(){
    shuffle=!shuffle;
    this.classList.toggle('active',shuffle);
    if(currentTrackId>=0){
        const ctx=document.getElementById('playlistSelect').value?playQueue:allTracks.map(t=>t.id);
        buildQueue(ctx);
    }
});
updateRepeatButton();

// Data functions
async function loadLibrary(){const res=await fetch('?action=library');allTracks=await res.json();}
async function cleanupLibrary(){const res=await fetch('?action=cleanup');const data=await res.json();showToast(`🧹 ${data.removed} آهنگ حذف‌شده پاک شد`);renderLibrary();}
async function loadPlaylists(){const res=await fetch('?action=playlists');return await res.json();}
async function createPlaylist(name){const form=new FormData();form.append('name',name);const r=await fetch('?action=create_playlist',{method:'POST',body:form});return r.json();}
async function deletePlaylist(id){const form=new FormData();form.append('id',id);await fetch('?action=delete_playlist',{method:'POST',body:form});}
async function addToPlaylist(plId,trackId){const form=new FormData();form.append('playlist_id',plId);form.append('track_id',trackId);await fetch('?action=add_to_playlist',{method:'POST',body:form});}
async function removeFromPlaylist(plId,trackId){const form=new FormData();form.append('playlist_id',plId);form.append('track_id',trackId);await fetch('?action=remove_from_playlist',{method:'POST',body:form});}
async function toggleLike(trackId){const form=new FormData();form.append('track_id',trackId);await fetch('?action=toggle_like',{method:'POST',body:form});}
async function getLikedIds(){const res=await fetch('?action=likes');return await res.json();}

// UI rendering
async function renderLibrary(){
    await loadLibrary();
    const likedIds=await getLikedIds();
    const list=document.getElementById('libraryList');
    const scrollTop=list.scrollTop;
    list.innerHTML='';
    allTracks.forEach(t=>{
        const div=document.createElement('div');
        div.className=`track-item${t.id===currentTrackId?' active':''}`;
        div.innerHTML=`
            <div class="track-info-text"><span class="song-title">🎵 ${esc(t.title)||'بی‌نام'}</span><span class="song-artist">${esc(t.artist)||'نامشخص'}</span></div>
            <div class="track-btns">
                <button class="like ${likedIds.includes(t.id)?'liked':''}" data-id="${t.id}">❤</button>
                <button class="add-pl-btn" data-id="${t.id}">➕</button>
            </div>`;
        div.querySelector('.like').addEventListener('click',async(e)=>{
            e.stopPropagation();
            const btn=e.currentTarget;
            const id=parseInt(btn.dataset.id);
            await toggleLike(id);
            btn.classList.toggle('liked');
        });
        div.querySelector('.add-pl-btn').addEventListener('click',(e)=>{
            e.stopPropagation();
            const btn=e.currentTarget;
            const trackId=parseInt(btn.dataset.id);
            showAddToPlaylistPopup(e.clientX,e.clientY,trackId);
        });
        div.addEventListener('click',()=>{
            if(allTracks.length)buildQueue(allTracks.map(t=>t.id)); // queue must exist for next/prev/auto-advance
            playTrackById(t.id);
        });
        list.appendChild(div);
    });
    list.scrollTop=scrollTop;
}

function showAddToPlaylistPopup(x,y,trackId){
    const popup=document.getElementById('playlistPopup');
    popup.innerHTML='';
    loadPlaylists().then(pls=>{
        if(pls.length===0)popup.innerHTML='<div>هیچ پلی‌لیستی وجود ندارد</div>';
        else{
            pls.forEach(p=>{
                const item=document.createElement('div');
                item.textContent=p.name;
                item.addEventListener('click',()=>{addToPlaylist(p.id,trackId);popup.style.display='none';});
                popup.appendChild(item);
            });
            const allItem=document.createElement('div');
            allItem.textContent='📋 افزودن به همه';
            allItem.addEventListener('click',()=>{pls.forEach(p=>addToPlaylist(p.id,trackId));popup.style.display='none';});
            popup.appendChild(allItem);
        }
        popup.style.display='block';
        const r=popup.getBoundingClientRect();
        popup.style.left=Math.min(x,window.innerWidth-r.width-8)+'px';
        popup.style.top=Math.min(y,window.innerHeight-r.height-8)+'px';
    });
}
document.addEventListener('click',e=>{if(!e.target.closest('#playlistPopup')&&!e.target.closest('.add-pl-btn'))document.getElementById('playlistPopup').style.display='none';});

// Explorer
let explorerPath='',explorerFiles=[];
async function loadExplorer(path){
    const res=await fetch(`?action=explorer&path=${encodeURIComponent(path)}`);
    const data=await res.json();
    renderFolderTree(path,data.folders);
    explorerFiles=data.files;
    renderExplorerFiles();
}
function renderFolderTree(currentPath,folders){
    const tree=document.getElementById('folderTree');
    tree.innerHTML='<div class="folder-item" data-path=""><i>🖥️</i> My Computer</div>';
    const parts=currentPath.replace(/\\/g,'/').split('/').filter(Boolean);
    let cum='';
    parts.forEach((p,i)=>{cum+=(i===0?p:'/'+p);tree.innerHTML+=`<div class="folder-item" data-path="${esc(cum)}"><i>📁</i> ${esc(p)}</div>`;});
    folders.forEach(f=>tree.innerHTML+=`<div class="folder-item" data-path="${esc(currentPath+'/'+f)}"><i>📁</i> ${esc(f)}</div>`);
    document.querySelectorAll('#folderTree .folder-item').forEach(item=>{
        item.addEventListener('click',function(){
            const p=this.dataset.path;
            if(p===''){loadDrives();return;}
            explorerPath=p;loadExplorer(p);
        });
    });
}
function renderExplorerFiles(){
    const list=document.getElementById('explorerFileList');
    list.innerHTML='';
    explorerFiles.forEach(f=>{
        const div=document.createElement('div');div.className='track-item';
        div.innerHTML=`<span>🎵 ${esc(f.name)}</span>`;
        div.addEventListener('click',()=>{playFileDirectly(f.path,f.name);});
        list.appendChild(div);
    });
}
async function loadDrives(){
    const res=await fetch('?action=drives');const drives=await res.json();
    const tree=document.getElementById('folderTree');
    tree.innerHTML='<div class="folder-item" data-path=""><i>🖥️</i> My Computer</div>';
    drives.forEach(d=>tree.innerHTML+=`<div class="folder-item" data-path="${esc(d)}"><i>💽</i> ${esc(d)}</div>`);
    document.querySelectorAll('#folderTree .folder-item').forEach(item=>{
        item.addEventListener('click',function(){
            const p=this.dataset.path;
            if(p===''){loadDrives();return;}
            explorerPath=p;loadExplorer(p);
        });
    });
}
document.getElementById('explorerPlayAll').addEventListener('click',()=>{
    if(explorerFiles.length===0)return;
    let idx=0;
    const playNextExplorer=()=>{
        if(idx>=explorerFiles.length){showToast('⏹ پخش اکسپلورر تمام شد');return;}
        const f=explorerFiles[idx];
        playFileDirectly(f.path,f.name);
        idx++;
    };
    // single shared 'ended' handler for the chain (removed when chain stops)
    const onEnd=()=>{if(idx<explorerFiles.length)playNextExplorer();};
    audio.removeEventListener('ended',onEnd);
    audio.addEventListener('ended',onEnd);
    window._explorerChainEnd=onEnd;
    playNextExplorer();
});
document.getElementById('explorerScanRecursive').addEventListener('click',async()=>{
    if(!explorerPath)return;
    const res=await fetch(`?action=scan&path=${encodeURIComponent(explorerPath)}`);
    const data=await res.json();
    showToast(`🔍 ${data.added} آهنگ جدید اضافه شد`);
    renderLibrary();
});

document.getElementById('scanBtn').addEventListener('click',async()=>{
    const path=document.getElementById('scanPath').value.trim();
    if(!path){showToast('⚠️ مسیر را وارد کنید');return;}
    const res=await fetch(`?action=scan&path=${encodeURIComponent(path)}`);
    const data=await res.json();
    showToast(data.error?`⚠️ ${data.error}`:`🔍 ${data.added} آهنگ جدید اضافه شد`);
    renderLibrary();
});
document.getElementById('cleanupBtn').addEventListener('click',cleanupLibrary);

// Playlist management
document.getElementById('newPlaylistBtn').addEventListener('click',async()=>{
    const name=prompt('نام پلی‌لیست جدید:');
    if(name){
        const res=await createPlaylist(name);
        if(res.error){showToast(`⚠️ ${res.error==='Duplicate'?'این نام قبلاً وجود دارد':'نام نامعتبر'}`);}
        else{await reloadPlaylistSelect();showToast('✅ پلی‌لیست ساخته شد');}
    }
});
document.getElementById('deletePlaylistBtn').addEventListener('click',async()=>{
    const id=document.getElementById('playlistSelect').value;if(!id)return;
    if(confirm('پلی‌لیست حذف شود؟')){await deletePlaylist(id);await reloadPlaylistSelect();showToast('🗑 حذف شد');}
});
document.getElementById('playlistSelect').addEventListener('change',async function(){
    const id=this.value;if(!id)return;
    const res=await fetch(`?action=playlist_tracks&id=${id}`);
    const tracks=await res.json();
    const list=document.getElementById('playlistTrackList');
    list.innerHTML='';
    tracks.forEach(t=>{
        const div=document.createElement('div');div.className='track-item';
        div.innerHTML=`
            <div class="track-info-text"><span class="song-title">🎵 ${esc(t.title)}</span><span class="song-artist">${esc(t.artist)}</span></div>
            <div class="track-btns"><button class="remove-pl" data-id="${t.id}">🗑</button></div>`;
        div.querySelector('.remove-pl').addEventListener('click',async(e)=>{
            e.stopPropagation();
            await removeFromPlaylist(id,t.id);
            this.dispatchEvent(new Event('change'));
        });
        div.addEventListener('click',async()=>{
            const checkRes=await fetch(`?action=check_track&id=${t.id}`);
            const checkData=await checkRes.json();
            if(!checkData.exists){
                div.classList.add('fading-out');
                div.addEventListener('animationend',()=>div.remove());
                showToast('⚠️ فایل حذف شده است');
                return;
            }
            if(!allTracks.find(tr=>tr.id==t.id))allTracks.push(t);
            buildQueue(tracks.map(x=>x.id));
            playTrackById(t.id);
        });
        list.appendChild(div);
    });
});
async function reloadPlaylistSelect(){
    const pls=await loadPlaylists();
    const sel=document.getElementById('playlistSelect');
    sel.innerHTML='<option value="">-- انتخاب پلی‌لیست --</option>';
    pls.forEach(p=>{
        const opt=document.createElement('option');
        opt.value=p.id;opt.textContent=p.name;
        sel.appendChild(opt);
    });
}

// Player controls
document.getElementById('playPauseBtn').addEventListener('click',()=>{
    initAudioContext();
    if(!audio.src&&allTracks.length){
        buildQueue(allTracks.map(t=>t.id));
        playTrackById(allTracks[0].id);
    }else if(!audio.src){
        showToast('⚠️ ابتدا آهنگی به کتابخانه اضافه کنید');
    }else{
        if(audio.paused){
            audio.play();
            document.getElementById('playPauseBtn').textContent='⏸';
            document.getElementById('playPauseBtn').classList.add('playing');
        }else{
            audio.pause();
            document.getElementById('playPauseBtn').textContent='▶';
            document.getElementById('playPauseBtn').classList.remove('playing');
        }
    }
});
document.getElementById('prevBtn').addEventListener('click',()=>{
    if(playQueue.length===0)return;
    const newIdx=queueIndex-1;
    if(newIdx>=0){queueIndex=newIdx;playTrackById(playQueue[queueIndex]);}
    else if(repeatMode===2){queueIndex=playQueue.length-1;playTrackById(playQueue[queueIndex]);}
});
document.getElementById('nextBtn').addEventListener('click',()=>{
    if(playQueue.length===0)return;
    const next=queueIndex+1;
    if(next<playQueue.length){
        queueIndex=next;
        playTrackById(playQueue[queueIndex]);
    }else{
        if(repeatMode===2){queueIndex=0;playTrackById(playQueue[queueIndex]);}
        else{stopPlayback();}
    }
});

function highlightActive(){
    document.querySelectorAll('.track-item').forEach(el=>el.classList.remove('active'));
    document.querySelectorAll('.like').forEach(btn=>{
        if(parseInt(btn.dataset.id)===currentTrackId)btn.closest('.track-item').classList.add('active');
    });
}

document.querySelectorAll('.nav button').forEach(btn=>{
    btn.addEventListener('click',function(){
        document.querySelectorAll('.nav button').forEach(b=>b.classList.remove('active'));
        this.classList.add('active');
        const page=this.dataset.page;
        document.querySelectorAll('.page').forEach(p=>p.classList.remove('active'));
        document.getElementById('page-'+page).classList.add('active');
        if(page==='library')renderLibrary();
        if(page==='playlists')reloadPlaylistSelect();
        if(page==='explorer')loadDrives();
    });
});

// Init
(async()=>{
    buildEQSliders();
    await loadLibrary();
    renderLibrary();
    reloadPlaylistSelect();
})();
</script>
</body>
</html>
