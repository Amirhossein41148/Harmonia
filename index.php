<?php
// ====================== Harmonia Music Player v3.1.1 ======================
// New in v3.0.0:
//  - PWA: installable on Android/iOS home screen (manifest.json + sw.js)
//  - Android/Termux support (setup-termux.sh), one-command setup, no root
//  - One-click launchers: start.bat (Windows), start.sh (Linux/macOS)
//  - Fixed RTL transport buttons (Previous/Next mirror in Farsi mode)
//  - README_Server.md: full server deployment guide (0-to-100)
//  - Album art (embedded APIC/PIC) on player + blurred background
//  - Instant library search
//  - Play queue panel (view/jump/remove/clear)
//  - Sleep timer (15/30/60 min)
//  - Media Session API + keyboard shortcuts
//  - Fixed floating ripple on like/equalizer-close buttons, toast stacking
//  - Unified play-queue engine (fixes repeat/next/prev in ALL modes)
//  - Explorer: like buttons, breadcrumb, back button, yellow highlight of current path
//  - Prettier transport controls (shuffle/prev/repeat/next)
// v2.3.0 security: prepared statements, audio-only streaming, DB outside webroot,
//  XSS escaping, foreign_keys=ON, HTTP Range, real ID3v2 parser
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

// Optional: restrict all file access to a single root (empty = full access).
if (!defined('ALLOWED_ROOT')) define('ALLOWED_ROOT', '');

$AUDIO_EXTS = ['mp3','wav','ogg','flac','m4a','aac','opus'];

