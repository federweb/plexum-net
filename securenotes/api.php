<?php
/**
 * Secure Notes API — merges Pinboard, Secure Share and Keychain.
 *
 * Note kinds
 *  - Board note   : public, listed on the board, expires, optional view limit.
 *                   Title and body are encrypted at rest (AES-256-GCM) with a
 *                   per-note key derived (HKDF) from a local master secret.
 *                   The board list exposes titles only: the body is released
 *                   by `open`, which consumes one view atomically.
 *  - Link note    : public but NOT listed. Encrypted in the browser with a
 *                   random key that lives only in the URL fragment, so the
 *                   server stores an opaque blob it cannot decrypt. Same
 *                   expiry / view-limit rules as board notes.
 *  - Private note : zero-knowledge. The browser derives 512 bits from the
 *                   password with PBKDF2: the first half is the AES-GCM key,
 *                   the second half an auth token. The server stores only
 *                   SHA-256(token) and releases the ciphertext only to a
 *                   caller that presents the token, so knowing the note ID is
 *                   not enough to brute-force the password offline.
 *
 * Expired and exhausted public notes are purged every time the store is
 * loaded, i.e. the next visitor triggers the validity checks.
 *
 * All data lives OUTSIDE the webroot in ~/.nodepulse/securenotes/.
 */

$config = require __DIR__ . '/config.php';

if (PHP_OS_FAMILY !== 'Windows') {
    $snHome = getenv('HOME') ?: '/data/data/com.termux/files/home';
} else {
    $snHome = str_replace('\\', '/', (getenv('HOME') ?: getenv('USERPROFILE') ?: dirname(__DIR__)));
}
define('SN_DIR',         $snHome . '/.nodepulse/securenotes');
define('SN_PRIVATE_DIR', SN_DIR . '/private');
define('SN_RL_DIR',      SN_DIR . '/ratelimit');
define('SN_SECRET_FILE', SN_DIR . '/.secret');
define('SN_PUBLIC_FILE', SN_DIR . '/public.json');
define('SN_PUBLIC_LOCK', SN_DIR . '/.public.lock');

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
    public $status;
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
    echo json_encode(['success' => false, 'message' => $msg]);
    exit;
}

function ensure_dir(string $dir): void {
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new ApiError('Storage unavailable', 500);
    }
}

function str_len(string $s): int {
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

/** Strict base64 decode with an exact or maximum byte length. */
function b64_bytes($value, int $exact = 0, int $max = 0): string {
    if (!is_string($value) || $value === '') throw new ApiError('Invalid encoded field');
    $raw = base64_decode($value, true);
    if ($raw === false) throw new ApiError('Invalid encoded field');
    if ($exact && strlen($raw) !== $exact) throw new ApiError('Invalid encoded field');
    if ($max && strlen($raw) > $max) throw new ApiError('Content too large', 413);
    return $raw;
}

function valid_id($id): string {
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/', $id)) {
        throw new ApiError('Invalid note ID');
    }
    return $id;
}

function new_id(): string {
    return bin2hex(random_bytes(16));   // 128 bits
}

/** Real client IP. cloudflared/tor forward from loopback, so trust
 *  CF-Connecting-IP only when the direct peer is loopback. */
function client_ip(): string {
    $remote = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    if ($remote === '127.0.0.1' || $remote === '::1') {
        $cf = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
        if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) return $cf;
    }
    return $remote;
}

/* ======================================================================
 * Crypto (server-side at-rest encryption for board notes)
 * ==================================================================== */

final class Crypto {
    private static ?string $master = null;

    private static function master(): string {
        if (self::$master !== null) return self::$master;
        ensure_dir(SN_DIR);
        $fp = fopen(SN_SECRET_FILE, 'c+');
        if (!$fp) throw new ApiError('Storage unavailable', 500);
        flock($fp, LOCK_EX);
        $hex = trim(stream_get_contents($fp));
        if (!preg_match('/^[a-f0-9]{64}$/', $hex)) {
            $hex = bin2hex(random_bytes(32));
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, $hex);
            fflush($fp);
        }
        flock($fp, LOCK_UN);
        fclose($fp);
        @chmod(SN_SECRET_FILE, 0600);
        return self::$master = hex2bin($hex);
    }

    private static function noteKey(string $id): string {
        return hash_hkdf('sha256', self::master(), 32, 'securenotes/board/v1', $id);
    }

    public static function seal(string $plain, string $id, string $field): string {
        $iv  = random_bytes(12);
        $tag = '';
        $ct  = openssl_encrypt($plain, 'aes-256-gcm', self::noteKey($id), OPENSSL_RAW_DATA, $iv, $tag, $id . '|' . $field, 16);
        if ($ct === false) throw new ApiError('Encryption failed', 500);
        return base64_encode($iv . $tag . $ct);
    }

    public static function open(string $sealed, string $id, string $field): ?string {
        $raw = base64_decode($sealed, true);
        if ($raw === false || strlen($raw) < 28) return null;
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::noteKey($id), OPENSSL_RAW_DATA,
                              substr($raw, 0, 12), substr($raw, 12, 16), $id . '|' . $field);
        return $pt === false ? null : $pt;
    }

    /** Deterministic decoy salt so unknown private IDs look like real ones. */
    public static function decoySalt(string $id): string {
        return substr(hash_hmac('sha256', 'decoy-salt|' . $id, self::master(), true), 0, 16);
    }
}

