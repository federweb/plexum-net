<?php
/**
 * 2FA Vault API — personal authenticator stored on the NodePulse node.
 *
 * - Only for sessions authenticated through auth_gate ($_SESSION['gate_auth']).
 * - Every mutating call (and export) needs the X-CSRF-Token header issued by vault.php.
 * - Secrets are encrypted at rest (AES-256-GCM, per-account key derived with
 *   HKDF from a local master secret) and never leave the server, except via
 *   the explicit `export` action. Codes are computed here (RFC 4226 / 6238),
 *   so the browser needs no WebCrypto and works on plain-HTTP LAN origins.
 * - Accepts otpauth://totp|hotp URIs and Google Authenticator export QR codes
 *   (otpauth-migration://offline?data=...).
 *
 * Data lives OUTSIDE the webroot in ~/.nodepulse/2fa/.
 */

if (PHP_OS_FAMILY !== 'Windows') {
    $tfaHome = getenv('HOME') ?: '/data/data/com.termux/files/home';
} else {
    $tfaHome = str_replace('\\', '/', (getenv('HOME') ?: getenv('USERPROFILE') ?: dirname(__DIR__)));
}
define('TFA_DIR',         $tfaHome . '/.nodepulse/2fa');
define('TFA_STORE',       TFA_DIR . '/accounts.json');
define('TFA_SECRET_FILE', TFA_DIR . '/.secret');
define('TFA_MAX_ACCOUNTS', 500);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

/* ======================================================================
 * Helpers
 * ==================================================================== */

final class ApiError extends Exception {
    public int $status;
    public function __construct(string $msg, int $status = 400) {
        parent::__construct($msg);
        $this->status = $status;
    }
}

