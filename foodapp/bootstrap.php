<?php
declare(strict_types=1);

$CFG = require __DIR__ . '/config.php';
date_default_timezone_set($CFG['timezone']);
ini_set('display_errors', '0');
@mkdir(__DIR__ . '/logs', 0750, true);
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/logs/php-error.log');

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
if (PHP_SAPI !== 'cli') {
    session_start();
    // Session expiring
    $nowTs = time();
    if (isset($_SESSION['born']) &&
        ($nowTs - (int)($_SESSION['last'] ?? 0) > 10800 || $nowTs - (int)$_SESSION['born'] > 604800)) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    if (!isset($_SESSION['born'])) $_SESSION['born'] = $nowTs;
    $_SESSION['last'] = $nowTs;
}

/* ======(Helpers)====== */
function cfg(string $k) { global $CFG; return $CFG[$k]; }
function esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function utc_now(?int $ts = null): string { return gmdate('Y-m-d H:i:s', $ts ?? time()); }
function redirect(string $to): void { header('Location: ' . $to); exit; }

/* ======(Rate Limit)====== */
/* Replace REMOTE_ADDR with HTTP_CF_CONNECTING_IP in Cloudeflare */
function client_ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45); }
function rate_blocked(string $key, int $max, int $windowSec): bool {
    $st = db()->prepare('SELECT COUNT(*) FROM rate_limits WHERE k = ? AND hit_at > ?');
    $st->execute([substr($key, 0, 120), time() - $windowSec]);
    return (int)$st->fetchColumn() >= $max;
}
function rate_hit(string $key): void {
    db()->prepare('INSERT INTO rate_limits (k, hit_at) VALUES (?, ?)')->execute([substr($key, 0, 120), time()]);
    if (random_int(1, 100) === 1) {   // Earasing sometimes
        db()->prepare('DELETE FROM rate_limits WHERE hit_at < ?')->execute([time() - 86400]);
    }
}

function normalize_digits(string $s): string {
    return strtr($s, [
        '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
    ]);
}

function db(): PDO {
    static $pdo = null;
    if (!$pdo) {
        $pdo = new PDO(
            'mysql:host=' . cfg('db_host') . ';dbname=' . cfg('db_name') . ';charset=utf8mb4',
            cfg('db_user'), cfg('db_pass'),
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
    }
    return $pdo;
}

/* ======(CSRF)====== */
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}
function csrf_check(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('درخواست نامعتبر (CSRF). صفحه رو رفرش کن.');
    }
}

/* ======( Encryption of Samad password (AES-256-GCM) )====== */
/* Each record has a separate salt, and its unique key is derived from a master key (which is not stored in the database) using HKDF */
function master_key(): string {
    $k = base64_decode(cfg('enc_key'), true);
    if ($k === false || strlen($k) !== 32) throw new RuntimeException('enc_key invalid');
    return $k;
}
function enc_secret(string $plain): string {
    $salt = random_bytes(16);
    $iv   = random_bytes(12);
    $key  = hash_hkdf('sha256', master_key(), 32, 'samad-pass', $salt);
    $ct   = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($salt . $iv . $tag . $ct);
}
function dec_secret(string $blob): ?string {
    $raw = base64_decode($blob, true);
    if ($raw === false || strlen($raw) < 45) return null;
    $salt = substr($raw, 0, 16);
    $iv   = substr($raw, 16, 12);
    $tag  = substr($raw, 28, 16);
    $ct   = substr($raw, 44);
    $key  = hash_hkdf('sha256', master_key(), 32, 'samad-pass', $salt);
    $p    = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $p === false ? null : $p;
}

/* ======(Authentication)====== */
function current_user(): ?array {
    static $u = false;
    if ($u !== false) return $u;
    if (empty($_SESSION['uid'])) return $u = null;
    $st = db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$_SESSION['uid']]);
    return $u = ($st->fetch() ?: null);
}
function require_login(): array {
    $u = current_user();
    if (!$u) redirect('login.php');
    return $u;
}