/* ======================================================================
 * Rate limiter — per IP, named buckets, sliding windows, flock'd file
 * ==================================================================== */

final class RateLimiter {
    private string $file;

    public function __construct() {
        ensure_dir(SN_RL_DIR);
        $this->file = SN_RL_DIR . '/' . hash('sha256', client_ip()) . '.json';
        // Occasional sweep of stale per-IP files (older than 2h).
        if (mt_rand(1, 50) === 1) {
            foreach (glob(SN_RL_DIR . '/*.json') ?: [] as $f) {
                if (@filemtime($f) < time() - 7200) @unlink($f);
            }
        }
    }

    /**
     * $rules = [[bucket, limit, window], ...]. Checks every rule; when all
     * pass and $record is true, records one hit in each bucket.
     */
    public function hit(array $rules, bool $record = true): bool {
        $fp = fopen($this->file, 'c+');
        if (!$fp) return true;   // fail open on storage trouble, never lock users out
        flock($fp, LOCK_EX);
        $data = json_decode(stream_get_contents($fp), true);
        if (!is_array($data)) $data = [];
        $now = time();
        $ok  = true;
        foreach ($rules as [$bucket, $limit, $window]) {
            $hits = array_values(array_filter($data[$bucket] ?? [], fn($t) => is_int($t) && $now - $t < 3600));
            $data[$bucket] = $hits;
            $recent = count(array_filter($hits, fn($t) => $now - $t < $window));
            if ($recent >= $limit) $ok = false;
        }
        if ($ok && $record) {
            foreach ($rules as [$bucket]) $data[$bucket][] = $now;
        }
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        return $ok;
    }
}

/* ======================================================================
 * Public store (board + link notes) — one JSON file under an exclusive lock
 * ==================================================================== */

final class PublicStore {
    private $lock;
    private array $notes = [];
    private bool $dirty = false;

    /** Opens the store under lock and purges expired / exhausted notes. */
    public function __construct() {
        ensure_dir(SN_DIR);
        $this->lock = fopen(SN_PUBLIC_LOCK, 'c');
        if (!$this->lock || !flock($this->lock, LOCK_EX)) throw new ApiError('Storage busy', 503);

        $data = is_file(SN_PUBLIC_FILE) ? json_decode((string)file_get_contents(SN_PUBLIC_FILE), true) : null;
        $notes = (is_array($data) && isset($data['notes']) && is_array($data['notes'])) ? $data['notes'] : [];

        $now = time();
        foreach ($notes as $n) {
            if (!is_array($n) || !isset($n['id'], $n['expires'])) { $this->dirty = true; continue; }
            if ($n['expires'] <= $now || self::exhausted($n))    { $this->dirty = true; continue; }
            $this->notes[$n['id']] = $n;
        }
    }

    public static function exhausted(array $n): bool {
        return ($n['max_views'] ?? 0) > 0 && ($n['views'] ?? 0) >= $n['max_views'];
    }

    public static function viewsLeft(array $n): ?int {
        return ($n['max_views'] ?? 0) > 0 ? max(0, $n['max_views'] - ($n['views'] ?? 0)) : null;
    }

    public function all(): array          { return $this->notes; }
    public function get(string $id): ?array { return $this->notes[$id] ?? null; }
    public function count(): int          { return count($this->notes); }

    public function put(array $n): void   { $this->notes[$n['id']] = $n; $this->dirty = true; }
    public function remove(string $id): void { unset($this->notes[$id]); $this->dirty = true; }

