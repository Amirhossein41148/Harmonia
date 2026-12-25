<?php
// ====================== Harmonia v3.1.1 — Dev-server router ======================
// Use with PHP's built-in server:
//   php -S localhost:8080 router.php
// Blocks direct download of databases, private folders, dotfiles, and scripts,
// then lets the built-in server serve everything else normally.
$rawPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$path = str_replace('\\', '/', rawurldecode($rawPath));
$lowerPath = strtolower($path);
$name = strtolower(basename($path));
if (str_contains($path, "\0")
    || preg_match('#/(?:data|\.harmonia-data|\.git)(/|$)#i', $lowerPath)
    || preg_match('/\.(?:db|db-wal|db-shm|db-journal|sqlite|sqlite3)$/', $name)
    || in_array($name, ['.htaccess', '.env', 'router.php', 'start.sh', 'start.bat', 'setup-termux.sh'], true)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Forbidden');
}
return false;