/* ======(Subscription)====== */
/* The subscription is active if sub_start + sub_days is in the future */
function sub_expires_at(array $u): int {
    return strtotime($u['sub_start'] . ' UTC') + cfg('sub_days') * 86400;
}
function sub_active(array $u): bool { return sub_expires_at($u) > time(); }
function sub_days_left(array $u): int {
    return max(0, (int)ceil((sub_expires_at($u) - time()) / 86400));
}
/* Renewal: If the subscription is still active, it continues from the end of the current term; otherwise, it starts from now */
/* Once the payment gateway is connected, call this function with method='gateway' only after the payment has been confirmed. */
function renew_subscription(int $uid, string $method = 'free', int $amount = 0, ?string $ref = null): void {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT sub_start FROM users WHERE id = ? FOR UPDATE');
        $st->execute([$uid]);
        $row = $st->fetch();
        $exp  = strtotime($row['sub_start'] . ' UTC') + cfg('sub_days') * 86400;
        $base = max($exp, time());
        $pdo->prepare('UPDATE users SET sub_start = ? WHERE id = ?')->execute([utc_now($base), $uid]);
        $pdo->prepare('INSERT INTO payments (user_id, amount, method, status, ref, created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$uid, $amount, $method, 'paid', $ref, utc_now()]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/* ======(Foods and Priorities)====== */
function user_food_order(int $uid): array {
    $st = db()->prepare(
        'SELECT f.id, f.name FROM foods f
         LEFT JOIN user_priorities p ON p.food_id = f.id AND p.user_id = ?
         ORDER BY (p.priority IS NULL), p.priority, f.id'
    );
    $st->execute([$uid]);
    return $st->fetchAll();
}
function save_priorities(int $uid, array $orderIds): bool {
    $all = db()->query('SELECT id FROM foods')->fetchAll(PDO::FETCH_COLUMN);
    $orderIds = array_values(array_unique(array_map('intval', $orderIds)));
    $a = array_map('intval', $all); sort($a);
    $b = $orderIds; sort($b);
    if ($a !== $b) return false;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM user_priorities WHERE user_id = ?')->execute([$uid]);
        $ins = $pdo->prepare('INSERT INTO user_priorities (user_id, food_id, priority) VALUES (?,?,?)');
        foreach ($orderIds as $i => $fid) $ins->execute([$uid, $fid, $i + 1]);
        $pdo->prepare('UPDATE users SET priorities_updated_at = ? WHERE id = ?')->execute([utc_now(), $uid]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return true;
}

/* ======(Layout)====== */
function page_top(string $title, ?array $u = null, bool $fullBleed = false): void {
    $currentFile = basename($_SERVER['PHP_SELF'] ?? '');
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . esc($title) . ' | رزرو غذای سورن</title>'
       . '<link rel="icon" href="assets/img/logo.ico">'
       . '<link rel="preconnect" href="https://cdn.jsdelivr.net">'
       . '<link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/rastikerdar/vazirmatn@v33.003/Vazirmatn-font-face.css">'
       . '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">'
       . '<link rel="stylesheet" href="assets/css/app.css">'
       . '</head><body>';

    if ($u) {
        echo '<header class="top-header"><div class="nav-wrapper">'
           . '<a href="dashboard.php" class="brand-logo">'
           . '<img src="assets/img/logo.png" alt="logo" class="brand-logo-img">'
           . '<div class="brand-text">سورن | <span>سماد</span></div>'
           . '</a>'
           . '<nav class="main-nav">'
           . '<a href="dashboard.php" class="' . ($currentFile === 'dashboard.php' ? 'active' : '') . '"><i class="fa-solid fa-gauge-high"></i> داشبورد</a>'
           . '<a href="subscription.php" class="' . ($currentFile === 'subscription.php' ? 'active' : '') . '"><i class="fa-solid fa-crown"></i> اشتراک</a>'
           . '<a href="setting.php" class="' . ($currentFile === 'setting.php' ? 'active' : '') . '"><i class="fa-solid fa-gear"></i> تنظیمات</a>'
           . '</nav>'
           . '<div class="nav-actions">'
           . '<div class="user-pill"><i class="fa-solid fa-user-graduate"></i> ' . esc($u['student_number']) . '</div>'
           . '<form method="post" action="logout.php" style="margin:0">' . csrf_field()
           . '<button type="submit" class="btn-logout"><i class="fa-solid fa-right-from-bracket"></i> خروج</button>'
           . '</form>'
           . '</div>'
           . '</div></header>';
    }

    if (!$fullBleed) {
        echo '<main class="page-shell">';
    }
}

function page_bottom(bool $fullBleed = false): void {
    if (!$fullBleed) {
        echo '</main>';
    }
    echo '<div id="toast-container"></div>'
       . '<script src="assets/js/app.js"></script>'
       . '</body></html>';
}

require_once __DIR__ . '/dining.php';
require_once __DIR__ . '/reserver.php';