// ---------- Database (outside direct web access where possible) ----------
$dataDir = null;
foreach ([dirname(__DIR__) . '/.harmonia-data', __DIR__ . '/data'] as $cand) {
    if ((is_dir($cand) || @mkdir($cand, 0755, true)) && is_writable($cand)) { $dataDir = $cand; break; }
}
if ($dataDir === null) $dataDir = __DIR__;
$dbFile = $dataDir . '/musicplayer.db';
$ht = $dataDir . '/.htaccess';
if (is_dir($dataDir) && strpos($dataDir, __DIR__) === 0 && !file_exists($ht)) {
    @file_put_contents($ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
}

// Migrate an existing database from older locations (webroot / ./data)
if (!file_exists($dbFile)) {
    foreach ([__DIR__ . '/musicplayer.db', __DIR__ . '/data/musicplayer.db'] as $legacy) {
        if (file_exists($legacy) && @copy($legacy, $dbFile)) {
            if ($legacy === __DIR__ . '/musicplayer.db') @unlink($legacy);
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
    if ($base === '' || $base[0] === '.') return false;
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
        'artist' => 'Unknown',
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
    for ($i = 6; $i < 10; $i++) $tagSize = ($tagSize << 7) | (ord($header[$i]) & 0x7F);

    $tagData = ($tagSize > 0) ? fread($fp, min($tagSize, 512 * 1024)) : '';
    fclose($fp);
    $tagLen  = strlen($tagData);
    $offset  = 0;
    $found   = ['title' => null, 'artist' => null, 'album' => null];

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
        if ($frameId === '' || ord($frameId[0]) === 0) break;

        if ($isV22) {
            $fSize = (ord($tagData[$offset + 3]) << 16) | (ord($tagData[$offset + 4]) << 8) | ord($tagData[$offset + 5]);
            $fmtFlags = 0;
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
            if (!is_string($text)) $text = '';
            $text = trim($text, "\x00\x0A\x0D\x09\x20");
            if ($text !== '') $found[$wanted[$frameId]] = $text;
        }
        $offset = $dataStart + $fSize;
    }

    foreach ($found as $k => $v) if ($v !== null) $fallback[$k] = $v;
    return $fallback;
}

/**
 * Extract embedded album art (APIC / PIC frame) from an ID3v2 tag.
 * Returns ['mime' => ..., 'data' => ...] or null when absent/unparsable.
 */
function extractAlbumArt($filePath) {
    if (!is_file($filePath)) return null;
    $fp = @fopen($filePath, 'rb');
    if (!$fp) return null;
    $header = fread($fp, 10);
    if (strlen($header) !== 10 || substr($header, 0, 3) !== 'ID3') { fclose($fp); return null; }

    $verMajor = ord($header[3]);
    $flags    = ord($header[5]);
    $tagSize  = 0;
    for ($i = 6; $i < 10; $i++) $tagSize = ($tagSize << 7) | (ord($header[$i]) & 0x7F);

    $tagData = ($tagSize > 0) ? fread($fp, min($tagSize, 512 * 1024)) : '';
    fclose($fp);
    $tagLen = strlen($tagData);
    $offset = 0;

    if ($flags & 0x40) { // skip extended header
        if ($offset + 4 > $tagLen) return null;
        if ($verMajor === 4) {
            $eh = 0; for ($i = 0; $i < 4; $i++) $eh = ($eh << 7) | (ord($tagData[$offset + $i]) & 0x7F);
        } else {
            $eh = (ord($tagData[$offset]) << 24) | (ord($tagData[$offset + 1]) << 16)
                | (ord($tagData[$offset + 2]) << 8) | ord($tagData[$offset + 3]);
        }
        $offset += $eh;
    }

    $isV22   = ($verMajor === 2);
    $idLen   = $isV22 ? 3 : 4;
    $hdrLen  = $isV22 ? 6 : 10;
    $wanted  = $isV22 ? 'PIC' : 'APIC';

    while ($offset + $hdrLen <= $tagLen) {
        $frameId = substr($tagData, $offset, $idLen);
        if ($frameId === '' || ord($frameId[0]) === 0) break;

        if ($isV22) {
            $fSize = (ord($tagData[$offset + 3]) << 16) | (ord($tagData[$offset + 4]) << 8) | ord($tagData[$offset + 5]);
            $fmtFlags = 0;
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
        if (!$isV22 && ($fmtFlags & 0x01) && strlen($frameData) >= 4) $frameData = substr($frameData, 4);

        if ($frameId === $wanted) {
            $enc = isset($frameData[0]) ? ord($frameData[0]) : 0;
            $pos = 1;
            $mime = 'image/jpeg';
            if ($isV22) {
                // PIC: encoding(1) + format(3) + picType(1) + description(null) + data
                if (strlen($frameData) < 6) break;
                $fmt = substr($frameData, 1, 3);
                if (strtoupper($fmt) === 'PNG') $mime = 'image/png';
                $pos = 5;
            } else {
                $mimeEnd = strpos($frameData, "\x00", $pos);
                if ($mimeEnd === false) break;
                $mime = substr($frameData, $pos, $mimeEnd - $pos);
                if ($mime === '') $mime = 'image/jpeg';
                $pos = $mimeEnd + 2; // skip null + picture type byte
            }
            if ($pos >= strlen($frameData)) break;
            // skip description terminator (1 byte for latin1/utf8, 2 bytes for utf16)
            $term = "\x00";
            if ($enc === 1 || $enc === 2) $term = "\x00\x00";
            $descEnd = strpos($frameData, $term, $pos);
            if ($descEnd === false) break;
            $pos = $descEnd + strlen($term);
            if ($pos >= strlen($frameData)) break;
            $imgData = substr($frameData, $pos);
            if ($imgData === '') break;
            // Never trust the declared MIME: only serve whitelisted image types.
            $mime = strtolower(trim($mime));
            if ($mime === 'image/jpg') $mime = 'image/jpeg';
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) $mime = 'image/jpeg';
            return ['mime' => $mime, 'data' => $imgData];
        }
        $offset += $hdrLen + $fSize;
    }
    return null;
}

/** Stream a file with HTTP Range support (206 Partial Content). */
function streamFile($file, $mime) {
    $size = @filesize($file);
    if ($size === false || $size <= 0) { http_response_code(404); exit; }
    $fp = @fopen($file, 'rb');
    if (!$fp) { http_response_code(500); exit; }
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Accept-Ranges: bytes');
    header('Content-Type: ' . $mime);
    header('Cache-Control: public, max-age=3600');

    $start = 0; $end = $size - 1;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
        $s = ($m[1] !== '') ? (int)$m[1] : null;
        $e = ($m[2] !== '') ? (int)$m[2] : null;
        if ($s === null) {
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
    if (PHP_OS_FAMILY === 'Windows') {
        for ($d = 'C'; $d <= 'Z'; $d++) {
            $path = $d . ':/';
            if (is_dir($path)) $drives[] = $path;
        }
    } else {
        $candidates = [];
        $home = getenv('HOME') ?: '';
        if ($home !== '') {
            $candidates[] = $home . '/Music';
            $candidates[] = $home;
        }
        // Android / Termux shared storage
        $candidates[] = '/sdcard/Music';
        $candidates[] = '/sdcard';
        $candidates[] = '/storage/emulated/0/Music';
        $candidates[] = '/storage/emulated/0';
        // macOS & Linux removable / mounted volumes
        foreach (['/Volumes/*', '/mnt/*', '/media/*/*'] as $pattern) {
            $found = @glob($pattern, GLOB_ONLYDIR);
            if (is_array($found)) foreach ($found as $dir) $candidates[] = $dir;
        }
        $candidates[] = '/';
        $seen = [];
        foreach ($candidates as $cand) {
            $norm = ($cand === '/') ? '/' : rtrim($cand, '/');
            if ($norm === '' || isset($seen[$norm])) continue;
            if (@is_dir($norm) && @is_readable($norm)) {
                $seen[$norm] = true;
                $drives[] = $norm;
            }
        }
    }
    if (empty($drives) && @is_dir('/')) $drives[] = '/';
    return $drives;
}

function listFolder($dir) {
    $res = ['folders' => [], 'files' => []];
    if (!is_dir($dir)) return $res;
    $dir = str_replace('\\', '/', $dir);
    $dir = ($dir === '/') ? '/' : rtrim($dir, '/');
    $items = @scandir($dir);
    if (!$items) return $res;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        if ($item === '' || $item[0] === '.') continue;
        $full = ($dir === '/' ? '' : $dir) . '/' . $item;
        if (is_dir($full)) {
            $res['folders'][] = $item;
        } else {
            $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
            if (in_array($ext, ['mp3','wav','ogg','flac','m4a','aac','opus'], true)) {
                $res['files'][] = ['name' => $item, 'path' => $full];
            }
        }
    }
    natcasesort($res['folders']);
    $res['folders'] = array_values($res['folders']);
    usort($res['files'], fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $res;
}

function recursiveScan($dir) {
    $files = [];
    if (!is_dir($dir)) return $files;
    $dir = str_replace('\\', '/', $dir);
    $dir = ($dir === '/') ? '/' : rtrim($dir, '/');
    try {
        $it = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            function ($current) {
                $name = $current->getFilename();
                if ($name === '' || $name[0] === '.') return false;
                return $current->isDir() || in_array(strtolower($current->getExtension()), ['mp3','wav','ogg','flac','m4a','aac','opus'], true);
            }
        );
        $rit = new RecursiveIteratorIterator($it);
        $rit->setMaxDepth(12);
        $max = 5000; // hard cap so scanning a whole drive can't exhaust memory
        foreach ($rit as $file) {
            if ($file->isFile()) $files[] = str_replace('\\', '/', $file->getPathname());
            if (count($files) >= $max) break;
        }
    } catch (Throwable $e) {}
    return $files;
}

/** Ensure a track row exists for a path, return its id (or 0). */
function ensureTrack($db, $file) {
    if (!is_file($file)) return 0;
    $chk = $db->prepare('SELECT id FROM tracks WHERE path = :p');
    $chk->bindValue(':p', $file, SQLITE3_TEXT);
    $row = $chk->execute()->fetchArray(SQLITE3_ASSOC);
    if ($row) return (int)$row['id'];
    $tags = readBasicTags($file);
    $st = $db->prepare('INSERT OR IGNORE INTO tracks (path, title, artist, album) VALUES (:p, :t, :a, :al)');
    $st->bindValue(':p', $file, SQLITE3_TEXT);
    $st->bindValue(':t', $tags['title'], SQLITE3_TEXT);
    $st->bindValue(':a', $tags['artist'], SQLITE3_TEXT);
    $st->bindValue(':al', $tags['album'], SQLITE3_TEXT);
    $st->execute();
    $chk2 = $db->prepare('SELECT id FROM tracks WHERE path = :p');
    $chk2->bindValue(':p', $file, SQLITE3_TEXT);
    $row2 = $chk2->execute()->fetchArray(SQLITE3_ASSOC);
    return $row2 ? (int)$row2['id'] : 0;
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
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        header('Allow: POST');
        jsonOut(['error' => 'Method not allowed'], 405);
    }
    $folder = $_POST['path'] ?? '';
    if (!is_dir($folder)) jsonOut(['error' => 'Invalid folder'], 400);
    @set_time_limit(300);
    $newFiles = recursiveScan($folder);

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
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        header('Allow: POST');
        jsonOut(['error' => 'Method not allowed'], 405);
    }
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

if ($action === 'cover') {
    $id   = (int)($_GET['id'] ?? 0);
    $path = (string)($_GET['path'] ?? '');
    $file = null;
    if ($id > 0) {
        $st = $db->prepare('SELECT path FROM tracks WHERE id = :id');
        $st->bindValue(':id', $id, SQLITE3_INTEGER);
        $row = $st->execute()->fetchArray(SQLITE3_ASSOC);
        if ($row) $file = $row['path'];
    } elseif ($path !== '') {
        $file = $path;
    }
    if (!$file || !is_file($file) || !isAudioFile($file)) jsonOut(['error' => 'Forbidden'], 403);
    $art = extractAlbumArt($file);
    if (!$art) { http_response_code(404); header('Content-Type: application/json'); echo '{"error":"No art"}'; exit; }
    header('Content-Type: ' . $art['mime']);
    header('Content-Length: ' . strlen($art['data']));
    header('Cache-Control: public, max-age=86400');
    echo $art['data'];
    exit;
}

if ($action === 'playlists') {
    // پلی‌لیست مجازی «لایک‌ها» — id=0، غیرقابل حذف، نامش از سمت کلاینت i18n می‌شود
    $pls = [['id' => 0, 'name' => '', 'special' => 'likes']];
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
    if ($id <= 0) jsonOut(['error' => 'Protected'], 403); // پلی‌لیست لایک‌ها غیرقابل حذف
    $st = $db->prepare('DELETE FROM playlists WHERE id = :id');
    $st->bindValue(':id', $id, SQLITE3_INTEGER);
    $st->execute();
    jsonOut(['ok' => true]);
}

if ($action === 'add_to_playlist') {
    $plId = (int)($_POST['playlist_id'] ?? 0);
    if ($plId <= 0) jsonOut(['error' => 'Protected'], 403); // پلی‌لیست لایک‌ها مجازی است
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

if ($action === 'likes_paths') {
    $paths = [];
    $res = $db->query("SELECT t.path FROM tracks t JOIN likes l ON l.track_id = t.id");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $paths[] = $row['path'];
    jsonOut($paths);
}

if ($action === 'toggle_like') {
    $trackId = (int)($_POST['track_id'] ?? 0);
    $st = $db->prepare('SELECT 1 FROM likes WHERE track_id = :t');
    $st->bindValue(':t', $trackId, SQLITE3_INTEGER);
    if ($st->execute()->fetchArray()) {
        $d = $db->prepare('DELETE FROM likes WHERE track_id = :t');
        $d->bindValue(':t', $trackId, SQLITE3_INTEGER);
        $d->execute();
        $liked = false;
    } else {
        $i = $db->prepare('INSERT OR IGNORE INTO likes (track_id) VALUES (:t)');
        $i->bindValue(':t', $trackId, SQLITE3_INTEGER);
        $i->execute();
        $liked = true;
    }
    jsonOut(['ok' => true, 'liked' => $liked, 'track_id' => $trackId]);
}

if ($action === 'toggle_like_path') {
    $file = $_POST['path'] ?? '';
    if (!isAudioFile($file)) jsonOut(['error' => 'Forbidden'], 403);
    $trackId = ensureTrack($db, $file);
    if (!$trackId) jsonOut(['error' => 'Track not found'], 404);
    $st = $db->prepare('SELECT 1 FROM likes WHERE track_id = :t');
    $st->bindValue(':t', $trackId, SQLITE3_INTEGER);
    if ($st->execute()->fetchArray()) {
        $d = $db->prepare('DELETE FROM likes WHERE track_id = :t');
        $d->bindValue(':t', $trackId, SQLITE3_INTEGER);
        $d->execute();
        $liked = false;
    } else {
        $i = $db->prepare('INSERT OR IGNORE INTO likes (track_id) VALUES (:t)');
        $i->bindValue(':t', $trackId, SQLITE3_INTEGER);
        $i->execute();
        $liked = true;
    }
    jsonOut(['ok' => true, 'liked' => $liked, 'track_id' => $trackId]);
}

// ====================== UI ======================
?><!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>🎧 Harmonia v3.1.1</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/png" sizes="192x192" href="assets/icon-192.png">
    <link rel="apple-touch-icon" href="assets/icon-192.png">
    <meta name="theme-color" content="#0d0d1a">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <style>
        :root {
            --bg: #0a0a1a;
            --card: rgba(20,20,40,0.8);
            --accent: #ff4d6d;
            --accent2: #00d4ff;
            --gold: #ffd700;
            --text: #f0f0f0;
            --sub: #aaa;
            --thumb: 22px;
        }
        * { margin:0; padding:0; box-sizing:border-box; }
        @media (hover: hover) and (pointer: fine) {
            * { cursor: none !important; }
        }
        body {
            background: radial-gradient(circle at 20% 30%, #1e1e35, #0a0a1a);
            font-family: 'Vazirmatn', 'Segoe UI', Tahoma, sans-serif;
            color: var(--text);
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px;
            position: relative;
            overflow: hidden;
        }
        #particleCanvas { position: fixed; top:0; left:0; width:100%; height:100%; z-index:0; pointer-events: none; }
        .cursor-glow {
            position: fixed; width: 32px; height: 32px;
            background: radial-gradient(circle, #ffdd55, #ff9900);
            border-radius: 50%; pointer-events: none; z-index: 10000;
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
        .nav { display: flex; gap: 10px; overflow-x: auto; padding-bottom: 4px; flex-wrap: wrap; }
        .nav button {
            background: rgba(255,255,255,0.08);
            border: 2px solid transparent; color: white;
            padding: 10px 24px; border-radius: 30px;
            font-size: 0.95em; font-family: inherit;
            transition: all 0.2s; position: relative; overflow: hidden;
        }
        .nav button.active { background: var(--accent); border-color: var(--accent); box-shadow: 0 0 20px var(--accent); }
        .nav button:active { transform: scale(0.95); }
        .ripple { position: absolute; border-radius: 50%; animation: rippleEffect 0.6s ease-out; background: rgba(255,255,255,0.4); pointer-events: none; }
        @keyframes rippleEffect { to { transform: scale(4); opacity: 0; } }
        .page { display: none; animation: fadeIn 0.4s ease; }
        .page.active { display: block; }
        @keyframes fadeIn { from { opacity:0; transform: translateY(12px); } to { opacity:1; transform: translateY(0); } }
        @keyframes fadeOutTrack { from { opacity:1; transform: scale(1); } to { opacity:0; transform: scale(0.9); } }
        .fading-out { animation: fadeOutTrack 0.5s ease forwards; }

        /* ---------- Player ---------- */
        .player-grid { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 30px; }
        .play-btn-circle {
            width: 120px; height: 120px; border-radius: 50%;
            background: linear-gradient(145deg, #ff4d6d, #c44569);
            display: flex; align-items: center; justify-content: center;
            font-size: 3.8rem; line-height: 1;
            box-shadow: 0 0 40px rgba(255,77,109,0.6);
            transition: transform 0.1s, box-shadow 0.1s, background 0.8s;
            user-select: none;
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
        .now-playing { display: flex; flex-direction: column; align-items: center; gap: 8px; min-width: 260px; }
        .track-title { font-size: 1.8em; font-weight: 700; font-family: 'Lalezar','Vazirmatn','Segoe UI',sans-serif; letter-spacing: 0.5px; text-align: center; }
        .track-artist { color: var(--sub); font-size: 1em; }
        .player-like-btn {
            background: none; border: 2px solid rgba(255,255,255,0.2);
            color: #999; font-size: 1.9rem;
            width: 58px; height: 58px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            transition: all 0.25s; margin-top: 6px;
            position: relative; overflow: hidden;
        }
        .player-like-btn.liked { color: var(--accent); border-color: var(--accent); text-shadow: 0 0 18px var(--accent); box-shadow: 0 0 22px rgba(255,77,109,0.45); animation: likePop 0.35s ease; }
        @keyframes likePop { 0% { transform: scale(1); } 50% { transform: scale(1.35); } 100% { transform: scale(1); } }

        /* ---------- Transport controls (prettier) ---------- */
        .controls { display: flex; gap: 16px; justify-content: center; align-items: center; margin-top: 5px; }
        /* v3.0: در حالت RTL دکمه‌های قبلی/بعدی باید آینه‌ای (mirror) شوند،
           وگرنه چیدمان برعکس می‌شود — فلکس را معکوس می‌کنیم */
        html[dir="rtl"] .controls { flex-direction: row-reverse; }
        .controls button {
            background: linear-gradient(145deg, rgba(255,255,255,0.13), rgba(255,255,255,0.03));
            border: 1.5px solid rgba(255,255,255,0.16);
            color: white; width: 52px; height: 52px;
            border-radius: 50%; font-size: 1.45rem;
            transition: all 0.25s cubic-bezier(0.4,0,0.2,1);
            display: flex; align-items: center; justify-content: center;
            position: relative; overflow: hidden;
            box-shadow: 0 4px 14px rgba(0,0,0,0.45), inset 0 1px 0 rgba(255,255,255,0.14);
            backdrop-filter: blur(6px);
        }
        .controls button:hover {
            transform: translateY(-3px) scale(1.1);
            border-color: var(--accent2);
            box-shadow: 0 8px 22px rgba(0,212,255,0.3), 0 0 18px rgba(0,212,255,0.25), inset 0 1px 0 rgba(255,255,255,0.2);
        }
        .controls button:active { transform: scale(0.9); }
        /* shuffle active: gold */
        .controls button.shuffle-on {
            background: linear-gradient(145deg, #ffd700, #ff8c00);
            color: #1a1200; border-color: #ffd700;
            box-shadow: 0 0 24px rgba(255,215,0,0.55), 0 4px 14px rgba(0,0,0,0.4);
        }
        /* repeat modes: 0 none (default), 1 one (orange), 2 all (cyan) */
        .controls button.rep-1 {
            background: linear-gradient(145deg, #ff9f43, #ee5a24);
            border-color: #ff9f43; color: #fff;
            box-shadow: 0 0 22px rgba(255,159,67,0.55), 0 4px 14px rgba(0,0,0,0.4);
        }
        .controls button.rep-2 {
            background: linear-gradient(145deg, #00d4ff, #0984e3);
            border-color: #00d4ff; color: #001a24;
            box-shadow: 0 0 24px rgba(0,212,255,0.55), 0 4px 14px rgba(0,0,0,0.4);
        }
        .controls button .ctrl-badge {
            position: absolute; bottom: -2px; right: -2px;
            font-size: 0.6rem; background: var(--accent); color: #fff;
            border-radius: 50%; width: 16px; height: 16px;
            display: flex; align-items: center; justify-content: center;
            box-shadow: 0 0 8px rgba(255,77,109,0.7);
        }

        .progress-row { display: flex; align-items: center; gap: 12px; width: 100%; margin-top: 8px; }
        input[type=range].seek-bar {
            flex: 1; height: 10px;
            background: linear-gradient(to right, var(--accent2), var(--accent));
            border-radius: 5px; -webkit-appearance: none; outline: none;
            box-shadow: 0 0 15px var(--accent2);
        }
        input[type=range].seek-bar::-webkit-slider-thumb {
            -webkit-appearance: none;
            width: var(--thumb); height: var(--thumb);
            background: white; border-radius: 50%;
            box-shadow: 0 0 25px var(--accent2), 0 0 35px var(--accent);
            border: 2px solid white; margin-top: -6px; transition: 0.15s;
        }
        input[type=range].seek-bar::-webkit-slider-thumb:active { transform: scale(1.3); }
        .time { min-width: 50px; font-size: 0.9em; color: var(--sub); }

        /* ---------- Track lists ---------- */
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
        .like.liked { color: #ff4d6d !important; text-shadow: 0 0 15px #ff4d6d; }

        .popup-menu {
            position: fixed; background: #2a2a40; border: 2px solid var(--accent2);
            border-radius: 12px; padding: 8px 0; z-index: 3000; min-width: 160px;
            box-shadow: 0 0 30px rgba(0,0,0,0.8); direction: inherit;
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

        /* ---------- Explorer ---------- */
        .explorer-container { display: flex; gap: 20px; }
        .folder-tree { flex:1; background: rgba(0,0,0,0.3); border-radius: 16px; padding: 10px; max-height: 400px; overflow-y: auto; }
        .folder-item { padding: 8px 12px; border-radius: 8px; cursor: pointer; transition: 0.2s; display: flex; align-items: center; gap: 8px; border: 1.5px solid transparent; }
        .folder-item:hover { background: rgba(255,255,255,0.1); }
        .folder-item.current {
            background: rgba(255,215,0,0.12);
            border-color: var(--gold);
            box-shadow: 0 0 14px rgba(255,215,0,0.45), inset 0 0 8px rgba(255,215,0,0.12);
            color: var(--gold);
            font-weight: 600;
        }
        .folder-item.ancestor { border-color: rgba(255,215,0,0.35); color: rgba(255,215,0,0.75); }
        .explorer-head {
            display: flex; align-items: center; gap: 10px;
            background: rgba(0,0,0,0.35); border-radius: 14px; padding: 8px 12px;
            margin-bottom: 10px; flex-wrap: wrap;
        }
        .explorer-head .crumb { color: var(--sub); font-size: 0.9em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; direction: ltr; text-align: left; flex: 1; }
        .explorer-head .crumb b { color: var(--gold); text-shadow: 0 0 8px rgba(255,215,0,0.6); }
        .back-btn {
            background: linear-gradient(145deg, rgba(255,255,255,0.13), rgba(255,255,255,0.03));
            border: 1.5px solid rgba(255,255,255,0.16); color: white;
            width: 38px; height: 38px; border-radius: 50%; font-size: 1.1rem;
            display: flex; align-items: center; justify-content: center;
            transition: all 0.2s;
        }
        .back-btn:hover { border-color: var(--gold); box-shadow: 0 0 14px rgba(255,215,0,0.4); transform: translateY(-2px); }
        .back-btn:disabled { opacity: 0.3; pointer-events: none; }

        .modal-overlay { position: fixed; top:0; left:0; width:100%; height:100%; background: rgba(0,0,0,0.8); backdrop-filter: blur(8px); display: none; justify-content: center; align-items: center; z-index:2000; }
        .modal-overlay.open { display: flex; }
        .modal-content { background: #1b1b30; border-radius: 24px; padding: 25px; width: 90%; max-width: 600px; }
        .modal-close { float: left; background: none; border: none; color: white; font-size: 1.8rem; cursor: pointer; position: relative; overflow: hidden; }
        .eq-bands { display: flex; justify-content: center; gap: 18px; flex-wrap: wrap; }
        .eq-band { text-align: center; }
        .eq-band input { writing-mode: vertical-lr; direction: rtl; width: 32px; height: 100px; accent-color: var(--accent2); }
        .eq-band span { font-size: 0.75em; color: var(--sub); text-shadow: 0 0 10px rgba(255,255,255,0.6); }
        select { background: #2a2a40; color: white; border: none; padding: 12px; border-radius: 12px; font-size: 1em; }
        .lang-toggle {
            display: flex; align-items: center; gap: 12px; background: rgba(255,255,255,0.06);
            padding: 10px 16px; border-radius: 14px; margin-bottom: 12px;
        }
        .lang-toggle span { flex: 1; }
        .lang-switch {
            position: relative; width: 68px; height: 34px; border-radius: 20px;
            background: #2a2a40; border: 1.5px solid rgba(255,255,255,0.2);
            transition: all 0.3s; cursor: pointer; flex-shrink: 0;
        }
        .lang-switch::after {
            content: ''; position: absolute; top: 2px; width: 28px; height: 28px;
            border-radius: 50%; background: var(--accent2);
            box-shadow: 0 0 12px rgba(0,212,255,0.5);
            transition: all 0.3s cubic-bezier(0.4,0,0.2,1);
        }
        html[dir="ltr"] .lang-switch::after { left: 2px; }
        html[dir="rtl"] .lang-switch::after { right: 2px; }
        .lang-switch .lang-label { position: absolute; top: 50%; transform: translateY(-50%); font-size: 0.7rem; font-weight: 700; color: rgba(255,255,255,0.55); }
        html[dir="rtl"] .lang-switch .lang-label.fa { right: 8px; color: #fff; text-shadow: 0 0 6px rgba(0,212,255,0.8); }
        html[dir="ltr"] .lang-switch .lang-label.en { left: 8px; color: #fff; text-shadow: 0 0 6px rgba(0,212,255,0.8); }
        html[dir="rtl"] .lang-switch .lang-label.en { left: 8px; }
        html[dir="ltr"] .lang-switch .lang-label.fa { right: 8px; }
        .settings-row { margin-bottom: 20px; }
        #coverBg {
            position: fixed; inset: 0; z-index: -1; pointer-events: none;
            background-size: cover; background-position: center;
            filter: blur(70px) brightness(0.4); transform: scale(1.25);
            transition: background-image 0.5s ease; opacity: 0.9;
        }
        .cover-wrap {
            position: relative; width: 230px; height: 230px; border-radius: 24px;
            overflow: hidden; flex-shrink: 0;
            background: linear-gradient(145deg, #2a2a40, #1b1b30);
            box-shadow: 0 12px 44px rgba(0,0,0,0.55), inset 0 0 0 1px rgba(255,255,255,0.08);
            display: flex; align-items: center; justify-content: center;
        }
        .cover-wrap img { width: 100%; height: 100%; object-fit: cover; }
        .cover-wrap .cover-fallback { font-size: 4.5rem; opacity: 0.3; }
        .search-box {
            background: rgba(255,255,255,0.1); border: 1.5px solid rgba(255,255,255,0.12);
            color: white; padding: 12px 16px; border-radius: 30px;
            font-family: inherit; outline: none; transition: border-color 0.25s, box-shadow 0.25s;
        }
        .search-box:focus { border-color: var(--accent2); box-shadow: 0 0 14px rgba(0,212,255,0.25); }
        .search-box::placeholder { color: rgba(255,255,255,0.4); }
        #queueList .track-item.cur { border-color: var(--accent2); box-shadow: 0 0 12px rgba(0,212,255,0.25); }
        .queue-item-remove { background: none; border: none; color: #ff4d6d; cursor: pointer; font-size: 1.1rem; padding: 4px 8px; border-radius: 8px; }
        .queue-item-remove:hover { background: rgba(255,77,109,0.2); }
    </style>
</head>
<body>
<div id="coverBg"></div>
<canvas id="particleCanvas"></canvas>
<div class="cursor-glow" id="cursorGlow"></div>

<div class="app">
    <div class="nav">
        <button class="active" data-page="player" data-i18n="nav.player">🎧 پخش</button>
        <button data-page="library" data-i18n="nav.library">📚 کتابخانه</button>
        <button data-page="playlists" data-i18n="nav.playlists">📂 پلی‌لیست‌ها</button>
        <button data-page="explorer" data-i18n="nav.explorer">📁 اکسپلورر</button>
        <button data-page="settings" data-i18n="nav.settings">⚙️ تنظیمات</button>
    </div>

    <div id="page-player" class="page active">
        <div class="player-grid">
            <div class="cover-wrap" id="coverWrap">
                <span class="cover-fallback" id="coverFallback">🎵</span>
                <img id="coverArt" alt="" style="display:none">
            </div>
            <div class="play-btn-circle" id="playPauseBtn">▶</div>
            <div id="nowPlaying" class="now-playing">
                <div class="track-title" id="npTitle">🎵 <span data-i18n="player.noTrack">آهنگی انتخاب نشده</span></div>
                <div class="track-artist" id="npArtist">───</div>
                <button class="player-like-btn" id="playerLikeBtn" title="❤" data-aria="player.like">❤</button>
            </div>
        </div>
        <div class="progress-row">
            <span class="time" id="currentTime">0:00</span>
            <input type="range" class="seek-bar" id="progressBar" value="0" max="1000" step="1">
            <span class="time" id="totalTime">0:00</span>
        </div>
        <div class="controls">
            <button id="shuffleBtn" title="Shuffle" data-aria="player.shuffle">🔀</button>
            <button id="prevBtn" title="Previous" data-aria="player.previous">⏮</button>
            <button id="repeatBtn" title="Repeat"><span id="repeatIcon">🔁</span></button>
            <button id="nextBtn" title="Next" data-aria="player.next">⏭</button>
            <button id="queueBtn" title="Queue" data-aria="player.queue">📜</button>
        </div>
    </div>

    <div id="page-library" class="page">
        <div style="display:flex; gap:12px; margin-bottom:12px; flex-wrap:wrap;">
            <input type="text" id="scanPath" data-i18n-ph="library.scanPh" placeholder="مسیر پوشه..." style="flex:1; min-width:200px; background:rgba(255,255,255,0.1); border:none; color:white; padding:12px; border-radius:12px; font-family:inherit;">
            <button class="btn accent" id="scanBtn" data-i18n="library.scan">🔍 اسکن</button>
            <button class="btn danger" id="cleanupBtn" data-i18n="library.cleanup">🧹 پاکسازی</button>
        </div>
        <input type="text" id="searchInput" class="search-box" data-i18n-ph="library.searchPh" placeholder="جستجو در آهنگ‌ها..." style="width:100%; margin-bottom:12px;">
        <div class="track-list" id="libraryList"></div>
    </div>

    <div id="page-playlists" class="page">
        <div style="display:flex; gap:10px; margin-bottom:15px; flex-wrap:wrap;">
            <select id="playlistSelect" style="flex:1; min-width:180px; background:#2a2a40; color:white; padding:10px; border-radius:12px; font-family:inherit;">
                <option value="" data-i18n="playlists.select">-- انتخاب پلی‌لیست --</option>
            </select>
            <button class="btn" id="newPlaylistBtn" data-i18n="playlists.new">➕ جدید</button>
            <button class="btn danger" id="deletePlaylistBtn" data-i18n="playlists.delete">🗑 حذف</button>
        </div>
        <div class="track-list" id="playlistTrackList"></div>
    </div>

    <div id="page-explorer" class="page">
        <div class="explorer-container">
            <div class="folder-tree" id="folderTree"></div>
            <div style="flex:2; display:flex; flex-direction:column; min-width:260px;">
                <div class="explorer-head">
                    <button class="back-btn" id="explorerBack" title="⏎">↩</button>
                    <span class="crumb" id="explorerCrumb">/</span>
                </div>
                <div style="margin-bottom:10px; display:flex; gap:10px; flex-wrap:wrap;">
                    <button class="btn" id="explorerPlayAll" data-i18n="explorer.playAll">▶️ پخش همه</button>
                    <button class="btn accent" id="explorerScanRecursive" data-i18n="explorer.scanToLib">🔄 اسکن به کتابخانه</button>
                </div>
                <div class="track-list" id="explorerFileList" style="flex:1;"></div>
            </div>
        </div>
    </div>

    <div id="page-settings" class="page">
        <div class="lang-toggle">
            <span>🌐 <span data-i18n="settings.language">زبان</span> — <b id="langName">فارسی</b></span>
            <div class="lang-switch" id="langSwitch" title="Toggle language">
                <span class="lang-label fa">فا</span>
                <span class="lang-label en">EN</span>
            </div>
        </div>
        <div class="settings-row">
            <label style="display:flex; justify-content:space-between;">🐢 <span data-i18n="settings.tempo">سرعت</span> <span id="tempoVal">1.0x</span></label>
            <input type="range" id="tempoSlider" min="0.5" max="2.0" step="0.01" value="1.0" style="width:100%;">
        </div>
        <div class="settings-row">
            <label style="display:flex; justify-content:space-between; margin-bottom:8px;">😴 <span data-i18n="settings.sleep">تایمر خواب</span></label>
            <select id="sleepSelect" style="width:100%; font-family:inherit;">
                <option value="0" data-i18n="settings.sleepOff">خاموش</option>
                <option value="15">15</option>
                <option value="30">30</option>
                <option value="60">60</option>
            </select>
        </div>
        <button class="btn" id="openEQModal" data-i18n="settings.equalizer">🎚 اکولایزر</button>
    </div>
</div>

<div id="playlistPopup" class="popup-menu" style="display:none;"></div>

<div class="modal-overlay" id="eqModal">
    <div class="modal-content">
        <button class="modal-close" id="closeEQModal" data-aria="common.close">✖</button>
        <h3 style="color:var(--accent2); text-align:center; font-family: 'Lalezar','Vazirmatn','Segoe UI',sans-serif;" data-i18n="eq.title">🎚 اکولایزر ۱۰ بانده</h3>
        <select id="presetSelect" style="font-family:inherit;">
            <option value="flat" data-i18n="eq.flat">تخت</option>
            <option value="chill" data-i18n="eq.chill">چیل</option>
            <option value="phonk" data-i18n="eq.phonk">فانک</option>
            <option value="custom" data-i18n="eq.custom">سفارشی</option>
        </select>
        <div class="eq-bands" id="eqBands"></div>
    </div>
</div>

<div class="modal-overlay" id="queueModal">
    <div class="modal-content" style="max-width:420px;">
        <button class="modal-close" id="closeQueueModal" data-aria="common.close">✖</button>
        <h3 style="color:var(--accent2); text-align:center; font-family: 'Lalezar','Vazirmatn','Segoe UI',sans-serif;" data-i18n="queue.title">📜 صف پخش</h3>
        <div class="track-list" id="queueList" style="max-height:320px; overflow-y:auto;"></div>
        <div style="text-align:center; margin-top:12px;">
            <button class="btn danger" id="clearQueueBtn" data-i18n="queue.clear">🗑 پاک کردن صف</button>
        </div>
    </div>
</div>

<script>
/* ===================== i18n ===================== */
const I18N = {
    fa: {
        'nav.player':'🎧 پخش','nav.library':'📚 کتابخانه','nav.playlists':'📂 پلی‌لیست‌ها','nav.explorer':'📁 اکسپلورر','nav.settings':'⚙️ تنظیمات',
        'player.noTrack':'آهنگی انتخاب نشده','player.unknown':'───','player.noLibrary':'⚠️ ابتدا آهنگی به کتابخانه اضافه کنید','player.trackRemoved':'⚠️ فایل حذف شده و از کتابخانه پاک شد',
        'player.shuffle':'حالت تصادفی','player.previous':'آهنگ قبلی','player.next':'آهنگ بعدی','player.queue':'صف پخش','player.like':'پسندیدم','common.close':'بستن',
        'library.scanPh':'مسیر پوشه...','library.scan':'🔍 اسکن','library.cleanup':'🧹 پاکسازی','library.scanPath':'⚠️ مسیر را وارد کنید',
        'library.added':'🔍 {n} آهنگ جدید اضافه شد','library.cleaned':'🧹 {n} آهنگ حذف‌شده پاک شد','library.noname':'بی‌نام','library.unknownArtist':'نامشخص',
        'playlists.select':'-- انتخاب پلی‌لیست --','playlists.new':'➕ جدید','playlists.delete':'🗑 حذف','playlists.namePrompt':'نام پلی‌لیست جدید:',
        'playlists.deleteConfirm':'پلی‌لیست حذف شود؟','playlists.created':'✅ پلی‌لیست ساخته شد','playlists.deleted':'🗑 حذف شد','playlists.none':'هیچ پلی‌لیستی وجود ندارد',
        'playlists.likes':'❤️ موردعلاقه‌ها','playlists.likesHint':'آهنگ‌هایی که لایک می‌کنی اینجا جمع می‌شوند','playlists.noLikes':'هنوز آهنگی لایک نکرده‌ای ❤️','playlists.likesProtected':'⚠️ پلی‌لیست موردعلاقه‌ها قابل حذف نیست',
        'playlists.addAll':'📋 افزودن به همه','playlists.dup':'این نام قبلاً وجود دارد','playlists.invalid':'نام نامعتبر','playlists.removedFile':'⚠️ فایل حذف شده است',
        'explorer.playAll':'▶️ پخش همه','explorer.scanToLib':'🔄 اسکن به کتابخانه','explorer.playAllEnd':'⏹ پخش اکسپلورر تمام شد','explorer.myComputer':'🖥️ My Computer',
        'explorer.currentPath':'مسیر فعلی','explorer.back':'بازگشت',
        'settings.language':'زبان','settings.tempo':'سرعت','settings.equalizer':'🎚 اکولایزر','lang.fa':'فارسی','lang.en':'English',
        'settings.sleep':'تایمر خواب','settings.sleepOff':'خاموش','settings.sleepSet':'⏰ پخش بعد از {m} دقیقه متوقف می‌شود','settings.sleepEnd':'⏰ تایمر خواب — پخش متوقف شد',
        'queue.title':'📜 صف پخش','queue.empty':'صف خالی است','queue.clear':'🗑 پاک کردن صف','queue.cleared':'صف پاک شد',
        'library.searchPh':'جستجو در آهنگ‌ها...','library.noMatch':'آهنگی پیدا نشد 🔍',
        'eq.title':'🎚 اکولایزر ۱۰ بانده','eq.flat':'تخت','eq.chill':'چیل','eq.phonk':'فانک','eq.custom':'سفارشی',
        'toast.liked':'❤ لایک شد','toast.unliked':'💔 لایک برداشته شد',
        'player.repeatOff':'🔁 تکرار خاموش','player.repeatOne':'🔂 تکرار یک آهنگ','player.repeatAll':'🔁 تکرار همه'
    },
    en: {
        'nav.player':'🎧 Player','nav.library':'📚 Library','nav.playlists':'📂 Playlists','nav.explorer':'📁 Explorer','nav.settings':'⚙️ Settings',
        'player.noTrack':'No track selected','player.unknown':'───','player.noLibrary':'⚠️ Add a track to the library first','player.trackRemoved':'⚠️ File deleted — removed from library',
        'player.shuffle':'Shuffle','player.previous':'Previous track','player.next':'Next track','player.queue':'Queue','player.like':'Like','common.close':'Close',
        'library.scanPh':'Folder path...','library.scan':'🔍 Scan','library.cleanup':'🧹 Cleanup','library.scanPath':'⚠️ Enter a path',
        'library.added':'🔍 {n} new track(s) added','library.cleaned':'🧹 Removed {n} missing track(s)','library.noname':'Untitled','library.unknownArtist':'Unknown',
        'playlists.select':'-- Select playlist --','playlists.new':'➕ New','playlists.delete':'🗑 Delete','playlists.namePrompt':'New playlist name:',
        'playlists.deleteConfirm':'Delete this playlist?','playlists.created':'✅ Playlist created','playlists.deleted':'🗑 Deleted','playlists.none':'No playlists yet',
        'playlists.likes':'❤️ Favorites','playlists.likesHint':'Songs you like are collected here','playlists.noLikes':'No liked songs yet ❤️','playlists.likesProtected':'⚠️ Favorites playlist cannot be deleted',
        'playlists.addAll':'📋 Add to all','playlists.dup':'This name already exists','playlists.invalid':'Invalid name','playlists.removedFile':'⚠️ File removed',
        'explorer.playAll':'▶️ Play all','explorer.scanToLib':'🔄 Scan to library','explorer.playAllEnd':'⏹ Explorer playback finished','explorer.myComputer':'🖥️ My Computer',
        'explorer.currentPath':'Current path','explorer.back':'Back',
        'settings.language':'Language','settings.tempo':'Speed','settings.equalizer':'🎚 Equalizer','lang.fa':'فارسی','lang.en':'English',
        'settings.sleep':'Sleep timer','settings.sleepOff':'Off','settings.sleepSet':'⏰ Playback stops in {m} min','settings.sleepEnd':'⏰ Sleep timer — playback stopped',
        'queue.title':'📜 Play Queue','queue.empty':'Queue is empty','queue.clear':'🗑 Clear queue','queue.cleared':'Queue cleared',
        'library.searchPh':'Search tracks...','library.noMatch':'No tracks found 🔍',
        'eq.title':'🎚 10-Band Equalizer','eq.flat':'Flat','eq.chill':'Chill','eq.phonk':'Phonk','eq.custom':'Custom',
        'toast.liked':'❤ Liked','toast.unliked':'💔 Unliked',
        'player.repeatOff':'🔁 Repeat off','player.repeatOne':'🔂 Repeat one','player.repeatAll':'🔁 Repeat all'
    }
};
const LS_LANG = 'harmonia_lang';

/* localStorage is unavailable on file:// (Chrome treats each file as a unique origin)
   and in private mode — wrap so the app degrades gracefully instead of throwing. */
const lsGet = k => { try { return localStorage.getItem(k); } catch (e) { return null; } };
const lsSet = (k, v) => { try { localStorage.setItem(k, v); } catch (e) {} };
let currentLang = lsGet(LS_LANG) || 'fa';
function t(key, vars) {
    let s = (I18N[currentLang] && I18N[currentLang][key]) || I18N.fa[key] || key;
    if (vars) for (const k in vars) s = s.replace('{'+k+'}', vars[k]);
    return s;
}
function applyLang() {
    currentLang = lsGet(LS_LANG) || 'fa';
    const dir = currentLang === 'en' ? 'ltr' : 'rtl';
    document.documentElement.lang = currentLang;
    document.documentElement.dir = dir;
    document.querySelectorAll('[data-i18n]').forEach(el => { el.textContent = t(el.dataset.i18n); });
    document.querySelectorAll('[data-i18n-ph]').forEach(el => { el.placeholder = t(el.dataset.i18nPh); });
    document.querySelectorAll('[data-aria]').forEach(el => { el.setAttribute('aria-label', t(el.dataset.aria)); });
    document.getElementById('langName').textContent = t('lang.' + currentLang);
    // re-render dynamic bits
    renderLibrary();
    renderExplorerFiles();
    updatePlayerLike();
    updateRepeatButton();
    reloadPlaylistSelect();
}
document.getElementById('langSwitch').addEventListener('click', () => {
    const next = currentLang === 'fa' ? 'en' : 'fa';
    lsSet(LS_LANG, next);
    applyLang();
    showToast(next === 'en' ? '🌐 English' : '🌐 فارسی');
});

/* ===================== Helpers ===================== */
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
function fmt(s){ if(!isFinite(s)||s<0)s=0; const m=Math.floor(s/60),sec=Math.floor(s%60); return `${m}:${sec.toString().padStart(2,'0')}`; }
function showToast(msg) {
    const old=document.querySelector('.toast'); if(old) old.remove(); // جلوگیری از انباشت توست
    const toast=document.createElement('div'); toast.className='toast'; toast.textContent=msg;
    document.body.appendChild(toast); setTimeout(()=>toast.remove(),2800);
}

/* ===================== Particles ===================== */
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
    // حباب سرگردان: اگر دکمه position:static باشد، ripple مطلق به جای دکمه
    // به نزدیک‌ترین اجداد positioned (یا گوشه صفحه) می‌چسبد — این را تضمین می‌کنیم.
    const cs = window.getComputedStyle(elem);
    if (cs.position === 'static') elem.style.position = 'relative';
    if (cs.overflow === 'visible') elem.style.overflow = 'hidden';
    const ripple=document.createElement('span'); ripple.className='ripple';
    const rect=elem.getBoundingClientRect(), size=Math.max(rect.width,rect.height);
    ripple.style.width=ripple.style.height=size+'px';
    ripple.style.left=(event.clientX-rect.left-size/2)+'px'; ripple.style.top=(event.clientY-rect.top-size/2)+'px';
    elem.appendChild(ripple); ripple.addEventListener('animationend',()=>ripple.remove());
}
document.querySelectorAll('button').forEach(btn=>btn.addEventListener('click',function(e){
    // دکمه‌هایی که انیمیشن مخصوص خودشان را دارند (لایک پاپ، دکمه پخش) ripple نمی‌خواهند
    if(this.classList.contains('player-like-btn')||this.classList.contains('play-btn-circle')) return;
    createRipple(e,this);
}));

/* ===================== Play Queue Engine (unified) =====================
   One engine for library / playlist / direct-explorer playback.
   Fixes: repeat-one, repeat-all, auto-advance, next/prev in every mode.   */
const queueEngine = {
    ids: [],          // track ids (library/playlist) OR file paths (direct)
    index: -1,
    source: 'none',   // 'library' | 'playlist' | 'direct'
    repeat: 0,        // 0 = off, 1 = repeat one, 2 = repeat all
    shuffle: false,

    set(list, source, currentIdOrPath) {
        this.ids = [...list];
        this.source = source;
        if (this.shuffle && this.ids.length > 1) {
            for (let i = this.ids.length - 1; i > 0; i--) {
                const j = Math.floor(Math.random() * (i + 1));
                [this.ids[i], this.ids[j]] = [this.ids[j], this.ids[i]];
            }
            const ci = this.ids.indexOf(currentIdOrPath);
            if (ci > 0) { this.ids.splice(ci, 1); this.ids.unshift(currentIdOrPath); }
        }
        this.index = this.ids.indexOf(currentIdOrPath);
        if (this.index === -1) this.index = 0;
        return this.ids[this.index] ?? null;
    },
    current() { return this.index >= 0 && this.index < this.ids.length ? this.ids[this.index] : null; },
    /* advance after a track ends (or next button) — returns next item or null (stop) */
    next() {
        if (!this.ids.length) return null;
        if (this.repeat === 1) return this.current();                    // repeat one
        const n = this.index + 1;
        if (n < this.ids.length) { this.index = n; return this.ids[n]; }
        if (this.repeat === 2) { this.index = 0; return this.ids[0]; }   // repeat all
        return null;                                                     // end of queue
    },
    prev() {
        if (!this.ids.length) return null;
        const p = this.index - 1;
        if (p >= 0) { this.index = p; return this.ids[p]; }
        if (this.repeat === 2) { this.index = this.ids.length - 1; return this.ids[this.ids.length - 1]; }
        return null;
    },
    jumpTo(item) { const i = this.ids.indexOf(item); if (i >= 0) this.index = i; }
};

/* ===================== Audio Engine ===================== */
let audioCtx=null, gainNode=null, eqFilters=[];
let audio=new Audio();
let allTracks=[], currentTrackId=-1, currentDirectPath=null;
let likedIds=[], likedPaths=[];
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
            prev.connect(filter); prev=filter; eqFilters.push(filter);
        });
        prev.connect(audioCtx.destination);
        const source=audioCtx.createMediaElementSource(audio);
        source.connect(gainNode);
    }
    if(audioCtx.state==='suspended')audioCtx.resume();
}

function setNowPlaying(title, artist, isDirect) {
    document.getElementById('npTitle').innerHTML = '🎵 ' + esc(title);
    document.getElementById('npArtist').textContent = artist || t('player.unknown');
    currentTrackId = isDirect ? -1 : (queueEngine.current() ?? -1);
    currentDirectPath = isDirect ? (queueEngine.current() ?? null) : null;
    updatePlayerLike();
    updateCover();
    updateMediaSession(title, artist);
}

/* --- Album art (v2.5.0) --- */
let coverLoadedFor = '';
function getCurrentCoverUrl() {
    if (currentTrackId >= 0) return '?action=cover&id=' + currentTrackId;
    if (currentDirectPath) return '?action=cover&path=' + encodeURIComponent(currentDirectPath);
    return '';
}
function updateCover() {
    const img = document.getElementById('coverArt');
    const fb  = document.getElementById('coverFallback');
    const bg  = document.getElementById('coverBg');
    const url = getCurrentCoverUrl();
    if (!url || url === coverLoadedFor) return;
    coverLoadedFor = url;
    img.onload = () => {
        img.style.display = 'block'; fb.style.display = 'none';
        bg.style.backgroundImage = 'url("' + url + '")';
        setMediaSessionArtwork(url);
    };
    img.onerror = () => {
        img.style.display = 'none'; fb.style.display = '';
        bg.style.backgroundImage = '';
        setMediaSessionArtwork('');
    };
    img.src = url;
}

function setMediaSessionArtwork(url) {
    if (!('mediaSession' in navigator) || !navigator.mediaSession.metadata) return;
    try {
        const meta = navigator.mediaSession.metadata;
        const artwork = url ? [{ src: new URL(url, window.location.href).href }] : [];
        navigator.mediaSession.metadata = new MediaMetadata({
            title: meta.title || '',
            artist: meta.artist || '',
            album: meta.album || '',
            artwork
        });
    } catch (e) { /* older browsers */ }
}

/* --- Media Session (lock-screen / media keys) --- */
function updateMediaSession(title, artist) {
    if (!('mediaSession' in navigator)) return;
    try {
        const url = getCurrentCoverUrl();
        const coverImg = document.getElementById('coverArt');
        const artwork = (url && url === coverLoadedFor && coverImg && coverImg.complete && coverImg.naturalWidth > 0)
            ? [{ src: new URL(url, window.location.href).href }]
            : [];
        navigator.mediaSession.metadata = new MediaMetadata({
            title: title || '',
            artist: artist || '',
            album: '',
            artwork
        });
    } catch (e) { /* older browsers */ }
    try {
        const set = (action, handler) => {
            try { navigator.mediaSession.setActionHandler(action, handler); } catch (e) {}
        };
        set('play', () => audio.play());
        set('pause', () => audio.pause());
        set('previoustrack', () => goBackQueue());
        set('nexttrack', () => advanceQueue());
        set('seekto', (d) => { if (d.seekTime != null) audio.currentTime = d.seekTime; });
    } catch (e) {}
}

/* --- Sleep timer (v2.5.0) --- */
let sleepTimerId = null;
function setSleepTimer(minutes) {
    if (sleepTimerId) { clearTimeout(sleepTimerId); sleepTimerId = null; }
    if (!minutes || minutes <= 0) return;
    sleepTimerId = setTimeout(() => {
        audio.pause();
        document.getElementById('playPauseBtn').textContent = '▶';
        document.getElementById('playPauseBtn').classList.remove('playing');
        showToast(t('settings.sleepEnd'));
        sleepTimerId = null;
    }, minutes * 60 * 1000);
}

/* --- Keyboard shortcuts (v2.5.0) --- */
document.addEventListener('keydown', (e) => {
    if (e.target && (e.target.tagName === 'INPUT' || e.target.tagName === 'SELECT' || e.target.tagName === 'TEXTAREA')) return;
    if (e.code === 'Space') { e.preventDefault(); document.getElementById('playPauseBtn').click(); }
    else if (e.key === 'ArrowRight') { audio.currentTime = Math.min(audio.duration || 0, audio.currentTime + 5); }
    else if (e.key === 'ArrowLeft')  { audio.currentTime = Math.max(0, audio.currentTime - 5); }
    else if (e.key === 'n' || e.key === 'N') { advanceQueue(); }
    else if (e.key === 'p' || e.key === 'P') { goBackQueue(); }
});

/* --- Queue panel (v2.5.0) --- */
function renderQueuePanel() {
    const list = document.getElementById('queueList');
    if (!queueEngine.ids.length) { list.innerHTML = '<div class="empty-hint">' + t('queue.empty') + '</div>'; return; }
    list.innerHTML = '';
    queueEngine.ids.forEach((id, i) => {
        const isCur = i === queueEngine.index;
        const isDirect = queueEngine.source === 'direct';
        const div = document.createElement('div');
        div.className = 'track-item' + (isCur ? ' cur' : '');
        let label = '';
        if (isDirect) {
            const name = String(id).split('/').pop() || id;
            label = esc(name);
        } else {
            const tr = allTracks.find(x => x.id == id);
            label = tr ? esc(tr.title) + (tr.artist ? ' — ' + esc(tr.artist) : '') : esc('#' + id);
        }
        div.innerHTML = `<div class="track-info-text"><span class="song-title">${isCur ? '▶ ' : ''}${label}</span></div>
            <div class="track-btns"><button class="queue-item-remove" data-i="${i}">✕</button></div>`;
        div.querySelector('.queue-item-remove').addEventListener('click', (e) => {
            e.stopPropagation();
            queueEngine.ids.splice(i, 1);
            if (i < queueEngine.index) queueEngine.index--;
            else if (i === queueEngine.index) queueEngine.index = Math.max(0, queueEngine.index - 1);
            renderQueuePanel();
        });
        div.addEventListener('click', () => {
            if (isDirect) {
                const name = String(id).split('/').pop() || id;
                queueEngine.index = i;
                playItem({ mode: 'path', path: id, name });
            } else {
                queueEngine.index = i;
                playTrackById(id);
            }
            renderQueuePanel();
        });
        list.appendChild(div);
    });
}
document.getElementById('queueBtn').addEventListener('click', () => { renderQueuePanel(); document.getElementById('queueModal').classList.add('open'); });
document.getElementById('closeQueueModal').addEventListener('click', () => document.getElementById('queueModal').classList.remove('open'));
document.getElementById('queueModal').addEventListener('click', e => { if (e.target === e.currentTarget) e.currentTarget.classList.remove('open'); });
document.getElementById('clearQueueBtn').addEventListener('click', () => {
    queueEngine.ids = []; queueEngine.index = -1;
    stopPlayback();
    renderQueuePanel();
    showToast(t('queue.cleared'));
});

function updatePlayerLike() {
    const btn = document.getElementById('playerLikeBtn');
    if (!btn) return;
    let liked = false;
    if (currentTrackId >= 0) liked = likedIds.includes(currentTrackId);
    else if (currentDirectPath) liked = likedPaths.includes(currentDirectPath);
    btn.classList.toggle('liked', liked);
    btn.style.display = (currentTrackId >= 0 || currentDirectPath) ? 'flex' : 'none';
}

async function playItem(item) {
    /* item = {mode:'id', id:...} or {mode:'path', path:..., name:...} */
    initAudioContext();
    if (item.mode === 'path') {
        currentTrackId = -1;
        currentDirectPath = item.path;
        audio.src = '?action=stream_file&path=' + encodeURIComponent(item.path);
        audio.load();
        setNowPlaying(item.name, '', true);
    } else {
        const track = allTracks.find(x => x.id == item.id);
        if (!track) return;
        const checkRes = await fetch('?action=check_track&id=' + item.id);
        const checkData = await checkRes.json();
        if (!checkData.exists) {
            const el = document.querySelector(`.track-item .like[data-id="${item.id}"]`)?.closest('.track-item');
            if (el) { el.classList.add('fading-out'); el.addEventListener('animationend', () => el.remove()); }
            allTracks = allTracks.filter(x => x.id != item.id);
            showToast(t('player.trackRemoved'));
            return;
        }
        currentDirectPath = null;
        audio.src = '?action=stream&id=' + item.id;
        audio.load();
        setNowPlaying(track.title || track.name, track.artist || '', false);
    }
    audio.play().then(() => {
        document.getElementById('playPauseBtn').textContent = '⏸';
        document.getElementById('playPauseBtn').classList.add('playing');
    }).catch(e => console.warn(e));
    highlightActive();
}

/* --- public playback entry points --- */
function playTrackById(id) {
    if (id < 1) return;
    queueEngine.jumpTo(id);
    playItem({ mode: 'id', id });
}
function playDirectPath(path, name) {
    playItem({ mode: 'path', path, name });
}
function playLibraryQueue(id) {
    queueEngine.set(allTracks.map(x => x.id), 'library', id);
    playItem({ mode: 'id', id });
}
function playPlaylistQueue(ids, id) {
    queueEngine.set(ids, 'playlist', id);
    playItem({ mode: 'id', id });
}
function playExplorerQueue(files, startPath) {
    queueEngine.set(files.map(f => f.path), 'direct', startPath);
    playItem({ mode: 'path', path: startPath, name: files.find(f => f.path === startPath)?.name || startPath });
}

/* --- advance: called on 'ended' and next button --- */
function advanceQueue() {
    if (queueEngine.source === 'direct') {
        // direct queue holds file paths
        const nxt = queueEngine.next();
        if (nxt === null) { stopPlayback(); return; }
        const name = nxt.split('/').pop() || nxt;
        playItem({ mode: 'path', path: nxt, name });
    } else {
        const nxt = queueEngine.next();
        if (nxt === null) { stopPlayback(); return; }
        playTrackById(nxt);
    }
}
function goBackQueue() {
    const prv = queueEngine.prev();
    if (prv === null) { return; }
    if (queueEngine.source === 'direct') {
        const name = prv.split('/').pop() || prv;
        playItem({ mode: 'path', path: prv, name });
    } else {
        playTrackById(prv);
    }
}

function stopPlayback() {
    audio.pause();
    document.getElementById('playPauseBtn').textContent = '▶';
    document.getElementById('playPauseBtn').classList.remove('playing');
}

audio.addEventListener('ended', advanceQueue);

/* ===================== Tempo ===================== */
document.getElementById('tempoSlider').addEventListener('input', function(){
    audio.playbackRate = parseFloat(this.value);
    document.getElementById('tempoVal').textContent = parseFloat(this.value).toFixed(2) + 'x';
});

/* ===================== Sleep timer (v2.5.0) ===================== */
document.getElementById('sleepSelect').addEventListener('change', function(){
    const m = parseInt(this.value) || 0;
    setSleepTimer(m);
    if (m > 0) showToast(t('settings.sleepSet', {m}));
});

/* ===================== Seekbar ===================== */
let isSeeking=false;
const seekbar=document.getElementById('progressBar');
seekbar.addEventListener('mousedown',()=>{isSeeking=true;});
seekbar.addEventListener('touchstart',()=>{isSeeking=true;}, {passive:true});
window.addEventListener('mouseup',()=>{
    if(isSeeking){ isSeeking=false; applySeek(); }
});
window.addEventListener('touchend',()=>{
    if(isSeeking){ isSeeking=false; applySeek(); }
});
function applySeek(){
    const newTime=(seekbar.value/1000)*audio.duration;
    if(audio.duration&&!isNaN(newTime))audio.currentTime=newTime;
}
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

/* ===================== Equalizer ===================== */
function buildEQSliders(){
    const div=document.getElementById('eqBands'); div.innerHTML='';
    eqFreqs.forEach((f,i)=>{
        const band=document.createElement('div'); band.className='eq-band';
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
    const p=this.value; if(p==='custom') return;
    eqGains=[...presets[p]];
    eqFilters.forEach((f,i)=>{ if(f) f.gain.value=eqGains[i]; });
    document.querySelectorAll('.eq-band input').forEach((inp,i)=>{ inp.value=eqGains[i]; });
});
document.getElementById('openEQModal').addEventListener('click',()=>document.getElementById('eqModal').classList.add('open'));
document.getElementById('closeEQModal').addEventListener('click',()=>document.getElementById('eqModal').classList.remove('open'));
document.getElementById('eqModal').addEventListener('click',e=>{ if(e.target===e.currentTarget) e.currentTarget.classList.remove('open'); });

/* ===================== Repeat & Shuffle ===================== */
function updateRepeatButton(){
    const btn=document.getElementById('repeatBtn');
    const icon=document.getElementById('repeatIcon');
    btn.classList.remove('rep-1','rep-2');
    if(queueEngine.repeat===0){ icon.textContent='🔁'; }
    else if(queueEngine.repeat===1){ icon.textContent='🔂'; btn.classList.add('rep-1'); }
    else { icon.textContent='🔁'; btn.classList.add('rep-2'); }
}
document.getElementById('repeatBtn').addEventListener('click',()=>{
    queueEngine.repeat=(queueEngine.repeat+1)%3;
    updateRepeatButton();
    showToast([t('player.repeatOff'), t('player.repeatOne'), t('player.repeatAll')][queueEngine.repeat]);
});
document.getElementById('shuffleBtn').addEventListener('click',function(){
    queueEngine.shuffle=!queueEngine.shuffle;
    this.classList.toggle('shuffle-on', queueEngine.shuffle);
});
document.getElementById('nextBtn').addEventListener('click',advanceQueue);
document.getElementById('prevBtn').addEventListener('click',goBackQueue);

/* ===================== Data functions ===================== */
async function loadLibrary(){ const res=await fetch('?action=library'); allTracks=await res.json(); }
async function loadLikes(){ const [a,b]=await Promise.all([fetch('?action=likes'), fetch('?action=likes_paths')]); likedIds=await a.json(); likedPaths=await b.json(); }
async function cleanupLibrary(){ const res=await fetch('?action=cleanup',{method:'POST'}); const data=await res.json(); showToast(data.error?('⚠️ '+data.error):t('library.cleaned',{n:data.removed})); renderLibrary(); }
async function loadPlaylists(){ const res=await fetch('?action=playlists'); return await res.json(); }
async function createPlaylist(name){ const form=new FormData(); form.append('name',name); const r=await fetch('?action=create_playlist',{method:'POST',body:form}); return r.json(); }
async function deletePlaylist(id){ const form=new FormData(); form.append('id',id); await fetch('?action=delete_playlist',{method:'POST',body:form}); }
async function addToPlaylist(plId,trackId){ const form=new FormData(); form.append('playlist_id',plId); form.append('track_id',trackId); await fetch('?action=add_to_playlist',{method:'POST',body:form}); }
async function removeFromPlaylist(plId,trackId){ const form=new FormData(); form.append('playlist_id',plId); form.append('track_id',trackId); await fetch('?action=remove_from_playlist',{method:'POST',body:form}); }
async function toggleLike(trackId){ const form=new FormData(); form.append('track_id',trackId); const r=await fetch('?action=toggle_like',{method:'POST',body:form}); const d=await r.json(); if(d.liked){ if(!likedIds.includes(trackId)) likedIds.push(trackId); } else { likedIds=likedIds.filter(x=>x!==trackId); } return d; }
async function toggleLikePath(path){ const form=new FormData(); form.append('path',path); const r=await fetch('?action=toggle_like_path',{method:'POST',body:form}); const d=await r.json(); if(d.liked){ if(!likedPaths.includes(path)) likedPaths.push(path); if(d.track_id&&!likedIds.includes(d.track_id)) likedIds.push(d.track_id); } else { likedPaths=likedPaths.filter(x=>x!==path); if(d.track_id) likedIds=likedIds.filter(x=>x!==d.track_id); } return d; }

/* ===================== UI rendering ===================== */
async function renderLibrary(){
    await loadLibrary();
    await loadLikes();
    const list=document.getElementById('libraryList');
    const scrollTop=list.scrollTop;
    list.innerHTML='';
    const q=(document.getElementById('searchInput').value||'').trim().toLowerCase();
    let shown=0;
    allTracks.forEach(t=>{
        if(q){
            const hay=(t.title||'')+' '+(t.artist||'')+' '+(t.path||'');
            if(!hay.toLowerCase().includes(q)) return;
        }
        shown++;
        const div=document.createElement('div');
        div.className=`track-item${t.id===currentTrackId?' active':''}`;
        div.innerHTML=`
            <div class="track-info-text"><span class="song-title">🎵 ${esc(t.title)||t('library.noname')}</span><span class="song-artist">${esc(t.artist)||t('library.unknownArtist')}</span></div>
            <div class="track-btns">
                <button class="like ${likedIds.includes(t.id)?'liked':''}" data-id="${t.id}">❤</button>
                <button class="add-pl-btn" data-id="${t.id}">➕</button>
            </div>`;
        div.querySelector('.like').addEventListener('click',async(e)=>{
            e.stopPropagation();
            const btn=e.currentTarget;
            const id=parseInt(btn.dataset.id);
            const d=await toggleLike(id);
            btn.classList.toggle('liked', d.liked);
            updatePlayerLike();
        });
        div.querySelector('.add-pl-btn').addEventListener('click',(e)=>{
            e.stopPropagation();
            showAddToPlaylistPopup(e.clientX,e.clientY,parseInt(e.currentTarget.dataset.id));
        });
        div.addEventListener('click',()=>{ playLibraryQueue(t.id); });
        list.appendChild(div);
    });
    if(q && shown===0) list.innerHTML='<div class="empty-hint">'+t('library.noMatch')+'</div>';
    list.scrollTop=scrollTop;
}
document.getElementById('searchInput').addEventListener('input',()=>renderLibrary());

function showAddToPlaylistPopup(x,y,trackId){
    const popup=document.getElementById('playlistPopup');
    popup.innerHTML='';
    loadPlaylists().then(pls=>{
        const userPls=pls.filter(p=>p.special!=='likes'&&Number(p.id)>0);
        if(userPls.length===0) popup.innerHTML='<div>'+t('playlists.none')+'</div>';
        else{
            userPls.forEach(p=>{
                const item=document.createElement('div');
                item.textContent=p.name;
                item.addEventListener('click',()=>{ addToPlaylist(p.id,trackId); popup.style.display='none'; });
                popup.appendChild(item);
            });
            const allItem=document.createElement('div');
            allItem.textContent=t('playlists.addAll');
            allItem.addEventListener('click',()=>{ userPls.forEach(p=>addToPlaylist(p.id,trackId)); popup.style.display='none'; });
            popup.appendChild(allItem);
        }
        popup.style.display='block';
        const r=popup.getBoundingClientRect();
        popup.style.left=Math.min(x,window.innerWidth-r.width-8)+'px';
        popup.style.top=Math.min(y,window.innerHeight-r.height-8)+'px';
    });
}
document.addEventListener('click',e=>{ if(!e.target.closest('#playlistPopup')&&!e.target.closest('.add-pl-btn')) document.getElementById('playlistPopup').style.display='none'; });

/* ===================== Explorer ===================== */
let explorerPath='', explorerFiles=[], explorerHistory=[];

function pushHistory(path){ if(explorerHistory[explorerHistory.length-1]!==path) explorerHistory.push(path); }

function navigateExplorer(path){
    pushHistory(explorerPath);
    if(path==='') loadDrives();
    else loadExplorer(path);
}

async function loadExplorer(path){
    const res=await fetch('?action=explorer&path='+encodeURIComponent(path));
    const data=await res.json();
    explorerPath=path;
    explorerFiles=data.files;
    renderFolderTree(path,data.folders);
    renderExplorerFiles();
    renderExplorerHead();
}

function renderExplorerHead(){
    const crumb=document.getElementById('explorerCrumb');
    const backBtn=document.getElementById('explorerBack');
    const clean=explorerPath.replace(/\\/g,'/');
    const parts=clean.split('/').filter(Boolean);
    crumb.innerHTML = '<b>' + esc(clean || '/') + '</b>';
    backBtn.disabled = explorerHistory.length === 0;
}

function renderFolderTree(currentPath,folders){
    const tree=document.getElementById('folderTree');
    tree.innerHTML='<div class="folder-item" data-path=""><i>🖥️</i> ' + t('explorer.myComputer') + '</div>';
    const normPath=currentPath.replace(/\\/g,'/');
    const isAbsPosix=normPath.startsWith('/');
    const parts=normPath.split('/').filter(Boolean);
    let cum=isAbsPosix?'/':'';
    const crumbs=[];
    parts.forEach((p,i)=>{
        if(isAbsPosix) cum=(cum==='/'?'/'+p:cum+'/'+p);
        else cum+=(i===0?p:'/'+p);
        crumbs.push({path:cum,name:p});
    });
    crumbs.forEach((c,i)=>{
        const isCurrent=(i===crumbs.length-1);
        tree.innerHTML+=`<div class="folder-item ${isCurrent?'current':'ancestor'}" data-path="${esc(c.path)}"><i>📁</i> ${esc(c.name)}</div>`;
    });
    folders.forEach(f=>{
        const full=normPath ? (normPath==='/'?'/'+f:normPath.replace(/\/$/,'')+'/'+f) : f;
        tree.innerHTML+=`<div class="folder-item" data-path="${esc(full)}"><i>📁</i> ${esc(f)}</div>`;
    });
    document.querySelectorAll('#folderTree .folder-item').forEach(item=>{
        item.addEventListener('click',function(){
            navigateExplorer(this.dataset.path);
        });
    });
}

function renderExplorerFiles(){
    const list=document.getElementById('explorerFileList');
    list.innerHTML='';
    explorerFiles.forEach(f=>{
        const div=document.createElement('div'); div.className='track-item';
        const liked=likedPaths.includes(f.path);
        div.innerHTML=`
            <span style="flex:1; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">🎵 ${esc(f.name)}</span>
            <div class="track-btns">
                <button class="like ${liked?'liked':''}" data-path="${esc(f.path)}">❤</button>
            </div>`;
        div.querySelector('.like').addEventListener('click',async(e)=>{
            e.stopPropagation();
            const btn=e.currentTarget;
            const d=await toggleLikePath(btn.dataset.path);
            btn.classList.toggle('liked', d.liked);
            updatePlayerLike();
        });
        div.addEventListener('click',()=>{
            playExplorerQueue(explorerFiles, f.path);
        });
        list.appendChild(div);
    });
}

async function loadDrives(){
    const res=await fetch('?action=drives');
    const drives=await res.json();
    explorerPath=''; explorerFiles=[];
    renderExplorerHead();
    const tree=document.getElementById('folderTree');
    tree.innerHTML='<div class="folder-item" data-path=""><i>🖥️</i> ' + t('explorer.myComputer') + '</div>';
    drives.forEach(d=>{ tree.innerHTML+=`<div class="folder-item" data-path="${esc(d)}"><i>💽</i> ${esc(d)}</div>`; });
    document.querySelectorAll('#folderTree .folder-item').forEach(item=>{
        item.addEventListener('click',function(){
            navigateExplorer(this.dataset.path);
        });
    });
    document.getElementById('explorerFileList').innerHTML='';
}

document.getElementById('explorerBack').addEventListener('click',()=>{
    if(explorerHistory.length===0) return;
    const prev=explorerHistory.pop();
    if(prev==='') loadDrives();
    else loadExplorer(prev);
});
document.getElementById('explorerPlayAll').addEventListener('click',()=>{
    if(explorerFiles.length===0) return;
    playExplorerQueue(explorerFiles, explorerFiles[0].path);
});
document.getElementById('explorerScanRecursive').addEventListener('click',async()=>{
    if(!explorerPath) return;
    const form=new FormData(); form.append('path',explorerPath);
    const res=await fetch('?action=scan',{method:'POST',body:form});
    const data=await res.json();
    showToast(data.error?('⚠️ '+data.error):t('library.added',{n:data.added||0}));
    renderLibrary();
});

document.getElementById('scanBtn').addEventListener('click',async()=>{
    const path=document.getElementById('scanPath').value.trim();
    if(!path){ showToast(t('library.scanPath')); return; }
    const form=new FormData(); form.append('path',path);
    const res=await fetch('?action=scan',{method:'POST',body:form});
    const data=await res.json();
    showToast(data.error?('⚠️ '+data.error):t('library.added',{n:data.added||0}));
    renderLibrary();
});
document.getElementById('cleanupBtn').addEventListener('click',cleanupLibrary);

/* ===================== Playlist management ===================== */
document.getElementById('newPlaylistBtn').addEventListener('click',async()=>{
    const name=prompt(t('playlists.namePrompt'));
    if(name){
        const res=await createPlaylist(name);
        if(res.error){ showToast('⚠️ '+(res.error==='Duplicate'?t('playlists.dup'):t('playlists.invalid'))); }
        else { await reloadPlaylistSelect(); showToast(t('playlists.created')); }
    }
});
document.getElementById('deletePlaylistBtn').addEventListener('click',async()=>{
    const id=document.getElementById('playlistSelect').value; if(!id) return;
    const isSpecial=document.getElementById('playlistSelect').selectedOptions[0]?.dataset.special==='likes';
    if(isSpecial){ showToast(t('playlists.likesProtected')); return; }
    if(confirm(t('playlists.deleteConfirm'))){ await deletePlaylist(id); await reloadPlaylistSelect(); showToast(t('playlists.deleted')); }
});
document.getElementById('playlistSelect').addEventListener('change',async function(){
    const id=this.value; if(!id) return;
    const list=document.getElementById('playlistTrackList');
    const isSpecial=this.selectedOptions[0]?.dataset.special==='likes';
    document.getElementById('deletePlaylistBtn').disabled=isSpecial;
    if(isSpecial){ await renderLikedPlaylist(list); return; }
    const res=await fetch('?action=playlist_tracks&id='+id);
    const tracks=await res.json();
    list.innerHTML='';
    tracks.forEach(t=>{
        const div=document.createElement('div'); div.className='track-item';
        div.innerHTML=`
            <div class="track-info-text"><span class="song-title">🎵 ${esc(t.title)}</span><span class="song-artist">${esc(t.artist)}</span></div>
            <div class="track-btns"><button class="remove-pl" data-id="${t.id}">🗑</button></div>`;
        div.querySelector('.remove-pl').addEventListener('click',async(e)=>{
            e.stopPropagation();
            await removeFromPlaylist(id,t.id);
            this.dispatchEvent(new Event('change'));
        });
        div.addEventListener('click',async()=>{
            const checkRes=await fetch('?action=check_track&id='+t.id);
            const checkData=await checkRes.json();
            if(!checkData.exists){
                div.classList.add('fading-out');
                div.addEventListener('animationend',()=>div.remove());
                showToast(t('playlists.removedFile'));
                return;
            }
            if(!allTracks.find(tr=>tr.id==t.id)) allTracks.push(t);
            playPlaylistQueue(tracks.map(x=>x.id), t.id);
        });
        list.appendChild(div);
    });
});
async function reloadPlaylistSelect(){
    const pls=await loadPlaylists();
    const sel=document.getElementById('playlistSelect');
    sel.innerHTML='<option value="">'+t('playlists.select')+'</option>';
    pls.forEach(p=>{
        const opt=document.createElement('option');
        opt.value=p.id;
        if(p.special==='likes'){
            opt.dataset.special='likes';
            opt.textContent=t('playlists.likes');
        } else {
            opt.textContent=p.name;
        }
        sel.appendChild(opt);
    });
}

/* پخش آهنگ‌های لایک‌شده (پلی‌لیست مجازی id=0) */
function playLikedQueue(startPath){
    const paths=[...likedPaths];
    if(!paths.length){ showToast(t('playlists.noLikes')); return; }
    const files=paths.map(p=>({path:p, name:p.split('/').pop()||p}));
    playExplorerQueue(files, startPath||paths[0]);
}

/* رندر لیست آهنگ‌های لایک‌شده داخل پلی‌لیست مجازی */
async function renderLikedPlaylist(list){
    list.innerHTML='';
    if(!likedPaths.length){ list.innerHTML='<div class="empty-hint">'+t('playlists.noLikes')+'</div>'; return; }
    likedPaths.forEach(path=>{
        const t2=allTracks.find(tr=>tr.path===path)||{id:-1,path,title:path.split('/').pop()||path,artist:''};
        const div=document.createElement('div'); div.className='track-item';
        div.innerHTML=`
            <div class="track-info-text"><span class="song-title">🎵 ${esc(t2.title)}</span><span class="song-artist">${esc(t2.artist||'')}</span></div>
            <div class="track-btns"><button class="like like-active" data-id="${t2.id}" title="${t('playlists.likes')}">❤️</button></div>`;
        div.querySelector('.like').addEventListener('click',async e=>{
            e.stopPropagation();
            const d=await toggleLikePath(path);
            if(!d.liked){ div.classList.add('fading-out'); div.addEventListener('animationend',()=>div.remove()); }
            renderLibrary();
            renderExplorerFiles();
            updatePlayerLike();
            if(!likedPaths.length) list.innerHTML='<div class="empty-hint">'+t('playlists.noLikes')+'</div>';
        });
        div.addEventListener('click',()=>playLikedQueue(path));
        list.appendChild(div);
    });
}

/* ===================== Player controls ===================== */
document.getElementById('playPauseBtn').addEventListener('click',()=>{
    initAudioContext();
    if(!audio.src && allTracks.length){
        playLibraryQueue(allTracks[0].id);
    } else if(!audio.src){
        showToast(t('player.noLibrary'));
    } else {
        if(audio.paused){
            audio.play();
            document.getElementById('playPauseBtn').textContent='⏸';
            document.getElementById('playPauseBtn').classList.add('playing');
        } else {
            audio.pause();
            document.getElementById('playPauseBtn').textContent='▶';
            document.getElementById('playPauseBtn').classList.remove('playing');
        }
    }
});
document.getElementById('playerLikeBtn').addEventListener('click',async(e)=>{
    e.stopPropagation();
    if(currentTrackId>=0){
        const d=await toggleLike(currentTrackId);
        showToast(d.liked?t('toast.liked'):t('toast.unliked'));
    } else if(currentDirectPath){
        const d=await toggleLikePath(currentDirectPath);
        showToast(d.liked?t('toast.liked'):t('toast.unliked'));
    }
    updatePlayerLike();
    renderLibrary();
    renderExplorerFiles();
});

function highlightActive(){
    document.querySelectorAll('.track-item').forEach(el=>el.classList.remove('active'));
    document.querySelectorAll('.like[data-id]').forEach(btn=>{
        if(parseInt(btn.dataset.id)===currentTrackId) btn.closest('.track-item').classList.add('active');
    });
}

/* ===================== Navigation ===================== */
document.querySelectorAll('.nav button').forEach(btn=>{
    btn.addEventListener('click',function(){
        document.querySelectorAll('.nav button').forEach(b=>b.classList.remove('active'));
        this.classList.add('active');
        const page=this.dataset.page;
        document.querySelectorAll('.page').forEach(p=>p.classList.remove('active'));
        document.getElementById('page-'+page).classList.add('active');
        if(page==='library') renderLibrary();
        if(page==='playlists') reloadPlaylistSelect();
        if(page==='explorer') loadDrives();
    });
});

/* ===================== Init ===================== */
(async()=>{
    buildEQSliders();
    applyLang();
    await loadLibrary();
    await loadLikes();
    renderLibrary();
    reloadPlaylistSelect();
    updatePlayerLike();
    updateRepeatButton();
})();

/* ===================== PWA (v3.0) ===================== */
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('sw.js').catch(() => {});
    });
}
</script>
</body>
</html>
