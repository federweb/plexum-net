<?php
/**
 * NodePulse — Maintenance & Gossip Engine
 * Compatible with PHP 5.6+
 *
 * Two invocation modes:
 *   CLI:  php maintenance.php          — runs full cycle unconditionally
 *   Lazy: np_maybe_maintenance()       — runs only if interval has elapsed
 *
 * Maintenance cycle:
 *   1. Select gossip_fanout random peers
 *   2. For each: POST gossip with local data, merge response
 *   3. Send heartbeats to a few peers
 *   4. Clean stale peers
 */

require_once __DIR__ . '/verify.php';

// ============================================================
// CONFIGURATION (scope-safe: no globals, uses __DIR__ directly)
// ============================================================

function np_maint_files() {
    $dir = __DIR__;
    return array(
        'directory'     => $dir . '/directory.json',
        'peers_online'  => $dir . '/peers_online.json',
        'seeds_domain'  => $dir . '/seeds_domain.json',
        'seeds_origin'  => $dir . '/seeds_origin.json',
        'node_config'   => $dir . '/node_config.json',
        'node_identity' => $dir . '/node_identity.json',
        'last_maint'    => $dir . '/data/.last_maintenance',
    );
}

// ============================================================
// LAZY CRON ENTRY POINT (called from api.php / gossip.php)
// ============================================================

/**
 * Check if enough time has passed since last maintenance.
 * If so, run a full maintenance cycle.
 */
function np_maybe_maintenance() {
    $files = np_maint_files();

    $config = np_read_json($files['node_config']);
    $interval = ($config && isset($config['maintenance_interval_sec']))
        ? (int)$config['maintenance_interval_sec']
        : 100;

    $last_file = $files['last_maint'];
    $now = time();

    // Ensure data dir exists
    $data_dir = dirname($last_file);
    if (!is_dir($data_dir)) {
        mkdir($data_dir, 0755, true);
    }

    $slot = np_maint_claim_slot($last_file, $interval, $now);
    if ($slot === false) {
        return; // Not yet time, or another cycle is claiming/running
    }

    np_run_maintenance_cycle();
    np_maint_release_slot($slot);
}

/**
 * Atomically check-and-update the maintenance timestamp file, and keep
 * it locked for the whole cycle.
 * The read, the interval check and the write all happen under one
 * exclusive flock, so concurrent requests cannot all pass the check.
 * The lock is then held until np_maint_release_slot(): a cycle can last
 * longer than the interval on a slow host, and without it a new cycle
 * would start while the previous one is still gossiping.
 * Non-blocking: if the lock is busy this caller just backs off. A crashed
 * PHP process releases its flock automatically, so nothing stays stuck.
 *
 * @param string $file     Timestamp file path
 * @param int    $interval Minimum seconds between runs (0 = no interval check)
 * @param int    $now      Current unix time
 * @return resource|false  Locked handle if the caller won and must run
 */
function np_maint_claim_slot($file, $interval, $now) {
    $fp = @fopen($file, 'c+');
    if ($fp === false) {
        return false;
    }
    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        fclose($fp);
        return false;
    }

    $last_ts = (int)trim(stream_get_contents($fp));
    if ($last_ts > 0 && ($now - $last_ts) < $interval) {
        flock($fp, LOCK_UN);
        fclose($fp);
        return false;
    }

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, (string)$now);
    fflush($fp);
    return $fp;
}

/**
 * Release the lock taken by np_maint_claim_slot().
 *
 * @param resource $fp
 */
function np_maint_release_slot($fp) {
    flock($fp, LOCK_UN);
    fclose($fp);
}

// ============================================================
// FULL MAINTENANCE CYCLE
// ============================================================

