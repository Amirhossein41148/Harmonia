#!/data/data/com.termux/files/usr/bin/bash
# ============================================================
#  Harmonia v3.0.0-beta.1 - Android (Termux) setup & start
#  Installs PHP (if needed) and runs the player.
#  No root required. Run with:  bash setup-termux.sh
# ============================================================
set -e
cd "$(dirname "$0")"

echo
echo "  ================================================"
echo "   Harmonia v3.0.0-beta.1 - Android (Termux)"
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
    ip=$(ifconfig 2>/dev/null | awk '/inet / && $2!="127.0.0.1"{print $2; exit}')
    [ -n "$ip" ] && { echo "$ip"; return; }
    echo "127.0.0.1"
}

IP=$(get_ip)

echo "  [3/3] Starting server..."
echo
echo "  ================================================"
echo "   Harmonia is running!"
echo "   ------------------------------------------------"
echo "   On this phone  :  http://127.0.0.1:8080"
if [ "$IP" != "127.0.0.1" ]; then
    echo "   From browser  :  http://${IP}:8080   (same Wi-Fi)"
fi
echo "   ------------------------------------------------"
echo "   Add to Home Screen to install as an app (PWA)."
echo "   Press Ctrl+C to stop."
echo "  ================================================"
echo

exec php -S 0.0.0.0:8080 router.php
