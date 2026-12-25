# 🎧 Harmonia — Web Music Player

> **v3.1.1** — Cross-OS hardening & bug-fix release: `POST`-only `scan`/`cleanup`, `MediaSession` artwork, POSIX/Android explorer & drive fixes, `ensureTrack()` SQL fix, hardened `router.php`, shell IP-detection fix.
> A beautiful, single-file web music player built with **PHP + SQLite + HTML5**.
> No JavaScript frameworks. No build tools. No database setup. Just PHP.
> Runs on **Windows, Linux, macOS, and Android** (Termux / PWA).

![PHP](https://img.shields.io/badge/PHP-8.0%2B-777BB4?logo=php&logoColor=white)
![SQLite](https://img.shields.io/badge/SQLite-3-003B57?logo=sqlite&logoColor=white)
![License](https://img.shields.io/badge/license-MIT-green)
![Platform](https://img.shields.io/badge/platform-Windows%20%7C%20Linux%20%7C%20macOS%20%7C%20Android-lightgrey)
![Size](https://img.shields.io/badge/single--file-100%25-blue)
<img width="1672" height="941" alt="harmonia" src="https://github.com/user-attachments/assets/abfcf84c-ebf0-4972-a428-577f7c593476" />
---
## 🌍 Languages
- [🇬🇧 English](README.md)
- [🇮🇷 فارسی](README_Fa.md)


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
- ⌨️ **Keyboard shortcuts** — Space (play/pause), ←/→ (seek), N (next), P (prev)
- 🎛️ **Playback speed** — 0.5× – 2.0×
- 📲 **PWA / installable** — add to home screen on your phone, full-screen app, offline shell
- 🔒 **Security hardened** — prepared statements, XSS escaping, file-path whitelist, database stored outside the webroot, dev-server router guard

### New in v3.0

- 📲 **Progressive Web App** — installable on Android/iOS home screen (`manifest.json` + `sw.js`), custom icons, offline-capable shell
- 📱 **Android support** — one-command setup on Termux (`setup-termux.sh`), no root needed
- 🚀 **One-click launchers** — `start.bat` (Windows), `start.sh` (Linux/macOS), `setup-termux.sh` (Android)
- 🔀 **Fixed RTL transport buttons** — Previous/Next mirror correctly in Farsi mode
- 🧹 Fixed various small bugs

---

## 🚀 Quick start (3 ways)

| Platform | Command | Notes |
|---|---|---|
| 🪟 Windows | `start.bat` (double-click) | Auto-detects PHP + LAN IP; binds `0.0.0.0:8080` for phone access |
| 🐧 Linux / 🍎 macOS | `bash start.sh` | Detects LAN IP automatically |
| 📱 Android (Termux) | `bash setup-termux.sh` | Installs PHP automatically |

> 💡 PHP 8.0+ required. See the full 0-to-100 guide below.

---

## 🚀 Setup — from zero to playing music (step by step)

### 0) What you need

Only **PHP** — that's it. No database server, no Composer, no Node.js, no web server required
(you can use PHP's built-in server, or Apache/nginx if you prefer — see **README_Server.md**).

### 1) Install PHP

#### 🪟 Windows

**Option A — XAMPP (easiest):**
1. Download from <https://www.apachefriends.org> (PHP is bundled)
2. Run the installer, accept defaults
3. PHP will be at `C:\xampp\php\php.exe` (auto-detected by `start.bat`)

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

**RHEL / Fedora / CentOS:**
```bash
sudo dnf install php-cli php-sqlite php-mbstring php-fileinfo -y
```

**Arch:**
```bash
sudo pacman -S php php-sqlite
```

> ℹ️ **PHP 8.0+ required** (8.1–8.4 recommended). Check with `php -v`.

#### 🍎 macOS

```bash
brew install php
php -v   # verify
```

#### 📱 Android (Termux)

1. Install **Termux** from F-Droid: <https://f-droid.org/packages/com.termux/>
2. Open Termux and grant storage access (for your music files):
   ```bash
   termux-setup-storage
   ```
3. That's it — `setup-termux.sh` handles the rest (see below).

### 2) Get the code

```bash
git clone https://github.com/Amirhossein41148/Harmonia.git
cd Harmonia
```

> No `git`? Download the ZIP from the [releases page](https://github.com/Amirhossein41148/Harmonia/releases)
> and extract it. You only need `index.php` and `router.php` (plus the launcher for your OS).

### 3) Run it

#### ▶️ Option A — Built-in PHP server (easiest, recommended for testing)

**Windows:** double-click `start.bat` (listens on all interfaces — phone access on same Wi-Fi works)
**Linux/macOS:** `bash start.sh`
**Android (Termux):** `bash setup-termux.sh`

Or manually:

```bash
php -S localhost:8080 router.php
```

Then open **<http://localhost:8080>** in your browser. 🎉

> `router.php` blocks direct downloads of the database (`.db` files) and `data/`
> — the built-in server ignores `.htaccess`, so this guard is required.

#### ▶️ Option B — Apache / nginx (server)

For a real server (VPS, shared hosting, always-on): see **`README_Server.md`** —
a complete 0-to-100 guide (PHP, Apache, nginx, HTTPS with Let's Encrypt, systemd, hardening).

### 4) First run

1. Open the app → go to **📁 Explorer**
2. Navigate to the folder containing your music (or type the path in the **Library** tab and click **🔍 Scan**)
3. Click **🔄 Scan to library** on any folder
4. Your songs appear in **📚 Library** — click one to play! 🎶

> 💾 Everything (library, likes, playlists) is saved in a local SQLite database
> (`musicplayer.db`) — it persists across restarts automatically.

### 5) LAN & mobile access

To listen from your phone (same Wi-Fi):

```bash
php -S 0.0.0.0:8080 router.php
```

The launcher scripts print your LAN IP automatically. Then open `http://<your-ip>:8080` on your phone.

---

## 📱 Android — full guide (Termux + PWA)

### 1) Install Termux

- From **F-Droid** (recommended): <https://f-droid.org/packages/com.termux/>
  (the Play Store version is outdated — use F-Droid)

### 2) Setup & run

```bash
# Allow access to your phone's storage (music files)
termux-setup-storage

# Download Harmonia
pkg install -y git
git clone https://github.com/Amirhossein41148/Harmonia.git
cd Harmonia

# Install PHP + start (one command)
bash setup-termux.sh
```

The script installs PHP if needed, detects your IP, and starts the server.

### 3) Install as an app (PWA)

1. With the server running, open **<http://127.0.0.1:8080>** in Chrome/Edge on your phone
2. Tap the browser menu → **Add to Home screen** (or "Install app")
3. Harmonia now appears as a full-screen app with its own icon 🎵

> Your music lives under `~/storage/music` (Termux's link to `/sdcard/Music`).
> Scan that path in the Library tab.

> ⚠️ **Note:** PHP's built-in server runs only while Termux is open and the script is running.
> For 24/7 service, use **README_Server.md** (host on a real server) or keep Termux running.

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
| `scan` | POST | `path` | `{success, added, total}` |
| `cleanup` | POST | — | `{removed}` (drops missing files) |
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
├── index.php          ← the whole app (UI + API + DB) — one file
├── router.php         ← security guard for `php -S` (blocks *.db, data/)
├── manifest.json      ← PWA manifest (installable app on phone)
├── sw.js              ← service worker (offline shell, never caches audio)
├── assets/
│   ├── icon-192.png   ← PWA icon
│   └── icon-512.png   ← PWA icon (maskable)
├── start.bat          ← Windows launcher (double-click)
├── start.sh           ← Linux/macOS launcher
├── setup-termux.sh    ← Android/Termux installer + launcher
├── README.md          ← this file
├── README_Fa.md       ← فارسی 🇮🇷
├── README_Server.md   ← server deployment guide (0-to-100)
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
| `start.bat` shows "Press any key" immediately | Re-download from v3.0 release — old builds had LF line endings; v3.0 ships CRLF |
| `start.sh` / `setup-termux.sh` error with `\r` or `command not found: $'\r'` | The file was saved with Windows line endings. Fix: `sed -i 's/\r$//' start.sh` or `dos2unix start.sh` |
| Blank page | `php -l index.php` to lint; check PHP version ≥ 8.0 |
| Persian tags look broken | Install `php-mbstring` (and `php-fileinfo`) |
| Seek bar doesn't jump | You're using an old version — Range streaming needs v2.3.0+ |
| Database downloads as a file | You're using `php -S` **without** `router.php` — add it |
| `403 Forbidden` when streaming | The file is not an audio file or is outside allowed paths |
| Port 8080 already in use | `netstat -ano | findstr :8080` (Windows) / `ss -tlnp | grep 8080` (Linux) — then change the port in the launcher |
| "Add to Home Screen" not showing on phone | Open the site in Chrome/Edge, make sure it's over HTTP(S) and the manifest loads |

---

## 🧪 Testing

The project is tested with:
- **PHP lint** (`php -l`) on every change
- **Node.js** unit tests for the queue engine (24+ cases: repeat modes, shuffle, auto-advance)
- **jsdom** browser tests (playback, language switch, favorites playlist, explorer, search, queue panel)
- **HTTP API tests** (all endpoints, Range 206/416, security 403s, cover extraction)
- **XSS** tests with hostile filenames
- **Launcher tests** — `start.sh` executed for real, Termux setup simulated with mocks, line-ending (CRLF/LF) matrix verified

---

## 📜 Changelog

### v3.1.1
- 🔒 **API & router hardening** — `scan` and `cleanup` are now `POST`-only (`405` + `Allow: POST` on `GET`); `router.php` normalizes URL-encoding/backslashes and blocks `/.harmonia-data`, `/.git`, `/.env`, SQLite sidecars (`.db-wal`/`.db-shm`/`.db-journal`/`.sqlite`), and launcher scripts
- 🐛 **Fixed `ensureTrack()` SQL quoting bug** — switched to a prepared statement (fixes `toggleLikePath` for brand-new tracks on all platforms)
- 🐧🍎🤖 **Linux / macOS / Android explorer fixes** — `renderFolderTree()` now preserves the leading `/` on POSIX breadcrumbs; `listFolder()` removes double-slash `//` paths and sorts naturally; `getDrives()` surfaces readable user music folders (`$HOME/Music`, `/sdcard/Music`, `/Volumes/*`, `/mnt/*`, `/media/*`)
- 🖼️ **MediaSession artwork** — lock-screen and media-key controls now wire embedded album art automatically
- 🎧 **Streaming & scan resilience** — drains active output buffers before audio streaming, guards zero-byte files, suppresses disabled `set_time_limit` warnings, catches `Throwable` in `recursiveScan()`
- 🖥️ **Shell launchers** — fixed `ifconfig` `addr:` stripping order in `start.sh` / `setup-termux.sh` and added `termux-setup-storage` hint on Android; PWA cache bumped to `harmonia-v3.1.1`

### v3.1.0
- 🔒 **Server security warning** — `README_Server.md` now states clearly: no built-in auth, LAN/localhost only unless behind Basic Auth / an authenticated reverse proxy with `ALLOWED_ROOT` restricted
- 🖼️ **Cover MIME whitelist** — embedded APIC/PIC art is only served as `image/jpeg`, `image/png` or `image/webp` (declared MIME is never trusted)
- 🪟 **Windows launcher parity** — `start.bat` now falls back from port 8080 to 8081 and opens the browser automatically, like `start.sh` / `setup-termux.sh`
- 🌐 **Untagged files** now default to artist `Unknown` instead of a hard-coded Persian string
- 📲 **PWA** — service-worker cache bumped to `harmonia-v3.1.0`
- 🧹 **Cross-platform startup** — LF line endings enforced for shell scripts (`.gitattributes`), port conflict fallback + auto-open browser on Linux/macOS/Termux, scan hard cap (5000 files), safe `localStorage` wrapper, `viewport-fit=cover`

### v3.0.0-beta.1 (pre-release — test on all platforms)
- 🐛 **Windows:** `start.bat` now binds `0.0.0.0:8080` and prints your LAN IP (phone access fixed)
- 🐛 **macOS:** improved LAN IP detection in `start.sh`
- 🐛 **Android/Termux:** PHP extension check after install (`sqlite3`, `mbstring`, `fileinfo`)
- 🐛 **Mobile UI:** custom cursor hidden only on desktop mouse; touch devices keep normal cursor
- 🐛 **Explorer:** back button navigation fixed; play actions no longer pollute folder history
- 🐛 **Playlists:** “Add to playlist” popup skips protected Favorites (was showing blank / 403)
- 🐛 **Repeat button:** toast now shows correct mode labels (was showing “unknown”)
- 🐛 **PWA:** manifest `dir` set to `auto`; service worker cache bumped (drops `router.php` from cache)

### v3.0.0
- 📲 **PWA** — installable on Android/iOS home screen, custom icons, offline shell
- 📱 **Android/Termux support** — one-command setup (`setup-termux.sh`), no root
- 🚀 **One-click launchers** — `start.bat` (CRLF-safe, auto PHP detection), `start.sh` (multi-method IP detection), `setup-termux.sh`
- 🔀 **Fixed RTL transport buttons** — Previous/Next now mirror correctly in Farsi (flex-direction: row-reverse)
- 📚 **README_Server.md** — complete server deployment guide
- 🐛 Various bug fixes

### v2.5.0
- 🖼️ **Album art** — embedded cover shown on player + blurred background
- 🔍 **Instant search** in library
- 📜 **Play queue panel** — view / jump / remove / clear
- 😴 **Sleep timer** (15/30/60 min)
- 📱 **Media Session** API (lock-screen / media keys)
- ⌨️ **Keyboard shortcuts** (Space, ←/→, N, P)
- 🐛 Fixed floating "bubble" ripple on like button & equalizer close button
- 🐛 Fixed toast stacking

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
