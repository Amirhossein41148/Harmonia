<?php
// ====================== Music Player v2.0.2 ======================
header('Content-Type: text/html; charset=utf-8');

$action = $_GET['action'] ?? '';
$dbFile = __DIR__ . '/musicplayer.db';
$db = new SQLite3($dbFile);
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

function readBasicTags($filePath) {
    $tags = ['title' => pathinfo($filePath, PATHINFO_FILENAME), 'artist' => 'نامشخص'];
    if (!file_exists($filePath)) return $tags;
    $content = file_get_contents($filePath, false, null, 0, 4096);
    if (!$content) return $tags;
    if (preg_match('/TIT2.{4}([\x00-\x7F]+)/s', $content, $m)) {
        $t = trim($m[1], "\x00..\x1F");
        if (!empty($t)) $tags['title'] = $t;
    }
    if (preg_match('/TPE1.{4}([\x00-\x7F]+)/s', $content, $m)) {
        $a = trim($m[1], "\x00..\x1F");
        if (!empty($a)) $tags['artist'] = $a;
    }
    return $tags;
}

function getDrives() {
    $drives = [];
    for ($d = 'C'; $d <= 'Z'; $d++) {
        $path = $d . ':/';
        if (is_dir($path)) $drives[] = $path;
    }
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
        $full = $dir . '/' . $item;
        if (is_dir($full)) $res['folders'][] = $item;
        else {
            $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
            if (in_array($ext, ['mp3','wav','ogg','flac','m4a','aac'])) {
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
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $ext = strtolower($file->getExtension());
                if (in_array($ext, ['mp3','wav','ogg','flac','m4a','aac'])) {
                    $files[] = $file->getPathname();
                }
            }
        }
    } catch (Exception $e) {}
    return $files;
}

// API endpoints
if ($action === 'drives') { echo json_encode(getDrives()); exit; }
if ($action === 'explorer') { $path = $_GET['path'] ?? ''; echo json_encode(listFolder($path)); exit; }
if ($action === 'scan') {
    $folder = $_GET['path'] ?? '';
    if (is_dir($folder)) {
        $newFiles = recursiveScan($folder);
        $allPaths = $db->query("SELECT id, path FROM tracks");
        while ($row = $allPaths->fetchArray(SQLITE3_ASSOC)) {
            if (!file_exists($row['path'])) { $db->exec("DELETE FROM tracks WHERE id = " . $row['id']); }
        }
        $existing = [];
        $res = $db->query("SELECT path FROM tracks");
        while ($r = $res->fetchArray(SQLITE3_ASSOC)) $existing[] = $r['path'];
        foreach ($newFiles as $filePath) {
            if (!in_array($filePath, $existing)) {
                $tags = readBasicTags($filePath);
                $stmt = $db->prepare("INSERT OR IGNORE INTO tracks (path, title, artist) VALUES (:p, :t, :a)");
                $stmt->bindValue(':p', $filePath, SQLITE3_TEXT);
                $stmt->bindValue(':t', $tags['title'], SQLITE3_TEXT);
                $stmt->bindValue(':a', $tags['artist'], SQLITE3_TEXT);
                $stmt->execute();
            }
        }
        echo json_encode(['success' => true]);
    } else { echo json_encode(['error' => 'Invalid folder']); }
    exit;
}
if ($action === 'cleanup') {
    $removed = 0;
    $res = $db->query("SELECT id, path FROM tracks");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        if (!file_exists($row['path'])) { $db->exec("DELETE FROM tracks WHERE id = " . $row['id']); $removed++; }
    }
    echo json_encode(['removed' => $removed]); exit;
}
if ($action === 'check_track') {
    $id = intval($_GET['id'] ?? 0);
    $res = $db->querySingle("SELECT path FROM tracks WHERE id = $id", true);
    if ($res && file_exists($res['path'])) echo json_encode(['exists' => true]);
    else { $db->exec("DELETE FROM tracks WHERE id = $id"); echo json_encode(['exists' => false, 'removed' => $id]); }
    exit;
}
if ($action === 'library') {
    $tracks = [];
    $res = $db->query("SELECT id, path, title, artist FROM tracks ORDER BY title");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $tracks[] = $row;
    echo json_encode($tracks); exit;
}
if ($action === 'stream') {
    $id = intval($_GET['id'] ?? 0);
    $res = $db->querySingle("SELECT path FROM tracks WHERE id = $id", true);
    if (!$res) { http_response_code(404); exit; }
    $file = $res['path'];
    if (!file_exists($file)) { http_response_code(404); exit; }
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $mimes = ['mp3'=>'audio/mpeg','wav'=>'audio/wav','ogg'=>'audio/ogg','flac'=>'audio/flac','m4a'=>'audio/mp4','aac'=>'audio/aac'];
    header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}