    /** Writes (atomically) if anything changed, then releases the lock. */
    public function close(): void {
        if ($this->lock === null) return;
        if ($this->dirty) {
            $tmp = SN_PUBLIC_FILE . '.tmp';
            $ok  = file_put_contents($tmp, json_encode(['notes' => array_values($this->notes)])) !== false
                   && rename($tmp, SN_PUBLIC_FILE);
            if (!$ok) {
                flock($this->lock, LOCK_UN); fclose($this->lock); $this->lock = null;
                throw new ApiError('Unable to save', 500);
            }
            @chmod(SN_PUBLIC_FILE, 0600);
        }
        flock($this->lock, LOCK_UN);
        fclose($this->lock);
        $this->lock = null;
    }

    public function __destruct() { if ($this->lock) { flock($this->lock, LOCK_UN); fclose($this->lock); } }
}

/* ======================================================================
 * Private store — one file per note, flock per file
 * ==================================================================== */

final class PrivateStore {
    public static function path(string $id): string { return SN_PRIVATE_DIR . '/' . $id . '.json'; }

    public static function count(): int {
        return is_dir(SN_PRIVATE_DIR) ? count(glob(SN_PRIVATE_DIR . '/*.json') ?: []) : 0;
    }

    public static function create(array $note): string {
        ensure_dir(SN_PRIVATE_DIR);
        for ($i = 0; $i < 5; $i++) {
            $id = new_id();
            $fp = @fopen(self::path($id), 'x');   // 'x' fails if the file exists
            if (!$fp) continue;
            fwrite($fp, json_encode($note));
            fclose($fp);
            @chmod(self::path($id), 0600);
            return $id;
        }
        throw new ApiError('Unable to save note', 500);
    }

    /** Runs $fn(&$note, $fp) under an exclusive lock; returns its result. */
    public static function withNote(string $id, callable $fn) {
        $path = self::path($id);
        if (!is_file($path)) return $fn(null, null);
        $fp = fopen($path, 'c+');
        if (!$fp) return $fn(null, null);
        flock($fp, LOCK_EX);
        $note = json_decode(stream_get_contents($fp), true);
        try {
            return $fn(is_array($note) ? $note : null, $fp);
        } finally {
            if (is_resource($fp)) { flock($fp, LOCK_UN); fclose($fp); }
        }
    }

    public static function save($fp, array $note): void {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($note));
        fflush($fp);
    }
}

/* ======================================================================
 * API
 * ==================================================================== */

final class Api {
    public function __construct(private array $cfg, private RateLimiter $rl) {}

    public function handle(array $in): never {
        $action = is_string($in['action'] ?? null) ? $in['action'] : '';
        switch ($action) {
            case 'list':           $this->list();
            case 'create_public':  $this->createPublic($in);
            case 'peek':           $this->peek($in);
            case 'open':           $this->open($in);
            case 'private_create': $this->privateCreate($in);
            case 'private_salt':   $this->privateSalt($in);
            case 'private_open':   $this->privateOpen($in);
            case 'private_delete': $this->privateDelete($in);
        }
        throw new ApiError('Unknown action');
    }

    private function createLimit(): void {
        $r = $this->cfg['rate_limit'];
        if (!$this->rl->hit([['create_m', $r['creates_per_minute'], 60], ['create_h', $r['creates_per_hour'], 3600]])) {
            throw new ApiError('Too many notes created. Try again later.', 429);
        }
    }

    /* ---------- public: board listing (also the cleanup trigger) ---------- */

    private function list(): never {
        $store = new PublicStore();          // purges expired / exhausted notes
        $list  = [];
        foreach ($store->all() as $n) {
            if (empty($n['listed'])) continue;
            $title = Crypto::open($n['title_enc'], $n['id'], 'title');
            if ($title === null) continue;
            $list[] = [
                'id'         => $n['id'],
                'title'      => $title,
                'created'    => $n['created'],
                'expires'    => $n['expires'],
                'views_left' => PublicStore::viewsLeft($n),
            ];
        }
        $store->close();
        usort($list, fn($a, $b) => $b['created'] <=> $a['created']);
        out(['notes' => $list, 'now' => time()]);
    }

    /* ---------- public: create (board or link-only) ---------- */

