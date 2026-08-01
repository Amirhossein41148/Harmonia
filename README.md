# 🎧 Harmonia — Web Music Player

> **v2.5.0** — A beautiful, single-file web music player built with **PHP + SQLite + HTML5**.
> No JavaScript frameworks. No build tools. No database setup. Just PHP.

![PHP](https://img.shields.io/badge/PHP-8.0%2B-777BB4?logo=php&logoColor=white)
![SQLite](https://img.shields.io/badge/SQLite-3-003B57?logo=sqlite&logoColor=white)
![License](https://img.shields.io/badge/license-MIT-green)
![Platform](https://img.shields.io/badge/platform-Windows%20%7C%20Linux%20%7C%20macOS-lightgrey)
![Size](https://img.shields.io/badge/single--file-100%25-blue)

---

## ✨ Features

- 🎵 **Play your music library** — scan folders, auto-reads ID3 tags (title / artist / album, fully supports **Persian & UTF-8**)
- 🖼️ **Album art** — embedded cover art (APIC/PIC frames) shown on the player + blurred animated background
- 🌐 **Bilingual UI** — Farsi (RTL) and English (LTR), switch anytime from Settings, preference remembered
- ❤️ **Favorites** — like any track (player, library, or explorer) and find it in the protected "Favorites" virtual playlist
- 📂 **Playlists** — create / delete / add-to / play your own playlists
- 📁 **Explorer** — browse folders on the server, breadcrumb + back button, play a folder, scan into library
- 📜 **Play queue** — see the current queue, jump to any track, remove tracks, clear the queue
- 🔍 **Instant search** — filter the library as you type
- 🎚️ **10-band equalizer** — presets (Flat / Chill / Phonk / Custom) with Web Audio API
- 🔁 **Smart playback** — shuffle, repeat-one, repeat-all, auto-advance, previous/next in every mode (unified queue engine)
- ⏭️ **HTTP Range streaming** — seeking is instant even on huge files (206 Partial Content)
- 😴 **Sleep timer** — stop playback automatically after 15 / 30 / 60 minutes
- 📱 **Media Session** — lock-screen controls & keyboard media keys on supported devices
- 🖥️ **Keyboard shortcuts** — Space (play/pause), ←/→ (seek), N (next), P (prev)
- 🎛️ **Playback speed** — 0.5× – 2.0×
- 🔒 **Security hardened** — prepared statements, XSS escaping, file-path whitelist, database stored outside the webroot, dev-server router guard

---

## 🚀 Setup — from zero to playing music (step by step)

### 0) What you need

Only **PHP** — that's it. No database server, no Composer, no Node.js, no web server required
(you can use PHP's built-in server, or Apache/nginx if you prefer).

### 1) Install PHP

#### 🪟 Windows

**Option A — XAMPP (easiest):**
1. Download from <https://www.apachefriends.org> (PHP is bundled)
2. Run the installer, accept defaults
3. PHP will be at `C:\xampp\php\php.exe`

**Option B — Official installer:**
1. Download PHP (Windows x64) from <https://windows.php.net/download/>
2. Extract to `C:\php`
3. Add `C:\php` to your **PATH** (Settings → System → Advanced → Environment Variables → edit `Path` → add `C:\php`)

#### 🐧 Linux (Debian / Ubuntu)

```bash
sudo apt update
sudo apt install php-cli php-sqlite3 php-mbstring php-fileinfo -y
php -v   # verify
```

For **RHEL / Fedora / CentOS**:
```bash
sudo dnf install php-cli php-sqlite php-mbstring php-fileinfo -y
```

> ℹ️ **PHP 8.0+ required** (8.1–8.4 recommended). Check your version with `php -v`.

#### 🍎 macOS

```bash
brew install php
php -v   # verify
```

### 2) Get the code

```bash
git clone https://github.com/Amirhossein41148/Harmonia.git
cd Harmonia
```

> No `git`? Just download the ZIP from the [releases page](https://github.com/Amirhossein41148/Harmonia/releases)
> and extract it. You only need `index.php` and `router.php`.

### 3) Run it

#### ▶️ Option A — PHP built-in server (easiest, recommended for testing)

```bash
php -S localhost:8080 router.php
```

Then open **<http://localhost:8080>** in your browser. 🎉

> `router.php` blocks direct downloads of the database (`.db` files) and `data/`
> — the built-in server ignores `.htaccess`, so this guard is required.

#### ▶️ Option B — Apache

1. Put the folder in your webroot (e.g. `htdocs/` on XAMPP, `/var/www/html/` on Linux)
2. Make sure `mod_php` or `php-fpm` is enabled
3. Open <http://localhost/Harmonia/>

> Apache automatically respects the included `.htaccess` (blocks `.db` and `data/`).

#### ▶️ Option C — nginx

```nginx
server {
    listen 80;
    server_name music.local;
    root /var/www/Harmonia;
    index index.php;

    location ~ \.db$ { deny all; }
    location ^~ /data/ { deny all; }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }
}
```

### 4) First run

1. Open the app → go to **📁 Explorer**
2. Navigate to the folder containing your music (or type the path in the **Library** tab and click **🔍 Scan**)
3. Click **🔄 Scan to library** on any folder
4. Your songs appear in **📚 Library** — click one to play! 🎶

> 💾 Everything (library, likes, playlists) is saved in a local SQLite database
> (`musicplayer.db`) — it persists across restarts automatically.

### 5) Ports, LAN & mobile

To listen on your LAN (so your phone can use it):

```bash
php -S 0.0.0.0:8080 router.php
```

Then open `http://<your-ip>:8080` from any device on the same network.

---

## 📖 User guide

| Where | What you can do |
|---|---|
| 🎧 **Player** | Play/pause, seek, like, shuffle, repeat, queue, speed |
| 📚 **Library** | All scanned tracks, search box, like, add to playlist, cleanup missing files |
| 📂 **Playlists** | Favorites (auto, protected), create/delete your own, add tracks |
| 📁 **Explorer** | Browse folders, breadcrumb + back, play all, scan to library, like files |
| ⚙️ **Settings** | Language toggle, playback speed, sleep timer, equalizer |

### Keyboard shortcuts

| Key | Action |
|---|---|
| `Space` | Play / Pause |
| `←` / `→` | Seek −5s / +5s |
| `N` | Next track |
| `P` | Previous track |

---

## 🔌 API reference (for tinkerers)

All endpoints return JSON unless noted. Base: `index.php?action=...`

| Action | Method | Params | Returns |
|---|---|---|---|
| `library` | GET | — | All tracks `[{id,path,title,artist}]` |
| `scan` | GET | `path` | `{success, added, total}` |
| `cleanup` | GET | — | `{removed}` (drops missing files) |
| `stream` | GET | `id` | Audio bytes (**Range supported**) |
| `stream_file` | GET | `path` | Audio bytes by path (whitelisted) |
| `cover` | GET | `id` *or* `path` | Embedded album art image (jpeg/png) |
| `check_track` | GET | `id` | `{exists}` |
| `explorer` | GET | `path` | `{folders:[], files:[{name,path}]}` |
| `drives` | GET | — | Root folders |
| `likes` | GET | — | `[track_id,...]` |
| `likes_paths` | GET | — | `[path,...]` |
| `toggle_like` | POST | `track_id` | `{ok, liked}` |
| `toggle_like_path` | POST | `path` | `{ok, liked, track_id}` |
| `playlists` | GET | — | Playlists + virtual Favorites (`special:"likes"`) |
| `playlist_tracks` | GET | `id` | Tracks in playlist |
| `create_playlist` | POST | `name` | `{id, name}` |
| `delete_playlist` | POST | `id` | `{ok}` (Favorites → 403) |
| `add_to_playlist` | POST | `playlist_id, track_id` | `{ok}` (Favorites → 403) |
| `remove_from_playlist` | POST | `playlist_id, track_id` | `{ok}` |

---

## 🗂 Project structure

```
Harmonia/
├── index.php        ← the whole app (UI + API + DB) — one file
├── router.php       ← security guard for `php -S` (blocks *.db, data/)
├── README.md        ← this file
├── README_Fa.md     ← فارسی 🇮🇷
└── LICENSE
```

On first run the app creates `.harmonia-data/` **outside the webroot** (one level up)
for the database. If that's not possible, it falls back to `data/` (protected by `.htaccess`).

---

## 🔒 Security notes

- ✅ **SQL injection** — prepared statements everywhere
- ✅ **XSS** — all dynamic output HTML-escaped
- ✅ **Arbitrary file read** — `stream_file` / `cover` / `toggle_like_path` only accept audio files; everything else → `403`
- ✅ **Database exposure** — DB lives outside the webroot; `router.php` + `.htaccess` block `.db` anyway
- ✅ **Range requests** — validated, invalid ranges → `416`

---

## 🐛 Troubleshooting

| Problem | Fix |
|---|---|
| `php: command not found` | PHP is not installed or not in PATH (see step 1) |
| Blank page | `php -l index.php` to lint; check PHP version ≥ 8.0 |
| Persian tags look broken | Install `php-mbstring` (and `php-fileinfo`) |
| Seek bar doesn't jump | You're using an old version — Range streaming needs v2.3.0+ |
| Database downloads as a file | You're using `php -S` **without** `router.php` — add it |
| `403 Forbidden` when streaming | The file is not an audio file or is outside allowed paths |
| Slow scan on huge libraries | v2.5.0 scans with transactions — one pass |

---

## 🧪 Testing

The project is tested with:
- **PHP lint** (`php -l`) on every change
- **Node.js** unit tests for the queue engine (24+ cases: repeat modes, shuffle, auto-advance)
- **jsdom** browser tests (playback, language switch, favorites playlist, explorer)
- **HTTP API tests** (all endpoints, Range 206/416, security 403s)
- **XSS** tests with hostile filenames

---

## 📜 Changelog

### v2.5.0 (newest)
- 🖼️ **Album art** — embedded cover shown on player + blurred background
- 🔍 **Instant search** in library
- 📜 **Play queue panel** — view / jump / remove / clear
- 😴 **Sleep timer** (15/30/60 min)
- 📱 **Media Session** API (lock-screen / media keys)
- ⌨️ **Keyboard shortcuts** (Space, ←/→, N, P)
- 🐛 Fixed floating "bubble" ripple on like button & equalizer close button
- 🐛 Fixed toast stacking (old toast removed before new one)

### v2.4.0
- 🌐 Full Farsi/English i18n with RTL/LTR
- ❤️ Favorites virtual playlist (protected, auto-named per language)
- 🎵 Like button on player page
- 🎛 Prettier transport controls (glassy, color-coded states)
- 📁 Explorer: like buttons, breadcrumb, back button, yellow path highlight
- 🔧 Unified queue engine — fixes repeat/next/prev auto-advance bug

### v2.3.0
- 🔒 Security: prepared statements, whitelisted streaming, DB moved out of webroot, router.php
- 🎯 Fixed biggest bug: auto-advance played backwards/stopped
- ⏩ HTTP Range streaming — seek bar finally works
- 🏷️ Fixed ID3 parsing (Persian/UTF-8 tags, offset bugs)

---

## 📄 License

MIT — do whatever you want, just keep the copyright notice.

---

Made with ❤️ by [Premedo](https://github.com/Amirhossein41148)
