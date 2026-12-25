#!/data/data/com.termux/files/usr/bin/bash
# ============================================================
#  Harmonia v3.1.1 - Android (Termux) setup & start
#  Installs PHP (if needed) and runs the player.
#  No root required. Run with:  bash setup-termux.sh
# ============================================================
set -e
cd "$(dirname "$0")"

echo
echo "  ================================================"
echo "   Harmonia v3.1.1 - Android (Termux)"
echo "  ================================================"
echo

# --- Update package lists (fail-safe: continue if offline) ---
echo "  [1/3] Updating Termux packages..."
pkg update -y || true

# --- Install PHP if missing ---
if ! command -v php >/dev/null 2>&1; then
    echo "  [2/3] Installing PHP..."
    pkg install -y php
else
    echo "  [2/3] PHP already installed: $(php -v 2>/dev/null | head -1)"
fi

# Termux bundles sqlite3/mbstring/fileinfo inside the php package — verify they exist
missing=""
for ext in sqlite3 mbstring fileinfo; do
    php -m 2>/dev/null | grep -qi "^${ext}$" || missing="$missing $ext"
done
if [ -n "$missing" ]; then
    echo
    echo "  [ERROR] PHP is missing required extension(s):$missing"
    echo "  Try: pkg update && pkg upgrade php"
    echo
    exit 1
fi

# --- Install termux-tools for network tools & browser opener (if needed) ---
if ! command -v termux-open-url >/dev/null 2>&1 || ! command -v ip >/dev/null 2>&1; then
    echo "  [2/3] Installing termux-tools..."
    pkg install -y termux-tools || true
fi

# --- Detect LAN IP (tries several methods) ---
get_ip() {
    local ip
    # 1) hostname -I (some Android builds)
    ip=$(hostname -I 2>/dev/null | awk '{print $1}')
    [ -n "$ip" ] && [ "$ip" != "127.0.0.1" ] && { echo "$ip"; return; }
    # 2) ip route get (Termux: pkg install iproute2 if missing)
    ip=$(ip -4 route get 1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1); exit}}')
    [ -n "$ip" ] && [ "$ip" != "127.0.0.1" ] && { echo "$ip"; return; }
    # 3) ifconfig (Termux net-tools)
    ip=$(ifconfig 2>/dev/null | awk '/inet / {gsub("addr:","",$2); if($2!="127.0.0.1" && $2!~/^127\./){print $2; exit}}')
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

echo "  [3/3] Starting server..."
echo
echo "  ================================================"
echo "   Harmonia is running!"
echo "   ------------------------------------------------"
echo "   On this phone  :  http://127.0.0.1:${PORT}"
if [ "$IP" != "127.0.0.1" ]; then
    echo "   From browser   :  http://${IP}:${PORT}   (same Wi-Fi)"
fi
echo "   ------------------------------------------------"
echo "   Add to Home Screen to install as an app (PWA)."
if [ ! -r /sdcard ] && [ ! -r /storage/emulated/0 ]; then
    echo "   Tip: Run 'termux-setup-storage' once to access phone Music."
fi
echo "   Press Ctrl+C to stop."
echo "  ================================================"
echo

# --- Open in Android browser if termux-open-url is available ---
if [ "${HARMONIA_NO_BROWSER:-0}" != "1" ] && command -v termux-open-url >/dev/null 2>&1; then
    (sleep 1 && termux-open-url "http://127.0.0.1:${PORT}") &
fi

exec php -S 0.0.0.0:"$PORT" router.php
