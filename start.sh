#!/usr/bin/env bash
# ============================================================
#  Harmonia v3.0.0-beta.1 - Linux/macOS quick start
#  Runs the player with PHP's built-in server.
#  Requires PHP (see messages below for install commands).
# ============================================================
set -e
cd "$(dirname "$0")"

# --- Check PHP ---
if ! command -v php >/dev/null 2>&1; then
    echo
    echo "  [ERROR] PHP was not found on this system!"
    echo
    echo "  Install it first:"
    echo "    Debian/Ubuntu : sudo apt install php-cli php-sqlite3 php-mbstring php-fileinfo"
    echo "    Fedora/RHEL   : sudo dnf install php-cli php-sqlite php-mbstring php-fileinfo"
    echo "    Arch          : sudo pacman -S php php-sqlite"
    echo "    macOS         : brew install php"
    echo
    exit 1
fi

missing=""
for ext in sqlite3 mbstring fileinfo; do
    php -m 2>/dev/null | grep -qi "^${ext}$" || missing="$missing $ext"
done
if [ -n "$missing" ]; then
    echo
    echo "  [ERROR] PHP is missing required extension(s):$missing"
    echo "  Install the matching php-* packages for your OS (see messages above)."
    echo
    exit 1
fi

# --- Detect LAN IP (tries 4 methods, falls back to 127.0.0.1) ---
get_ip() {
    local ip
    # 1) hostname -I  (most Linux)
    ip=$(hostname -I 2>/dev/null | awk '{print $1}')
    [ -n "$ip" ] && [ "$ip" != "127.0.0.1" ] && { echo "$ip"; return; }
    # 2) ip route get (modern Linux + Termux)
    ip=$(ip -4 route get 1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1); exit}}')
    [ -n "$ip" ] && [ "$ip" != "127.0.0.1" ] && { echo "$ip"; return; }
    # 3) ifconfig     (macOS, older systems)
    ip=$(ifconfig 2>/dev/null | awk '/inet / && $2!="127.0.0.1" && $2!~/^127\./ {gsub("addr:","",$2); print $2; exit}')
    [ -n "$ip" ] && [ "$ip" != "127.0.0.1" ] && { echo "$ip"; return; }
    # 4) ipconfig getifaddr (macOS fallback)
    ip=$(ipconfig getifaddr en0 2>/dev/null)
    [ -n "$ip" ] && [ "$ip" != "127.0.0.1" ] && { echo "$ip"; return; }
    ip=$(ipconfig getifaddr en1 2>/dev/null)
    [ -n "$ip" ] && [ "$ip" != "127.0.0.1" ] && { echo "$ip"; return; }
    echo "127.0.0.1"
}

IP=$(get_ip)

# --- Choose available port (try 8080, fall back to 8081) ---
check_port_free() {
    php -r '$s = @fsockopen("127.0.0.1", (int)$argv[1], $errno, $errstr, 0.5); if ($s) { fclose($s); exit(1); } exit(0);' "$1" 2>/dev/null
}

PORT=8080
if ! check_port_free "$PORT"; then
    echo "  Port 8080 is in use, trying port 8081..."
    PORT=8081
    if ! check_port_free "$PORT"; then
        echo "  [ERROR] Neither port 8080 nor 8081 is available."
        exit 1
    fi
fi

echo
echo "  ================================================"
echo "   Harmonia v3.0.0-beta.1 - Music Player"
echo "   ------------------------------------------------"
echo "   On this PC   :  http://127.0.0.1:${PORT}"
if [ "$IP" != "127.0.0.1" ]; then
    echo "   From phone   :  http://${IP}:${PORT}   (same Wi-Fi)"
fi
echo "   ------------------------------------------------"
echo "   Press Ctrl+C to stop the server."
echo "  ================================================"
echo

# --- Open in default browser (Linux: xdg-open, macOS: open) ---
if [ "${HARMONIA_NO_BROWSER:-0}" != "1" ]; then
    (
        sleep 1
        if command -v xdg-open >/dev/null 2>&1; then
            xdg-open "http://127.0.0.1:${PORT}" >/dev/null 2>&1
        elif command -v open >/dev/null 2>&1; then
            open "http://127.0.0.1:${PORT}" >/dev/null 2>&1
        fi
    ) &
fi

exec php -S 0.0.0.0:"$PORT" router.php
