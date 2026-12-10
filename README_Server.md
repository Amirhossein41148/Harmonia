# 🌐 Harmonia — Server Deployment Guide (0 to 100)

Complete step-by-step guide to run **Harmonia v3.1.0** on a real server
(VPS, dedicated server, or shared hosting) so it's available **24/7**
to you and anyone you share it with — no terminal window needed to keep it alive.

> 🏠 Just want it on your own PC/phone quickly? Use the built-in server:
> `start.bat` (Windows), `bash start.sh` (Linux/macOS), `bash setup-termux.sh` (Android).

> ⚠️ **SECURITY WARNING — READ BEFORE DEPLOYING ON A PUBLIC VPS**
>
> Harmonia has **no built-in authentication**. As shipped it is meant for
> **localhost / your trusted home LAN only** (that is what the launcher
> scripts assume). The Explorer, Library scan and streaming endpoints can
> browse and play audio files anywhere the PHP process can read.
>
> If you put Harmonia on a public VPS, you **must** protect it yourself:
>
> 1. Put it **behind authentication** — HTTP Basic Auth at the web-server
>    level, or an authenticated reverse proxy (e.g. nginx/Apache
>    `auth_basic`, Caddy basic auth, Cloudflare Access, a VPN…). Never
>    expose it bare on the public internet.
> 2. **Restrict file access with `ALLOWED_ROOT`** — set it (in `index.php`
>    on your deployed copy, or via an `auto_prepend_file`) to the single
>    folder that contains your music, e.g.
>    `define('ALLOWED_ROOT', '/var/www/music');`
>    With the default empty value the app can reach the whole filesystem
>    the PHP user can read.
> 3. Keep HTTPS enabled (section 7) and the firewall closed to everything
>    except SSH/80/443 (section 9).
>
> Without 1 + 2, anyone who finds the URL can browse/play your music and
> modify playlists. Do not skip this.

---

## Table of contents

