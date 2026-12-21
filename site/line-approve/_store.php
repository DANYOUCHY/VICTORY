<?php
declare(strict_types=1);
if (!defined('LINE_APPROVE')) {
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    http_response_code(404);
    exit;
}

function require_outside(string $path, string $root): string {
    $real = realpath($path);
    $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if ($real === false || str_starts_with($real . DIRECTORY_SEPARATOR, $prefix)) {
        throw new RuntimeException();
    }
    return $real;
}

function ensure_parent(string $path, string $root): string {
    if (is_dir($path)) {
        return require_outside($path, $root);
    }
    if (is_link($path) || dirname($path) === $path || in_array(basename($path), ['.', '..'], true)) {
        throw new RuntimeException();
    }
    ensure_parent(dirname($path), $root);
    if (!@mkdir($path, 0700) && !is_dir($path)) {
        throw new RuntimeException();
    }
    return require_outside($path, $root);
}

function store_dir(): string {
    $doc = $_SERVER['DOCUMENT_ROOT'] ?? '';
    if ($doc === '' || !is_dir($doc)) {
        throw new RuntimeException();
    }
    $root = realpath($doc);
    $comments = getenv('VICTORY_COMMENTS_STORE')
        ?: ($_SERVER['VICTORY_COMMENTS_STORE'] ?? '')
        ?: ($_SERVER['REDIRECT_VICTORY_COMMENTS_STORE'] ?? '');
    $parent = $comments !== '' ? dirname($comments) : dirname($doc, 3) . '/victory';
    $dir = ensure_parent($parent, $root) . '/line-approve';
    if (is_link($dir)) {
        throw new RuntimeException();
    }
    $dir = ensure_parent($dir, $root);
    $deny = $dir . '/.htaccess';
    if (@file_get_contents($deny) !== "Require all denied\n") {
        atomic_write($deny, "Require all denied\n");
    }
    return $dir;
}

function atomic_write(string $path, string $data): void {
    $tmp = $path . '.' . bin2hex(random_bytes(12)) . '.tmp';
    try {
        if (file_put_contents($tmp, $data) !== strlen($data) || !rename($tmp, $path)) {
            throw new RuntimeException();
        }
    } finally {
        if (is_file($tmp)) {
            @unlink($tmp);
        }
    }
}

// A stable lock survives atomic replacement of both data files.
function locked(string $dir, callable $operation): mixed {
    $lock = fopen($dir . '/.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        throw new RuntimeException();
    }
    try {
        return $operation();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function load_tokens(string $dir): array {
    $path = $dir . '/tokens.json';
    if (!file_exists($path)) {
        return [];
    }
    $data = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
    if (!is_object($data)) {
        throw new RuntimeException();
    }
    $cutoff = time() - 90 * 86400;
    $tokens = [];
    foreach ($data as $h => $row) {
        $created = strtotime($row->created ?? '');
        if ($created === false) {
            throw new RuntimeException();
        }
        if ($created >= $cutoff) {
            $tokens[$h] = (array)$row;
        }
    }
    return $tokens;
}

function save_tokens(string $dir, array $tokens): void {
    $json = json_encode((object)$tokens, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    atomic_write($dir . '/tokens.json', $json);
}

function check_key(string $dir): void {
    $key = $_POST['key'] ?? '';
    $path = $dir . '/key.hash';
    $hash = locked($dir, function () use ($key, $path) {
        if (file_exists($path)) {
            $stored = file_get_contents($path);
            if (!$stored) {
                throw new RuntimeException();
            }
            return $stored;
        }
        if (!is_string($key) || !preg_match('/\A.{40,}\z/us', $key) || str_contains($key, "\0")) {
            api_error(400);
        }
        atomic_write($path, password_hash($key, PASSWORD_DEFAULT));
        return null;
    });
    if ($hash !== null && (!is_string($key) || str_contains($key, "\0") || !password_verify($key, $hash))) {
        api_error(403);
    }
}
