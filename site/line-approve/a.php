<?php
declare(strict_types=1);
define('LINE_APPROVE', true);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jerusalem');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
require __DIR__ . '/_store.php';

function api_error(int $code): never {
    http_response_code($code);
    echo '{"ok":false}';
    exit;
}

function valid_hash(mixed $h): bool {
    return is_string($h) && preg_match('/\A[a-f0-9]{64}\z/', $h);
}

function api_register(string $dir, string $h, string $label): array {
    $tokens = load_tokens($dir);
    if (!isset($tokens[$h])) {
        if (count($tokens) >= 3000) {
            api_error(507);
        }
        $tokens[$h] = ['label' => $label, 'created' => date('c'), 'approved_at' => null];
        save_tokens($dir, $tokens);
    }
    return ['ok' => true];
}

function api_status(string $dir, array $hashes): array {
    $tokens = load_tokens($dir);
    $approved = [];
    foreach ($hashes as $h) {
        $approved[$h] = $tokens[$h]['approved_at'] ?? null;
    }
    return ['ok' => true, 'approved' => (object)$approved];
}

function api_request(string $dir): array {
    $action = $_POST['action'];
    $h = $_POST['h'] ?? '';
    if ($action === 'register') {
        $label = $_POST['label'] ?? '';
        if (!valid_hash($h) || !is_string($label) || !preg_match('/\A.{0,200}\z/us', $label)) {
            api_error(400);
        }
        check_key($dir);
        return locked($dir, fn() => api_register($dir, $h, $label));
    }
    if ($action !== 'status' || !is_string($h)) {
        api_error(400);
    }
    $hashes = explode(',', $h, 201);
    if (count($hashes) > 200 || count(array_filter($hashes, 'valid_hash')) !== count($hashes)) {
        api_error(400);
    }
    check_key($dir);
    return locked($dir, fn() => api_status($dir, $hashes));
}

function escape_html(string $text): string {
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function page(string $title, string $body = ''): never {
    header('Content-Type: text/html; charset=utf-8');
    $title = escape_html($title);
    echo <<<HTML
<!doctype html>
<html lang="he" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>$title</title>
<style>
body{margin:0;background:#111;color:#eee;font:1.35rem/1.65 Arial,sans-serif;text-align:center}
main{max-width:32rem;margin:12vh auto;padding:1rem;overflow-wrap:anywhere}
h1{font-size:1.6em;line-height:1.3}
button{font:inherit;font-weight:bold;border:0;border-radius:.5rem;padding:.8rem 1.6rem;
       background:#167343;color:white;cursor:pointer}
</style>
</head>
<body><main><h1>$title</h1>$body</main></body>
</html>
HTML;
    exit;
}

function approval_form(string $token): never {
    $t = escape_html($token);
    page('אישור התגובה', <<<HTML
<form id="approve" method="post" action="a.php">
<input type="hidden" name="t" value="$t">
<button type="submit">לאישור התגובה</button>
</form>
<script>document.getElementById('approve').submit()</script>
HTML);
}

function show_approved(array $row): never {
    if (($_GET['done'] ?? '') === '1') {
        $label = $row['label'] !== '' ? '<p>' . escape_html($row['label']) . '</p>' : '';
        page('✓ התגובה אושרה', $label .
            '<p>מאזינים ישמעו אותה בקו אחרי הבדיקה היומית הבאה (כל יום ב־08:00).</p>');
    }
    $at = new DateTimeImmutable($row['approved_at']);
    $local = $at->setTimezone(new DateTimeZone('Asia/Jerusalem'));
    page('התגובה כבר אושרה', '<p>' . escape_html($local->format('d.m.Y בשעה H:i')) . '</p>');
}

function lookup(string $dir, string $hash, bool $approve): ?array {
    $tokens = load_tokens($dir);
    if (!isset($tokens[$hash])) {
        return null;
    }
    if ($approve && $tokens[$hash]['approved_at'] === null) {
        $tokens[$hash]['approved_at'] = date('c');
        save_tokens($dir, $tokens);
    }
    return $tokens[$hash];
}

function click(bool $post): never {
    $token = $post ? ($_POST['t'] ?? '') : ($_GET['t'] ?? '');
    if (!is_string($token) || !preg_match('/\A[A-Za-z0-9_-]{32,64}\z/', $token)) {
        page('הקישור לא תקין');
    }
    $dir = store_dir();
    $row = locked($dir, fn() => lookup($dir, hash('sha256', $token), $post));
    if ($row === null) {
        page('הקישור לא תקין, או שעבר הרבה זמן מאז שנשלח');
    }
    if ($post) {
        header('Location: ?t=' . $token . '&done=1', true, 303);
        exit;
    }
    if ($row['approved_at'] !== null) {
        show_approved($row);
    }
    approval_form($token);
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}
$api = $method === 'POST' && isset($_POST['action']);
try {
    if ($api) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(api_request(store_dir()), JSON_THROW_ON_ERROR);
    } else {
        click($method === 'POST');
    }
} catch (Throwable $error) {
    if ($api) {
        api_error(500);
    }
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'שגיאת אחסון';
}