function np_run_maintenance_cycle() {
    $files = np_maint_files();

    $config = np_read_json($files['node_config']);
    $identity = np_read_json($files['node_identity']);

    if (!$identity || !isset($identity['node_id'])) {
        np_maint_log('ERROR', 'No node identity found');
        return;
    }

    $node_id = $identity['node_id'];
    $fanout = ($config && isset($config['gossip_fanout'])) ? (int)$config['gossip_fanout'] : 3;
    $ttl_hours = ($config && isset($config['ttl_hours'])) ? (int)$config['ttl_hours'] : 24;
    $max_peers = ($config && isset($config['max_peers'])) ? (int)$config['max_peers'] : 50;

    np_maint_log('INFO', 'Maintenance cycle starting (node=' . $node_id . ', fanout=' . $fanout . ')');

    // --- Step 1: Load local data ---
    $local_dir = np_read_json($files['directory']);
    if (!$local_dir) {
        $local_dir = array('updated_at' => np_now(), 'entries' => array());
    }
    // Drop expired entries before sending them out, and even when every
    // gossip attempt fails (no merge would run then)
    $local_dir['entries'] = np_prune_directory($local_dir['entries']);
    // Re-sign our own entry if it is getting old (tunnel nodes)
    $local_dir['entries'] = np_self_refresh_entry($local_dir['entries'], $node_id);

    $local_peers = np_read_json($files['peers_online']);
    if (!$local_peers) {
        $local_peers = array('updated_at' => np_now(), 'ttl_hours' => $ttl_hours, 'peers' => array());
    }
    // Pick targets (and send peers) with the signed directory url,
    // not a stale one left in peers_online
    $local_peers['peers'] = np_align_peers_with_directory($local_peers['peers'], $local_dir['entries']);

    // --- Step 2: Build gossip targets (peers + seeds fallback) ---
    $targets = np_select_gossip_targets($local_peers['peers'], $fanout, $node_id);

    // If no peers available, fallback to seeds_origin
    if (empty($targets)) {
        $seeds_origin = np_read_json($files['seeds_origin']);
        if ($seeds_origin && isset($seeds_origin['seeds']) && is_array($seeds_origin['seeds'])) {
            $seed_peers = array();
            foreach ($seeds_origin['seeds'] as $seed) {
                if (isset($seed['url']) && !empty($seed['url'])) {
                    $seed_peers[] = array(
                        'node_id'   => isset($seed['node_id']) ? $seed['node_id'] : 'seed',
                        'url'       => $seed['url'],
                        'last_seen' => np_now(),
                    );
                }
            }
            $targets = np_select_gossip_targets($seed_peers, $fanout, $node_id);
        }
    }

    if (empty($targets)) {
        np_maint_log('WARN', 'No gossip targets available (no peers, no seeds)');
    }

    // --- Step 3: Gossip with each target ---
    $gossip_success = 0;
    foreach ($targets as $target) {
        $result = np_do_gossip($target, $node_id, $local_dir, $local_peers);
        if ($result !== null) {
            // Merge received directory entries
            if (isset($result['directory_entries']) && is_array($result['directory_entries'])) {
                $local_dir['entries'] = np_merge_directory(
                    $local_dir['entries'],
                    $result['directory_entries']
                );
            }
            // Merge received peers
            if (isset($result['peers']) && is_array($result['peers'])) {
                $local_peers['peers'] = np_merge_peers(
                    $local_peers['peers'],
                    $result['peers'],
                    $ttl_hours,
                    $max_peers
                );
            }
            $gossip_success++;
            np_maint_log('INFO', 'Gossip OK: ' . $target['url']);
        } else {
            np_maint_log('WARN', 'Gossip FAIL: ' . $target['url']);
        }
    }

    // --- Step 4: Save updated local data ---
    $local_dir['updated_at'] = np_now();
    np_write_json($files['directory'], $local_dir);

    // Clean stale peers and filter by verified directory
    $local_peers['peers'] = np_merge_peers(
        $local_peers['peers'], array(), $ttl_hours, $max_peers
    );
    $local_peers['peers'] = np_filter_peers_by_directory($local_peers['peers'], $local_dir['entries']);
    $local_peers['updated_at'] = np_now();
    np_write_json($files['peers_online'], $local_peers);

    // --- Step 5: Send heartbeats ---
    np_send_heartbeats($local_peers['peers'], $node_id, $fanout);

    // --- Step 6: Rebuild seeds_domain.json from directory (expired domains dropped) ---
    np_rebuild_seeds_domain($local_dir);

    np_maint_log('INFO', 'Maintenance cycle complete (gossip=' . $gossip_success . '/' . count($targets) . ')');
}

// ============================================================
// GOSSIP CLIENT
// ============================================================

/**
 * Select N random peers for gossip, excluding self.
 *
 * @param array  $peers     Array of peer entries
 * @param int    $fanout    Number of peers to select
 * @param string $self_id   Our own node_id to exclude
 * @return array            Selected peer entries
 */