1. [What you need](#0-what-you-need)
2. [Get a server & connect](#1-get-a-server--connect)
3. [Install PHP](#2-install-php)
4. [Install a web server (Apache or nginx)](#3-install-a-web-server)
5. [Upload the code](#4-upload-the-code)
6. [Configure Apache](#5a-configure-apache)
7. [Configure nginx](#5b-configure-nginx)
8. [File permissions](#6-file-permissions)
9. [HTTPS with Let's Encrypt](#7-https-with-lets-encrypt)
10. [Run it 24/7 (systemd)](#8-run-it-247-systemd)
11. [Security checklist](#9-security-checklist)
12. [Troubleshooting](#10-troubleshooting)

---

## 0) What you need

- A **Linux VPS** (Ubuntu 22.04/24.04 or Debian 12 recommended — this guide uses `apt`)
  — any provider works: Hetzner, DigitalOcean, Vultr, Contabo, OVH, etc.
  A $4–6/month VPS is plenty. 1 vCPU / 1–2 GB RAM / 20 GB disk is more than enough.
- **Root access** (you'll get `root` or a sudo user from the provider)
- A **domain name** (optional but strongly recommended for HTTPS — e.g. `music.example.com`)

> 💡 **No VPS?** Shared hosting with PHP 8.0+ also works — just upload `index.php`
> via cPanel/File Manager and skip the Apache/nginx sections (the host already runs one).

---

## 1) Get a server & connect

1. Create a VPS at your provider, choose **Ubuntu 24.04 LTS** (or Debian 12).
2. You'll receive an IP and a root password (or SSH key).
3. Connect from your PC:

**Windows:** open PowerShell and run:
```powershell
ssh root@YOUR_SERVER_IP
```
**Linux/macOS:** open a terminal and run:
```bash
ssh root@YOUR_SERVER_IP
```

> Enter the password when asked. If you set up an SSH key, even better (no password).

4. First thing — update the system:
```bash
apt update && apt upgrade -y
```

---

## 2) Install PHP

```bash
apt install -y php-cli php-fpm php-sqlite3 php-mbstring php-fileinfo
```

Verify:
```bash
php -v
# PHP 8.3.x (cli) ...   ← 8.0+ is fine
php -m | grep -E 'sqlite3|mbstring|fileinfo'   # all three must be listed
```

> If you chose **Apache** with `mod_php` instead of php-fpm, also install `libapache2-mod-php`.

---

## 3) Install a web server

### Option A — Apache (simpler)

```bash
apt install -y apache2
systemctl enable --now apache2
```

### Option B — nginx (faster, modern)

```bash
apt install -y nginx
systemctl enable --now nginx
```

---

## 4) Upload the code

### From your PC

```bash
# Option 1: git (easiest to update later)
cd /var/www
git clone https://github.com/Amirhossein41148/Harmonia.git
cd Harmonia

# Option 2: upload from your computer (replace with your actual paths)
#   Windows:  scp harmonia.zip root@YOUR_SERVER_IP:/var/www/
#   Then on server:  cd /var/www && unzip harmonia.zip && mv Harmonia-main Harmonia
```

> If you uploaded a ZIP, extract it and rename the folder to `Harmonia`:
> ```bash
> cd /var/www && unzip harmonia.zip
> # the extracted folder may be named "Harmonia-main" or similar — rename it:
> mv Harmonia-main Harmonia 2>/dev/null || mv harmonia-v3-test Harmonia 2>/dev/null || true
> ls /var/www/Harmonia
> ```

### Check what you have

```bash
ls -la /var/www/Harmonia
# index.php  router.php  manifest.json  sw.js  assets/  start.sh ...
```

---

## 5a) Configure Apache

1. Create a virtual host config:

```bash
nano /etc/apache2/sites-available/harmonia.conf
```

2. Paste this (replace `music.example.com` with your domain, or use your server IP):

```apache
<VirtualHost *:80>
    ServerName music.example.com
    DocumentRoot /var/www/Harmonia

    <Directory /var/www/Harmonia>
        Options -Indexes
        AllowOverride All
        Require all granted
    </Directory>

    # Block direct access to database files
    <FilesMatch "\.(db|sqlite|sqlite3)$">
        Require all denied
    </FilesMatch>

    ErrorLog ${APACHE_LOG_DIR}/harmonia-error.log
    CustomLog ${APACHE_LOG_DIR}/harmonia-access.log combined
</VirtualHost>
```

3. Enable it and reload:

```bash
a2enmod rewrite
a2dissite 000-default
a2ensite harmonia
systemctl reload apache2
```

4. Done! Open `http://YOUR_SERVER_IP` or `http://music.example.com` in your browser. 🎉

> The included `.htaccess` (from the repo) already blocks `data/` and `.db` —
> `AllowOverride All` makes Apache respect it.

---

## 5b) Configure nginx

1. Create a server block:

```bash
nano /etc/nginx/sites-available/harmonia
```

2. Paste this (replace `music.example.com`):

```nginx
server {
    listen 80;
    server_name music.example.com;   # or use YOUR_SERVER_IP

    root /var/www/Harmonia;
    index index.php;

    # Block direct access to database files
    location ~ \.(db|sqlite|sqlite3)$ { deny all; }
    # Block the data/ fallback folder
    location ^~ /data/ { deny all; }

    # Security headers
    add_header X-Content-Type-Options nosniff;
    add_header X-Frame-Options SAMEORIGIN;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;   # check: ls /run/php/
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }

    # Don't log the audio streaming endpoints (they're chatty)
    location ~ ^/index\.php\?action=(stream|stream_file|cover) {
        access_log off;
    }
}
```

3. Enable and reload:

```bash
ln -s /etc/nginx/sites-available/harmonia /etc/nginx/sites-enabled/
rm -f /etc/nginx/sites-enabled/default
nginx -t          # must say "syntax is ok"
systemctl reload nginx
```

4. Done! Open `http://YOUR_SERVER_IP` or `http://music.example.com`. 🎉

> ⚠️ Make sure the `fastcgi_pass` socket path matches your PHP version:
> `ls /run/php/` and use the `.sock` file you see (e.g. `php8.3-fpm.sock`).

---

## 6) File permissions

```bash
# Apache (www-data) or nginx (www-data too on Debian/Ubuntu)
chown -R www-data:www-data /var/www/Harmonia
chmod -R 755 /var/www/Harmonia

# The app creates .harmonia-data/ one level above the webroot — make sure it can:
mkdir -p /var/www/.harmonia-data
chown www-data:www-data /var/www/.harmonia-data
```

> If the app can't create `.harmonia-data/`, it falls back to `data/` inside the webroot
> (still protected by nginx/Apache rules + `.htaccess`). Check after first run:
> ```bash
> ls -la /var/www/Harmonia/data/   # if it exists, the fallback is in use
> ```

---

## 7) HTTPS with Let's Encrypt (free)

```bash
apt install -y certbot
```

### If you used Apache:

```bash
apt install -y python3-certbot-apache
certbot --apache -d music.example.com
```

### If you used nginx:

```bash
apt install -y python3-certbot-nginx
certbot --nginx -d music.example.com
```

Follow the prompts (enter your email, agree to terms). Certbot automatically:
- gets a free SSL certificate
- configures HTTPS + auto-redirect from HTTP
- sets up auto-renewal

**Verify auto-renewal:**
```bash
certbot renew --dry-run
```

> 🔐 Now your music player runs on **https://music.example.com** — and PWA
> ("Add to Home Screen" on your phone) **requires HTTPS**, so this unlocks install-as-app too.

---

## 8) Run it 24/7 (systemd)

With Apache/nginx + php-fpm, the server **already runs 24/7** — nothing more needed.
This section is only if you prefer the **built-in PHP server** on a VPS
(not recommended for production, but fine for a personal box).

```bash
cat > /etc/systemd/system/harmonia.service <<'EOF'
[Unit]
Description=Harmonia Music Player
After=network.target

[Service]
User=www-data
WorkingDirectory=/var/www/Harmonia
ExecStart=/usr/bin/php -S 0.0.0.0:8080 router.php
Restart=always

[Install]
WantedBy=multi-user.target
EOF

systemctl daemon-reload
systemctl enable --now harmonia
systemctl status harmonia     # should say "active (running)"
```

Then open `http://YOUR_SERVER_IP:8080`.

---

## 9) Security checklist

- [x] **Database is not downloadable** — `router.php` + nginx/Apache rules + `.htaccess` all block `.db`
- [x] **No directory listing** — `Options -Indexes` (Apache) / nginx doesn't list by default
- [x] **Prepared statements** — the app uses them everywhere (SQL injection safe)
- [x] **XSS escaping** — all dynamic output is HTML-escaped
- [x] **Audio-only streaming** — `stream_file`/`cover` only serve whitelisted audio files → 403 otherwise
- [x] **Cover MIME whitelist** — embedded art is only served as `image/jpeg`, `image/png` or `image/webp`
- [ ] **Authentication in front of the app** — Harmonia itself has no login; on any public VPS put HTTP Basic Auth (or an authenticated reverse proxy/VPN) in front of it. LAN/localhost use only otherwise
- [ ] **`ALLOWED_ROOT` restricted** — set it to your music folder only; the empty default allows the whole filesystem the PHP user can read
- [ ] **HTTPS enabled** (section 7) — do it!
- [ ] **Firewall** — only open the ports you need:
  ```bash
  apt install -y ufw
  ufw allow 22/tcp        # SSH
  ufw allow 80/tcp        # HTTP
  ufw allow 443/tcp       # HTTPS
  ufw enable
  ```
- [ ] **Keep it updated**:
  ```bash
  apt update && apt upgrade -y
  ```

---

## 10) Troubleshooting

| Problem | Fix |
|---|---|
| Blank page / 500 error | Check PHP: `php -l /var/www/Harmonia/index.php`. Check logs: `tail -f /var/log/nginx/error.log` or `/var/log/apache2/harmonia-error.log` |
| nginx `502 Bad Gateway` | php-fpm socket mismatch — fix `fastcgi_pass` in the config (see section 5b) |
| `403 Forbidden` | Wrong permissions: `chown -R www-data:www-data /var/www/Harmonia` |
| `404` on the home page | nginx `try_files` line missing — add it (section 5b) |
| Scan/play works but seek is jumpy | You're on an old version — HTTP Range needs v2.3.0+ |
| Persian tags look broken | Install `php-mbstring` and `php-fileinfo` |
| "Add to Home Screen" missing on phone | Must be **HTTPS** (or localhost) — run certbot (section 7) |
| Port 8080 busy | `ss -tlnp | grep 8080` → change the port in the systemd unit |
| Huge library scans slowly | The app scans with transactions — first scan of a very large library is expected to take a moment; subsequent scans are incremental |

---

## Quick reference (all commands)

```bash
# Ubuntu/Debian one-liner (Apache route):
apt update && apt upgrade -y
apt install -y apache2 php-cli php-fpm php-sqlite3 php-mbstring php-fileinfo libapache2-mod-php certbot python3-certbot-apache
cd /var/www && git clone https://github.com/Amirhossein41148/Harmonia.git
# ... create vhost as in section 5a, then:
a2enmod rewrite && a2ensite harmonia && systemctl reload apache2
chown -R www-data:www-data /var/www/Harmonia
certbot --apache -d music.example.com
```

---

Made with ❤️ by [Premedo](https://github.com/Amirhossein41148) — [Harmonia](https://github.com/Amirhossein41148/Harmonia)