if ($action === 'stream_file') {
    $file = $_GET['path'] ?? '';
    if (!file_exists($file)) { http_response_code(404); exit; }
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $mimes = ['mp3'=>'audio/mpeg','wav'=>'audio/wav','ogg'=>'audio/ogg','flac'=>'audio/flac','m4a'=>'audio/mp4','aac'=>'audio/aac'];
    header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}
if ($action === 'playlists') { $pls = []; $res = $db->query("SELECT id, name FROM playlists"); while ($row = $res->fetchArray(SQLITE3_ASSOC)) $pls[] = $row; echo json_encode($pls); exit; }
if ($action === 'playlist_tracks') {
    $plId = intval($_GET['id'] ?? 0);
    $tracks = [];
    $res = $db->query("SELECT t.id, t.path, t.title, t.artist FROM tracks t JOIN playlist_tracks pt ON t.id = pt.track_id WHERE pt.playlist_id = $plId ORDER BY pt.position");
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) $tracks[] = $row;
    echo json_encode($tracks); exit;
}
if ($action === 'create_playlist') { $name = $_POST['name'] ?? ''; if (empty($name)) exit('empty'); $db->exec("INSERT INTO playlists (name) VALUES ('" . SQLite3::escapeString($name) . "')"); echo json_encode(['id' => $db->lastInsertRowID(), 'name' => $name]); exit; }
if ($action === 'delete_playlist') { $id = intval($_POST['id'] ?? 0); $db->exec("DELETE FROM playlists WHERE id = $id"); echo 'ok'; exit; }
if ($action === 'add_to_playlist') {
    $plId = intval($_POST['playlist_id'] ?? 0); $trackId = intval($_POST['track_id'] ?? 0);
    $max = $db->querySingle("SELECT MAX(position) FROM playlist_tracks WHERE playlist_id = $plId") ?? 0;
    $db->exec("INSERT OR IGNORE INTO playlist_tracks (playlist_id, track_id, position) VALUES ($plId, $trackId, $max + 1)"); echo 'ok'; exit;
}
if ($action === 'remove_from_playlist') {
    $plId = intval($_POST['playlist_id'] ?? 0); $trackId = intval($_POST['track_id'] ?? 0);
    $db->exec("DELETE FROM playlist_tracks WHERE playlist_id = $plId AND track_id = $trackId"); echo 'ok'; exit;
}
if ($action === 'likes') { $likes = []; $res = $db->query("SELECT track_id FROM likes"); while ($row = $res->fetchArray(SQLITE3_ASSOC)) $likes[] = $row['track_id']; echo json_encode($likes); exit; }
if ($action === 'toggle_like') {
    $trackId = intval($_POST['track_id'] ?? 0);
    $exists = $db->querySingle("SELECT 1 FROM likes WHERE track_id = $trackId");
    if ($exists) $db->exec("DELETE FROM likes WHERE track_id = $trackId"); else $db->exec("INSERT INTO likes (track_id) VALUES ($trackId)");
    echo 'ok'; exit;
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>🎧 موزیک پلیر v2.0.2</title>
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
            font-family: 'Lalezar', 'Titr', 'Arial', cursive;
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
        </select>
        <div class="eq-bands" id="eqBands"></div>
    </div>
</div>

<script>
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

function showToast(msg) {
    const toast=document.createElement('div'); toast.className='toast'; toast.textContent=msg;
    document.body.appendChild(toast); setTimeout(()=>toast.remove(),2800);
}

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
    audio.src=`?action=stream&id=${id}`;
    audio.load();
    document.getElementById('nowPlaying').innerHTML=`<div class="track-title">🎵 ${track.title||track.name}</div><div class="track-artist">${track.artist||'───'}</div>`;
    audio.play().then(()=>{
        document.getElementById('playPauseBtn').textContent='⏸';
        document.getElementById('playPauseBtn').classList.add('playing');
    }).catch(e=>console.warn(e));
    highlightActive();
}

