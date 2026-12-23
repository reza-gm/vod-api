<?php
// Loaded by every page: settings, the rest of src/, and small helpers.

const PUBLIC_DIR = __DIR__ . '/../public';

require __DIR__ . '/storage.php';
require __DIR__ . '/page.php';
require __DIR__ . '/llm.php';
require __DIR__ . '/library.php';
require __DIR__ . '/artwork.php';

function config(string $key): mixed
{
    static $cfg;
    $cfg ??= require __DIR__ . '/../config.php';
    return $cfg[$key] ?? null;
}

function h(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES);
}

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Ask for a password if admin_password is set in secret.php.
function require_admin(): void
{
    $password = config('admin_password');
    if ($password === '' || hash_equals($password, $_SERVER['PHP_AUTH_PW'] ?? '')) return;
    header('WWW-Authenticate: Basic realm="Movie API"');
    http_response_code(401);
    exit('Password required.');
}