function np_select_gossip_targets($peers, $fanout, $self_id) {
    $candidates = array();
    foreach ($peers as $peer) {
        if (!isset($peer['url']) || empty($peer['url'])) {
            continue;
        }
        if (isset($peer['node_id']) && $peer['node_id'] === $self_id) {
            continue;
        }
        if (!np_url_reachable($peer['url'])) {
            continue;
        }
        $candidates[] = $peer;
    }

    if (empty($candidates)) {
        return array();
    }

    shuffle($candidates);
    return array_slice($candidates, 0, $fanout);
}

/**
 * Perform gossip exchange with a single peer.
 * POST our directory entries + peers, receive theirs.
 *
 * @param array  $target      Peer entry with 'url' key
 * @param string $node_id     Our node_id
 * @param array  $local_dir   Our directory data
 * @param array  $local_peers Our peers data
 * @return array|null         Parsed response, or null on failure
 */
function np_do_gossip($target, $node_id, $local_dir, $local_peers) {
    $gossip_url = rtrim($target['url'], '/') . '/gossip.php';

    $body = json_encode(array(
        'node_id'           => $node_id,
        'directory_entries'  => isset($local_dir['entries']) ? $local_dir['entries'] : array(),
        'peers'             => isset($local_peers['peers']) ? $local_peers['peers'] : array(),
    ), JSON_UNESCAPED_SLASHES);

    $response = np_http_post($gossip_url, $body, 15);

    if ($response === null) {
        return null;
    }

    $data = json_decode($response, true);
    if (!is_array($data) || !isset($data['ok']) || $data['ok'] !== true) {
        return null;
    }

    return $data;
}

// ============================================================
// IDENTITY HELPERS
// ============================================================

/**
 * Home directory of the user running PHP ('' if unknown, e.g. some
 * php-cgi setups).
 *
 * @return string
 */
function np_maint_home() {
    $home = getenv('HOME');
    if (empty($home) && isset($_SERVER['HOME'])) {
        $home = $_SERVER['HOME'];
    }
    return empty($home) ? '' : rtrim($home, '/');
}

/**
 * Locate this node's private key: domain seeds keep it in
 * nodepulse/identity/ (same key selfannounce.php signs with), tunnel
 * nodes in ~/.nodepulse/. Logs a warning and returns '' if none.
 *
 * @return string Path to private.pem, or ''
 */
function np_maint_privkey_path() {
    $key_candidates = array(__DIR__ . '/identity/private.pem');
    $home = np_maint_home();
    if ($home !== '') {
        $key_candidates[] = $home . '/.nodepulse/private.pem';
    }
    foreach ($key_candidates as $candidate) {
        if (file_exists($candidate)) {
            return $candidate;
        }
    }
    np_maint_log('WARN', 'No private key found (looked in: ' . implode(', ', $key_candidates) . ')');
    return '';
}

// ============================================================
// SELF REFRESH
// ============================================================

// Re-sign our own directory entry when its signed_at is older than this.
// Well inside the shortest entry lifetime (NP_TTL_TUNNEL_SEC, 48h).
define('NP_SELF_REFRESH_SEC', 6 * 3600);

/**
 * Keep this node's own directory entry from expiring while it is alive.
 * cloudflared nodes announce once per tunnel, so without a refresh a
 * tunnel up for more than 48h would be pruned network-wide. The fresh
 * entry is merged into the local directory and spreads via gossip; no
 * announce call, so no announce rate limit is spent.
 *
 * Only refreshes, never publishes for the first time:
 * - CLI only: the maintenance daemon runs only when gossip is on, while
 *   the lazy cron (php-cgi) also runs on --no-gossip nodes;
 * - the URL comes from ~/tmp/.np_url, written by nodepulse.sh while the
 *   transport is up and removed on shutdown;
 * - an entry with that same URL must already be in the directory, i.e.
 *   nodepulse.sh announced it.
 * Domain seeds have no .np_url: selfannounce.php refreshes them.
 *
 * @param array  $entries Local directory entries (already pruned)
 * @param string $node_id Our node_id
 * @return array          Entries, with our entry re-signed if needed
 */