    private function createPublic(array $in): never {
        $ttl   = (int)($in['ttl'] ?? 0);
        $views = (int)($in['max_views'] ?? -1);
        if (!array_key_exists($ttl, $this->cfg['expirations'])) throw new ApiError('Invalid expiration');
        if (!in_array($views, $this->cfg['view_limits'], true))  throw new ApiError('Invalid view limit');

        $listed = !empty($in['listed']);
        $now    = time();
        $note   = ['listed' => $listed, 'created' => $now, 'expires' => $now + $ttl,
                   'max_views' => $views, 'views' => 0];

        if ($listed) {
            $title = trim((string)($in['title'] ?? ''));
            $body  = trim((string)($in['body'] ?? ''));
            if ($title === '') throw new ApiError('Title is required');
            if ($body === '')  throw new ApiError('Text is required');
            if (str_len($title) > $this->cfg['max_title_length']) throw new ApiError('Title too long');
            if (str_len($body)  > $this->cfg['max_body_length'])  throw new ApiError('Text too long');
            if (!preg_match('//u', $title . $body))                throw new ApiError('Invalid text encoding');
        } else {
            // Opaque client-encrypted blob: 12-byte IV + ciphertext (incl. 16-byte GCM tag).
            $iv = b64_bytes($in['iv'] ?? null, 12);
            // UTF-8 worst case 4 bytes/char, plus JSON wrapping and tag.
            $maxCt = ($this->cfg['max_title_length'] + $this->cfg['max_body_length']) * 4 + 256;
            $ct = b64_bytes($in['ct'] ?? null, 0, $maxCt);
            if (strlen($ct) < 17) throw new ApiError('Invalid encoded field');
            $note['iv'] = base64_encode($iv);
            $note['ct'] = base64_encode($ct);
        }

        $this->createLimit();
        $store = new PublicStore();
        if ($store->count() >= $this->cfg['max_public_notes']) {
            $store->close();
            throw new ApiError('The board is full, try again later.', 503);
        }
        do { $id = new_id(); } while ($store->get($id) !== null);
        $note = ['id' => $id] + $note;
        if ($listed) {
            $note['title_enc'] = Crypto::seal($title, $id, 'title');
            $note['body_enc']  = Crypto::seal($body,  $id, 'body');
        }
        $store->put($note);
        $store->close();
        out(['id' => $id, 'expires' => $note['expires']]);
    }

    /* ---------- public: status without consuming a view ---------- */

    private function peek(array $in): never {
        $id    = valid_id($in['id'] ?? null);
        $store = new PublicStore();
        $n     = $store->get($id);
        $store->close();
        if (!$n) throw new ApiError('This note does not exist, has expired or has been fully viewed.', 404);
        out(['listed' => !empty($n['listed']), 'expires' => $n['expires'],
             'views_left' => PublicStore::viewsLeft($n), 'now' => time()]);
    }

    /* ---------- public: reveal — consumes one view atomically ---------- */

    private function open(array $in): never {
        $id    = valid_id($in['id'] ?? null);
        $store = new PublicStore();
        $n     = $store->get($id);
        if (!$n) { $store->close(); throw new ApiError('This note does not exist, has expired or has been fully viewed.', 404); }

        $resp = ['listed' => !empty($n['listed']), 'created' => $n['created'], 'expires' => $n['expires']];
        if (!empty($n['listed'])) {
            $title = Crypto::open($n['title_enc'], $id, 'title');
            $body  = Crypto::open($n['body_enc'],  $id, 'body');
            if ($title === null || $body === null) { $store->close(); throw new ApiError('Note is corrupted', 500); }
            $resp['title'] = $title;
            $resp['body']  = $body;
        } else {
            $resp['iv'] = $n['iv'];
            $resp['ct'] = $n['ct'];
        }

        $n['views'] = ($n['views'] ?? 0) + 1;
        if (PublicStore::exhausted($n)) {
            $store->remove($id);              // last allowed view: destroy now
        } else {
            $store->put($n);
        }
        $store->close();
        $resp['views_left'] = PublicStore::viewsLeft($n);
        out($resp);
    }

    /* ---------- private: create ---------- */

    private function privateCreate(array $in): never {
        $salt  = b64_bytes($in['salt'] ?? null, 16);
        $iv    = b64_bytes($in['iv'] ?? null, 12);
        $auth  = b64_bytes($in['auth'] ?? null, 32);
        $maxCt = $this->cfg['max_title_length'] * 4 + $this->cfg['max_private_text_length'] * 4 + 256;
        $ct    = b64_bytes($in['ct'] ?? null, 0, $maxCt);
        $iter  = (int)($in['iterations'] ?? 0);
        if (strlen($ct) < 17) throw new ApiError('Invalid encoded field');
        if ($iter < $this->cfg['pbkdf2_iterations'] || $iter > $this->cfg['pbkdf2_max_iterations']) {
            throw new ApiError('Invalid key derivation parameters');
        }

        $this->createLimit();
        if (PrivateStore::count() >= $this->cfg['max_private_notes']) {
            throw new ApiError('Storage is full, try again later.', 503);
        }
        $id = PrivateStore::create([
            'v'            => 1,
            'created'      => time(),
            'kdf'          => 'PBKDF2-SHA256',
            'iterations'   => $iter,
            'salt'         => base64_encode($salt),
            'iv'           => base64_encode($iv),
            'ct'           => base64_encode($ct),
            'auth_hash'    => hash('sha256', $auth),
            'fails'        => 0,
            'locked_until' => 0,
        ]);
        out(['id' => $id]);
    }