function out(array $data): never {
    echo json_encode(['success' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $msg, int $status = 400): never {
    http_response_code($status);
    echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function ensure_dir(string $dir): void {
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new ApiError('Storage unavailable', 500);
    }
}

function now_iso(): string {
    return gmdate('Y-m-d\TH:i:s\Z');
}

/** Trim, drop control chars, cap length. */
function clean_text($v, int $max = 100): string {
    $s = is_string($v) ? $v : '';
    $s = preg_replace('/[\x00-\x1F\x7F]/u', '', $s) ?? '';
    $s = trim($s);
    return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
}

function valid_id($id): string {
    if (!is_string($id) || !preg_match('/^[a-f0-9]{16}$/', $id)) throw new ApiError('Invalid account ID');
    return $id;
}

/* ======================================================================
 * Base32 (RFC 4648)
 * ==================================================================== */

const B32_ALPHA = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function b32_normalize(string $s): string {
    return strtoupper(preg_replace('/[\s\-=]+/', '', $s) ?? '');
}

function b32_decode(string $s): string {
    $s = b32_normalize($s);
    if ($s === '' || !preg_match('/^[A-Z2-7]+$/', $s)) throw new ApiError('Secret key is not valid Base32');
    $bits = '';
    foreach (str_split($s) as $c) {
        $bits .= str_pad(decbin(strpos(B32_ALPHA, $c)), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) $out .= chr(bindec($byte));
    }
    return $out;
}

function b32_encode(string $raw): string {
    $bits = '';
    foreach (str_split($raw) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= B32_ALPHA[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
    }
    return $out;
}

/* ======================================================================
 * OTP (RFC 4226 HOTP / RFC 6238 TOTP)
 * ==================================================================== */

function hotp(string $key, int $counter, string $algo, int $digits): string {
    $mac = hash_hmac(strtolower($algo), pack('J', $counter), $key, true);
    $o   = ord($mac[strlen($mac) - 1]) & 0x0f;
    $n   = ((ord($mac[$o]) & 0x7f) << 24) | (ord($mac[$o + 1]) << 16) | (ord($mac[$o + 2]) << 8) | ord($mac[$o + 3]);
    return str_pad((string)($n % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
}

/* ======================================================================
 * Crypto — at-rest encryption of secrets
 * ==================================================================== */

final class Vault {
    private static ?string $master = null;

    private static function master(): string {
        if (self::$master !== null) return self::$master;
        ensure_dir(TFA_DIR);
        $fp = fopen(TFA_SECRET_FILE, 'c+');
        if (!$fp) throw new ApiError('Storage unavailable', 500);
        flock($fp, LOCK_EX);
        $hex = trim((string)stream_get_contents($fp));
        if (!preg_match('/^[a-f0-9]{64}$/', $hex)) {
            $hex = bin2hex(random_bytes(32));
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, $hex);
            fflush($fp);
        }
        flock($fp, LOCK_UN);
        fclose($fp);
        @chmod(TFA_SECRET_FILE, 0600);
        return self::$master = hex2bin($hex);
    }

    private static function key(string $id): string {
        return hash_hkdf('sha256', self::master(), 32, '2fa/account/v1', $id);
    }

    public static function seal(string $plain, string $id): string {
        $iv  = random_bytes(12);
        $tag = '';
        $ct  = openssl_encrypt($plain, 'aes-256-gcm', self::key($id), OPENSSL_RAW_DATA, $iv, $tag, $id . '|secret', 16);
        if ($ct === false) throw new ApiError('Encryption failed', 500);
        return base64_encode($iv . $tag . $ct);
    }

    public static function open(string $sealed, string $id): string {
        $raw = base64_decode($sealed, true);
        if ($raw === false || strlen($raw) < 29) throw new ApiError('Corrupted vault entry', 500);
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key($id), OPENSSL_RAW_DATA,
                              substr($raw, 0, 12), substr($raw, 12, 16), $id . '|secret');
        if ($pt === false) throw new ApiError('Corrupted vault entry', 500);
        return $pt;
    }
}

/* ======================================================================
 * Store — single JSON file under flock
 * ==================================================================== */

function store_read(): array {
    if (!file_exists(TFA_STORE)) return [];
    $fp = fopen(TFA_STORE, 'r');
    if (!$fp) throw new ApiError('Storage unavailable', 500);
    flock($fp, LOCK_SH);
    $data = json_decode((string)stream_get_contents($fp), true);
    flock($fp, LOCK_UN);
    fclose($fp);
    return is_array($data['accounts'] ?? null) ? $data['accounts'] : [];
}

/** Read-modify-write under an exclusive lock. $fn receives the accounts by reference. */
function store_tx(callable $fn): mixed {
    ensure_dir(TFA_DIR);
    $fp = fopen(TFA_STORE, 'c+');
    if (!$fp) throw new ApiError('Storage unavailable', 500);
    flock($fp, LOCK_EX);
    try {
        $data     = json_decode((string)stream_get_contents($fp), true);
        $accounts = is_array($data['accounts'] ?? null) ? $data['accounts'] : [];
        $result   = $fn($accounts);
        $json     = json_encode(['version' => 1, 'accounts' => array_values($accounts)],
                                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, $json);
        fflush($fp);
        return $result;
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
        @chmod(TFA_STORE, 0600);
    }
}

function find_index(array $accounts, string $id): int {
    foreach ($accounts as $i => $a) if (($a['id'] ?? '') === $id) return $i;
    throw new ApiError('Account not found', 404);
}

/* ======================================================================
 * Account validation / creation
 * ==================================================================== */

/** Normalize user-supplied parameters into a plain account (secret = raw bytes). */
function normalize_params(array $p): array {
    $type = strtolower((string)($p['type'] ?? 'totp'));
    if (!in_array($type, ['totp', 'hotp'], true)) throw new ApiError('Unsupported OTP type');

    $algo = strtoupper((string)($p['algo'] ?? 'SHA1'));
    $algo = str_replace('-', '', $algo);
    if (!in_array($algo, ['SHA1', 'SHA256', 'SHA512'], true)) throw new ApiError('Unsupported algorithm');

    $digits = (int)($p['digits'] ?? 6);
    if ($digits < 6 || $digits > 8) throw new ApiError('Digits must be 6, 7 or 8');

    $period = (int)($p['period'] ?? 30);
    if ($period < 10 || $period > 300) throw new ApiError('Period must be between 10 and 300 seconds');

    $counter = max(0, (int)($p['counter'] ?? 0));

    $secret = isset($p['secret_raw']) ? (string)$p['secret_raw'] : b32_decode((string)($p['secret'] ?? ''));
    if (strlen($secret) < 5)   throw new ApiError('Secret key is too short');
    if (strlen($secret) > 128) throw new ApiError('Secret key is too long');

    $issuer = clean_text($p['issuer'] ?? '');
    $name   = clean_text($p['name'] ?? '');
    if ($issuer === '' && $name === '') throw new ApiError('Enter an account name or an issuer');

    return compact('type', 'algo', 'digits', 'period', 'counter', 'secret', 'issuer', 'name');
}

/** Append normalized accounts, skipping duplicates. Returns [added, skipped]. */
function add_accounts(array $list): array {
    return store_tx(function (array &$accounts) use ($list) {
        $seen = [];
        foreach ($accounts as $a) {
            $seen[hash('sha256', Vault::open($a['secret'], $a['id']) . '|' . $a['issuer'] . '|' . $a['name'])] = true;
        }
        $added = 0; $skipped = 0;
        foreach ($list as $p) {
            $fp = hash('sha256', $p['secret'] . '|' . $p['issuer'] . '|' . $p['name']);
            if (isset($seen[$fp])) { $skipped++; continue; }
            if (count($accounts) >= TFA_MAX_ACCOUNTS) throw new ApiError('Vault is full', 409);
            $id = bin2hex(random_bytes(8));
            $accounts[] = [
                'id'         => $id,
                'issuer'     => $p['issuer'],
                'name'       => $p['name'],
                'type'       => $p['type'],
                'algo'       => $p['algo'],
                'digits'     => $p['digits'],
                'period'     => $p['period'],
                'counter'    => $p['counter'],
                'secret'     => Vault::seal($p['secret'], $id),
                'created_at' => now_iso(),
            ];
            $seen[$fp] = true;
            $added++;
        }
        return [$added, $skipped];
    });
}

/* ======================================================================
 * otpauth:// and otpauth-migration:// parsing
 * ==================================================================== */

function parse_otpauth(string $uri): array {
    if (!preg_match('#^otpauth://(totp|hotp)/([^?]*)(?:\?(.*))?$#i', $uri, $m)) {
        throw new ApiError('Not a valid otpauth:// link');
    }
    $label = rawurldecode($m[2]);
    $q = [];
    foreach (explode('&', $m[3] ?? '') as $pair) {
        if ($pair === '') continue;
        [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
        $q[strtolower(rawurldecode($k))] = rawurldecode(str_replace('+', ' ', $v));
    }
    $issuer = $q['issuer'] ?? '';
    $name   = $label;
    if (str_contains($label, ':')) {
        [$labelIssuer, $name] = explode(':', $label, 2);
        if ($issuer === '') $issuer = $labelIssuer;
    }
    return normalize_params([
        'type'    => strtolower($m[1]),
        'secret'  => $q['secret'] ?? '',
        'issuer'  => $issuer,
        'name'    => trim($name),
        'algo'    => $q['algorithm'] ?? 'SHA1',
        'digits'  => $q['digits'] ?? 6,
        'period'  => $q['period'] ?? 30,
        'counter' => $q['counter'] ?? 0,
    ]);
}

/** Minimal protobuf reader: returns [[field, wiretype, value], ...]. */
function pb_fields(string $buf): array {
    $out = []; $pos = 0; $len = strlen($buf);
    $varint = function () use ($buf, $len, &$pos): int {
        $v = 0; $shift = 0;
        while (true) {
            if ($pos >= $len || $shift > 63) throw new ApiError('Malformed migration data');
            $b = ord($buf[$pos++]);
            $v |= ($b & 0x7f) << $shift;
            if (!($b & 0x80)) return $v;
            $shift += 7;
        }
    };
    while ($pos < $len) {
        $tag = $varint();
        $field = $tag >> 3; $wt = $tag & 7;
        switch ($wt) {
            case 0: $val = $varint(); break;
            case 1: $val = substr($buf, $pos, 8); $pos += 8; break;
            case 2:
                $l = $varint();
                if ($l < 0 || $pos + $l > $len) throw new ApiError('Malformed migration data');
                $val = substr($buf, $pos, $l); $pos += $l; break;
            case 5: $val = substr($buf, $pos, 4); $pos += 4; break;
            default: throw new ApiError('Malformed migration data');
        }
        $out[] = [$field, $wt, $val];
    }
    return $out;
}

/** Google Authenticator "Transfer accounts" QR payload. */
function parse_migration(string $uri): array {
    if (!preg_match('/[?&]data=([^&]+)/', $uri, $m)) throw new ApiError('Migration link has no data');
    $b64 = strtr(str_replace(' ', '+', rawurldecode($m[1])), '-_', '+/');
    $raw = base64_decode($b64, true);
    if ($raw === false) throw new ApiError('Malformed migration data');

    $algos  = [1 => 'SHA1', 2 => 'SHA256', 3 => 'SHA512'];
    $result = [];
    foreach (pb_fields($raw) as [$f, $wt, $v]) {
        if ($f !== 1 || $wt !== 2) continue;            // repeated OtpParameters otp_parameters = 1
        $p = ['type' => 'totp', 'algo' => 'SHA1', 'digits' => 6, 'period' => 30, 'counter' => 0];
        foreach (pb_fields($v) as [$pf, $pwt, $pv]) {
            switch ($pf) {
                case 1: $p['secret_raw'] = $pv; break;
                case 2: $p['name']   = $pv; break;
                case 3: $p['issuer'] = $pv; break;
                case 4: if (isset($algos[$pv])) $p['algo'] = $algos[$pv]; elseif ($pv === 4) throw new ApiError('MD5 accounts are not supported'); break;
                case 5: $p['digits'] = $pv === 2 ? 8 : 6; break;
                case 6: $p['type']   = $pv === 1 ? 'hotp' : 'totp'; break;
                case 7: $p['counter'] = $pv; break;
            }
        }
        // GA stores "Issuer:name" in the name field when an issuer is present
        if (!empty($p['issuer']) && str_starts_with($p['name'] ?? '', $p['issuer'] . ':')) {
            $p['name'] = substr($p['name'], strlen($p['issuer']) + 1);
        }
        $result[] = normalize_params($p);
    }
    if (!$result) throw new ApiError('No accounts found in migration data');
    return $result;
}

/** Parse free text containing any number of otpauth / otpauth-migration links. */
function parse_links(string $text): array {
    preg_match_all('#otpauth(?:-migration)?://\S+#i', $text, $m);
    if (!$m[0]) throw new ApiError('No otpauth:// links found');
    $list = []; $errors = [];
    foreach ($m[0] as $uri) {
        try {
            if (stripos($uri, 'otpauth-migration://') === 0) array_push($list, ...parse_migration($uri));
            else $list[] = parse_otpauth($uri);
        } catch (ApiError $e) {
            $errors[] = $e->getMessage();
        }
    }
    return [$list, $errors];
}

function build_uri(array $a, string $secret): string {
    $label = $a['issuer'] !== '' ? rawurlencode($a['issuer']) . ':' . rawurlencode($a['name']) : rawurlencode($a['name']);
    $q = ['secret' => b32_encode($secret)];
    if ($a['issuer'] !== '') $q['issuer'] = $a['issuer'];
    $q['algorithm'] = $a['algo'];
    $q['digits']    = $a['digits'];
    if ($a['type'] === 'totp') $q['period'] = $a['period'];
    else $q['counter'] = $a['counter'];
    return 'otpauth://' . $a['type'] . '/' . $label . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
}

/* ======================================================================
 * Session / auth
 * ==================================================================== */

$sessDir = $tfaHome . '/tmp/.sessions';
if (session_status() === PHP_SESSION_NONE) {
    if (is_dir($sessDir)) session_save_path($sessDir);
    session_start();
}
$authed    = !empty($_SESSION['gate_auth']);
$csrfToken = (string)($_SESSION['tfa_csrf'] ?? '');
session_write_close();   // release the session lock: requests run concurrently

if (!$authed) fail('Not authenticated', 401);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string)($_GET['action'] ?? '');
$input  = [];
if ($method === 'POST') {
    $sent = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($csrfToken === '' || !hash_equals($csrfToken, $sent)) fail('Session expired, reload the page', 403);
    $body = file_get_contents('php://input', false, null, 0, 1 << 20);
    $input = json_decode((string)$body, true);
    if (!is_array($input)) fail('Invalid request body');
}

/* ======================================================================
 * Actions
 * ==================================================================== */

try {
    switch ($action) {

    case 'list':
        $nowMs = (int)floor(microtime(true) * 1000);
        $now   = intdiv($nowMs, 1000);
        $list  = [];
        foreach (store_read() as $a) {
            $item = [
                'id'     => $a['id'],
                'issuer' => $a['issuer'],
                'name'   => $a['name'],
                'type'   => $a['type'],
                'digits' => $a['digits'],
                'period' => $a['period'],
            ];
            if ($a['type'] === 'totp') {
                $step = intdiv($now, $a['period']);
                $key  = Vault::open($a['secret'], $a['id']);
                $item['step'] = $step;
                $item['code'] = hotp($key, $step, $a['algo'], $a['digits']);
                $item['next'] = hotp($key, $step + 1, $a['algo'], $a['digits']);
            }
            $list[] = $item;
        }
        out(['server_time' => $nowMs, 'accounts' => $list]);

    case 'add':
        if ($method !== 'POST') fail('POST required', 405);
        $p = normalize_params($input);
        [$added, $skipped] = add_accounts([$p]);
        if (!$added) fail('This account is already in your vault', 409);
        out(['added' => $added]);

    case 'import':
        if ($method !== 'POST') fail('POST required', 405);
        $text = (string)($input['text'] ?? '');
        if (strlen($text) > 512 * 1024) fail('Import is too large', 413);
        [$list, $errors] = parse_links($text);
        if (!$list) fail($errors[0] ?? 'Nothing to import');
        [$added, $skipped] = add_accounts($list);
        out(['added' => $added, 'skipped' => $skipped, 'errors' => $errors]);

    case 'update':
        if ($method !== 'POST') fail('POST required', 405);
        $id     = valid_id($input['id'] ?? null);
        $issuer = clean_text($input['issuer'] ?? '');
        $name   = clean_text($input['name'] ?? '');
        if ($issuer === '' && $name === '') fail('Enter an account name or an issuer');
        store_tx(function (array &$accounts) use ($id, $issuer, $name) {
            $i = find_index($accounts, $id);
            $accounts[$i]['issuer'] = $issuer;
            $accounts[$i]['name']   = $name;
        });
        out([]);

    case 'delete':
        if ($method !== 'POST') fail('POST required', 405);
        $id = valid_id($input['id'] ?? null);
        store_tx(function (array &$accounts) use ($id) {
            array_splice($accounts, find_index($accounts, $id), 1);
        });
        out([]);

    case 'move':
        if ($method !== 'POST') fail('POST required', 405);
        $id  = valid_id($input['id'] ?? null);
        $dir = (int)($input['dir'] ?? 0) < 0 ? -1 : 1;
        store_tx(function (array &$accounts) use ($id, $dir) {
            $accounts = array_values($accounts);
            $i = find_index($accounts, $id);
            $j = $i + $dir;
            if ($j < 0 || $j >= count($accounts)) return;
            [$accounts[$i], $accounts[$j]] = [$accounts[$j], $accounts[$i]];
        });
        out([]);

    case 'hotp':
        if ($method !== 'POST') fail('POST required', 405);
        $id   = valid_id($input['id'] ?? null);
        $code = store_tx(function (array &$accounts) use ($id) {
            $i = find_index($accounts, $id);
            $a = $accounts[$i];
            if ($a['type'] !== 'hotp') throw new ApiError('Not a counter-based account');
            $code = hotp(Vault::open($a['secret'], $a['id']), (int)$a['counter'], $a['algo'], $a['digits']);
            $accounts[$i]['counter'] = (int)$a['counter'] + 1;
            return $code;
        });
        out(['code' => $code]);

    case 'export':
        if ($method !== 'POST') fail('POST required', 405);
        $uris = [];
        foreach (store_read() as $a) $uris[] = build_uri($a, Vault::open($a['secret'], $a['id']));
        out(['uris' => $uris]);

    default:
        fail('Unknown action', 404);
    }
} catch (ApiError $e) {
    fail($e->getMessage(), $e->status);
} catch (Throwable $e) {
    error_log('2fa api: ' . $e->getMessage());
    fail('Internal error', 500);
}
