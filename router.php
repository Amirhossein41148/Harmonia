<?php
// ====================== Harmonia v3.0.0-beta.1 — Dev-server router ======================
// Use with PHP's built-in server:
//   php -S localhost:8080 router.php
// Blocks direct download of the database (.db) and the data/ folder,
// then lets the built-in server serve everything else normally.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/';
$name = basename($path);
if (preg_match('#^/data(/|$)#', $path)
    || str_ends_with(strtolower($name), '.db')
    || $name === '.htaccess'
    || $name === 'router.php') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Forbidden');
}
return false;