    /* ---------- private: KDF parameters (never reveals existence) ---------- */

    private function privateSalt(array $in): never {
        $id = valid_id($in['id'] ?? null);
        $params = PrivateStore::withNote($id, fn($n) =>
            $n ? ['salt' => $n['salt'], 'iterations' => $n['iterations']] : null);
        if ($params === null) {
            $params = ['salt' => base64_encode(Crypto::decoySalt($id)), 'iterations' => $this->cfg['pbkdf2_iterations']];
        }
        out($params);
    }

    /**
     * Verifies the auth token under the note lock. Runs $onSuccess($note, $fp)
     * when it matches; on mismatch records the failure (per IP + per note).
     */
    private function withAuthorizedNote(array $in, callable $onSuccess) {
        $id   = valid_id($in['id'] ?? null);
        $auth = b64_bytes($in['auth'] ?? null, 32);
        $r    = $this->cfg['rate_limit'];
        $ipRule = [['authfail', $r['auth_failures'], $r['auth_window']]];

        if (!$this->rl->hit($ipRule, false)) {
            throw new ApiError('Too many wrong attempts. Try again in a few minutes.', 429);
        }

        $generic = 'Wrong note ID or password.';
        return PrivateStore::withNote($id, function ($n, $fp) use ($auth, $onSuccess, $ipRule, $generic) {
            if (!$n) {
                $this->rl->hit($ipRule);
                throw new ApiError($generic, 403);
            }
            $now = time();
            if (($n['locked_until'] ?? 0) > $now) {
                throw new ApiError('This note is temporarily locked after too many wrong passwords. Try again later.', 429);
            }
            if (!hash_equals($n['auth_hash'], hash('sha256', $auth))) {
                $this->rl->hit($ipRule);
                $n['fails'] = ($n['fails'] ?? 0) + 1;
                if ($n['fails'] >= $this->cfg['note_max_failures']) {
                    $n['fails'] = 0;
                    $n['locked_until'] = $now + $this->cfg['note_lock_seconds'];
                }
                PrivateStore::save($fp, $n);
                throw new ApiError($generic, 403);
            }
            if (($n['fails'] ?? 0) !== 0) {
                $n['fails'] = 0;
                PrivateStore::save($fp, $n);
            }
            return $onSuccess($n, $fp);
        });
    }

    private function privateOpen(array $in): never {
        $data = $this->withAuthorizedNote($in, fn($n) => ['iv' => $n['iv'], 'ct' => $n['ct'], 'created' => $n['created']]);
        out($data);
    }

    private function privateDelete(array $in): never {
        $id = valid_id($in['id'] ?? null);
        $this->withAuthorizedNote($in, function ($n, $fp) use ($id) {
            // Overwrite before unlinking so the ciphertext does not linger in the file.
            PrivateStore::save($fp, ['deleted' => true]);
            @unlink(PrivateStore::path($id));
            return true;
        });
        out(['deleted' => true]);
    }
}

/* ======================================================================
 * Request gate
 * ==================================================================== */

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Method not allowed', 405);

    // JSON-only + same-origin: a cross-site form/fetch cannot drive the API.
    $ctype = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
    if (strpos($ctype, 'application/json') !== 0) fail('Unsupported content type', 415);
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '') {
        $oHost = parse_url($origin, PHP_URL_HOST);
        $oPort = parse_url($origin, PHP_URL_PORT);
        $host  = $_SERVER['HTTP_HOST'] ?? '';
        if (!$oHost || strcasecmp($oHost . ($oPort ? ':' . $oPort : ''), $host) !== 0) fail('Forbidden origin', 403);
    }

    $raw = file_get_contents('php://input', false, null, 0, 512 * 1024);
    $in  = json_decode((string)$raw, true);
    if (!is_array($in)) fail('Invalid request');

    $rl = new RateLimiter();
    $r  = $config['rate_limit'];
    if (!$rl->hit([['req_m', $r['requests_per_minute'], 60], ['req_h', $r['requests_per_hour'], 3600]])) {
        fail('Too many requests. Try again later.', 429);
    }

    (new Api($config, $rl))->handle($in);
} catch (ApiError $e) {
    fail($e->getMessage(), $e->status);
} catch (Throwable $e) {
    error_log('securenotes: ' . $e->getMessage());
    fail('Server error', 500);
}