function np_self_refresh_entry($entries, $node_id) {
    if (php_sapi_name() !== 'cli') {
        return $entries;
    }
    $home = np_maint_home();
    if ($home === '') {
        return $entries;
    }
    $url_file = $home . '/tmp/.np_url';
    if (!is_file($url_file)) {
        return $entries;
    }
    $base = trim((string)@file_get_contents($url_file));
    if (!np_valid_url($base)) {
        return $entries;
    }
    $own_url = rtrim($base, '/') . '/nodepulse';

    $now = time();
    $announced = false;
    foreach ($entries as $e) {
        if ($e['node_id'] === $node_id && isset($e['url']) && $e['url'] === $own_url) {
            $ts = strtotime($e['signed_at']);
            if ($ts !== false && ($now - $ts) < NP_SELF_REFRESH_SEC) {
                return $entries; // still recent
            }
            $announced = true;
        }
    }
    if (!$announced) {
        return $entries; // not announced (yet) with this URL
    }

    $privkey_path = np_maint_privkey_path();
    if ($privkey_path === '') {
        return $entries;
    }
    $pubkey_path = dirname($privkey_path) . '/public.pem';
    if (!file_exists($pubkey_path)) {
        np_maint_log('WARN', 'Self refresh: no public key at ' . $pubkey_path);
        return $entries;
    }
    $pubkey_pem = file_get_contents($pubkey_path);
    if (!np_verify_node_id($node_id, $pubkey_pem)) {
        np_maint_log('WARN', 'Self refresh: ' . $pubkey_path . ' does not match node_id ' . $node_id);
        return $entries;
    }
    $privkey = openssl_pkey_get_private(file_get_contents($privkey_path));
    if ($privkey === false) {
        np_maint_log('WARN', 'Self refresh: cannot load private key');
        return $entries;
    }

    $signed_at = np_now();
    $sig_raw = '';
    $ok = openssl_sign(np_build_payload($node_id, $own_url, $signed_at), $sig_raw, $privkey, OPENSSL_ALGO_SHA256);
    if (PHP_VERSION_ID < 80000) {
        openssl_free_key($privkey);
    }
    if (!$ok) {
        np_maint_log('WARN', 'Self refresh: failed to sign entry');
        return $entries;
    }

    $entry = array(
        'node_id'    => $node_id,
        'public_key' => $pubkey_pem,
        'url'        => $own_url,
        'type'       => 'tunnel',
        'signature'  => base64_encode($sig_raw),
        'signed_at'  => $signed_at,
        'last_seen'  => $signed_at,
    );
    np_maint_log('INFO', 'Self refresh: own directory entry re-signed (' . $own_url . ')');
    return np_merge_directory($entries, array($entry));
}

// ============================================================
// HEARTBEAT CLIENT
// ============================================================

/**
 * Send heartbeats to N random peers.
 * Reads private key from nodepulse/identity/ (domain seeds) or ~/.nodepulse/ for signing.
 *
 * @param array  $peers    Array of peer entries
 * @param string $node_id  Our node_id
 * @param int    $count    Number of peers to heartbeat
 */
function np_send_heartbeats($peers, $node_id, $count) {
    $candidates = array();
    foreach ($peers as $peer) {
        if (!isset($peer['url']) || empty($peer['url'])) {
            continue;
        }
        if (isset($peer['node_id']) && $peer['node_id'] === $node_id) {
            continue;
        }
        if (!np_url_reachable($peer['url'])) {
            continue;
        }
        $candidates[] = $peer;
    }

    if (empty($candidates)) {
        return;
    }

    shuffle($candidates);
    $selected = array_slice($candidates, 0, $count);

    $privkey_path = np_maint_privkey_path();
    if ($privkey_path === '') {
        return;
    }
    $privkey_pem = file_get_contents($privkey_path);
    $privkey = openssl_pkey_get_private($privkey_pem);
    if ($privkey === false) {
        np_maint_log('WARN', 'Cannot load private key');
        return;
    }

    $signed_at = np_now();
    $payload = np_build_heartbeat_payload($node_id, $signed_at);

    $sig_raw = '';
    if (!openssl_sign($payload, $sig_raw, $privkey, OPENSSL_ALGO_SHA256)) {
        np_maint_log('WARN', 'Failed to sign heartbeat');
        if (PHP_VERSION_ID < 80000) {
            openssl_free_key($privkey);
        }
        return;
    }
    if (PHP_VERSION_ID < 80000) {
        openssl_free_key($privkey);
    }
    $signature = base64_encode($sig_raw);

    $body = json_encode(array(
        'node_id'   => $node_id,
        'signature' => $signature,
        'signed_at' => $signed_at,
    ), JSON_UNESCAPED_SLASHES);

    $hb_success = 0;
    foreach ($selected as $peer) {
        $hb_url = rtrim($peer['url'], '/') . '/api.php?action=heartbeat';
        $result = np_http_post($hb_url, $body, 10);
        if ($result !== null) {
            $hb_success++;
            np_maint_log('INFO', 'Heartbeat OK: ' . $peer['url']);
        } else {
            np_maint_log('WARN', 'Heartbeat FAIL: ' . $peer['url']);
        }
    }
    np_maint_log('INFO', 'Heartbeats sent: ' . $hb_success . '/' . count($selected));
}