function playFileDirectly(filePath,fileName){
    initAudioContext();
    currentTrackId=-1;
    audio.src=`?action=stream_file&path=${encodeURIComponent(filePath)}`;
    audio.load();
    document.getElementById('nowPlaying').innerHTML=`<div class="track-title">🎵 ${fileName}</div><div class="track-artist">───</div>`;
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
    if(repeatMode===1){playTrackById(currentTrackId);return;}
    const next=queueIndex+1;
    if(next<playQueue.length){
        if(repeatMode===2){queueIndex=next;playTrackById(playQueue[queueIndex]);}
        else{stopPlayback();}
    }else{
        if(repeatMode===2){queueIndex=0;playTrackById(playQueue[queueIndex]);}
        else{stopPlayback();}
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
function fmt(s){const m=Math.floor(s/60),sec=Math.floor(s%60);return `${m}:${sec.toString().padStart(2,'0')}`;}

// Equalizer
function buildEQSliders(){
    const div=document.getElementById('eqBands');div.innerHTML='';
    eqFreqs.forEach((f,i)=>{
        const band=document.createElement('div');band.className='eq-band';
        band.innerHTML=`<input type="range" min="-12" max="12" value="${eqGains[i]}" step="0.5" data-idx="${i}"><span>${f}Hz</span>`;
        band.querySelector('input').addEventListener('input',function(e){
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
async function createPlaylist(name){const form=new FormData();form.append('name',name);await fetch('?action=create_playlist',{method:'POST',body:form});}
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
            <div class="track-info-text"><span class="song-title">🎵 ${t.title||'بی‌نام'}</span><span class="song-artist">${t.artist||'نامشخص'}</span></div>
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
        div.addEventListener('click',()=>{playTrackById(t.id);});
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
        popup.style.left=x+'px';popup.style.top=y+'px';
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
    parts.forEach((p,i)=>{cum+=(i===0?p:'/'+p);tree.innerHTML+=`<div class="folder-item" data-path="${cum}"><i>📁</i> ${p}</div>`;});
    folders.forEach(f=>tree.innerHTML+=`<div class="folder-item" data-path="${currentPath+'/'+f}"><i>📁</i> ${f}</div>`);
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
        div.innerHTML=`<span>🎵 ${f.name}</span>`;
        div.addEventListener('click',()=>{playFileDirectly(f.path,f.name);});
        list.appendChild(div);
    });
}
async function loadDrives(){
    const res=await fetch('?action=drives');const drives=await res.json();
    const tree=document.getElementById('folderTree');
    tree.innerHTML='<div class="folder-item" data-path=""><i>🖥️</i> My Computer</div>';
    drives.forEach(d=>tree.innerHTML+=`<div class="folder-item" data-path="${d}"><i>💽</i> ${d}</div>`);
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
        if(idx>=explorerFiles.length)return;
        const f=explorerFiles[idx];
        playFileDirectly(f.path,f.name);
        audio.addEventListener('ended',function tmp(){audio.removeEventListener('ended',tmp);idx++;playNextExplorer();});
    };
    playNextExplorer();
});
document.getElementById('explorerScanRecursive').addEventListener('click',async()=>{
    if(!explorerPath)return;
    await fetch(`?action=scan&path=${encodeURIComponent(explorerPath)}`);
    renderLibrary();
});

document.getElementById('scanBtn').addEventListener('click',async()=>{
    const path=document.getElementById('scanPath').value.trim();
    if(!path)return;
    await fetch(`?action=scan&path=${encodeURIComponent(path)}`);
    renderLibrary();
});
document.getElementById('cleanupBtn').addEventListener('click',cleanupLibrary);

// Playlist management
document.getElementById('newPlaylistBtn').addEventListener('click',async()=>{
    const name=prompt('نام پلی‌لیست جدید:');if(name){await createPlaylist(name);await reloadPlaylistSelect();}
});
document.getElementById('deletePlaylistBtn').addEventListener('click',async()=>{
    const id=document.getElementById('playlistSelect').value;if(!id)return;
    if(confirm('پلی‌لیست حذف شود؟')){await deletePlaylist(id);await reloadPlaylistSelect();}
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
            <div class="track-info-text"><span class="song-title">🎵 ${t.title}</span><span class="song-artist">${t.artist}</span></div>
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