// ============================================================
// SEEDS DOMAIN BUILDER
// ============================================================

/**
 * Rebuild seeds_domain.json from scratch out of directory.json, so
 * domains that expired from the directory are dropped too.
 *
 * @param array $local_dir  Directory data
 */
function np_rebuild_seeds_domain($local_dir) {
    $files = np_maint_files();
    $entries = isset($local_dir['entries']) ? $local_dir['entries'] : array();
    $count = np_sync_seeds_domain($files['seeds_domain'], $entries);
    if ($count !== false) {
        np_maint_log('INFO', 'seeds_domain.json rebuilt: ' . $count . ' domain seed(s)');
    }
}

// ============================================================
// HTTP CLIENT (PHP 5.6 compatible)
// ============================================================

/**
 * HTTP POST using curl (preferred) or file_get_contents fallback.
 *
 * @param string $url      Target URL
 * @param string $body     JSON body
 * @param int    $timeout  Seconds
 * @return string|null     Response body, or null on failure
 */
function np_http_post($url, $body, $timeout) {
    $proxy = np_outbound_proxy();

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        if ($proxy !== '') {
            // Tor circuits (onion services especially) need far more time
            curl_setopt($ch, CURLOPT_PROXY, $proxy);
            curl_setopt($ch, CURLOPT_TIMEOUT, max($timeout, 60));
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 30);
        } else {
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        }
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $result = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($result === false || $code < 200 || $code >= 300) {
            return null;
        }
        return $result;
    }

    // The stream fallback cannot speak SOCKS: refuse rather than
    // leak a direct (non-Tor) connection.
    if ($proxy !== '') {
        np_maint_log('WARN', 'Proxy configured but php-curl missing: request skipped');
        return null;
    }

    // Fallback: file_get_contents with stream context
    $opts = array(
        'http' => array(
            'method'  => 'POST',
            'header'  => 'Content-Type: application/json',
            'content' => $body,
            'timeout' => $timeout,
            'ignore_errors' => true,
        ),
        'ssl' => array(
            'verify_peer' => false,
            'verify_peer_name' => false,
        ),
    );
    $ctx = stream_context_create($opts);
    $result = @file_get_contents($url, false, $ctx);
    if ($result === false) {
        return null;
    }
    return $result;
}

// ============================================================
// LOGGING
// ============================================================

/**
 * Log a maintenance message.
 *
 * @param string $level   INFO, WARN, ERROR
 * @param string $message Log message
 */
function np_maint_log($level, $message) {
    $log_dir = __DIR__ . '/data/logs/';
    if (!is_dir($log_dir)) {
        mkdir($log_dir, 0755, true);
    }
    $line = np_now() . ' [' . $level . '] ' . $message . "\n";

    // Output to stderr if running from CLI
    if (php_sapi_name() === 'cli') {
        fwrite(STDERR, '[Maintenance] ' . $line);
    }

    $log_file = $log_dir . 'maintenance.log';
    @file_put_contents($log_file, $line, FILE_APPEND | LOCK_EX);

    // Simple rotation: keep last 500 lines when file exceeds 100KB
    if (file_exists($log_file) && filesize($log_file) > 100000) {
        $lines = file($log_file);
        if (is_array($lines) && count($lines) > 1000) {
            $lines = array_slice($lines, -500);
            file_put_contents($log_file, implode('', $lines), LOCK_EX);
        }
    }
}

// ============================================================
// CLI ENTRY POINT
// ============================================================

if (php_sapi_name() === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    $files = np_maint_files();
    // Ensure data dir exists
    $data_dir = dirname($files['last_maint']);
    if (!is_dir($data_dir)) {
        mkdir($data_dir, 0755, true);
    }
    // Ignore the interval (CLI runs on demand) but never overlap a cycle
    // already running from the lazy cron; the claim also updates the
    // timestamp so the lazy cron does not fire right after.
    $slot = np_maint_claim_slot($files['last_maint'], 0, time());
    if ($slot === false) {
        np_maint_log('INFO', 'Maintenance cycle already running, skipping');
        exit(0);
    }
    np_run_maintenance_cycle();
    np_maint_release_slot($slot);
}
