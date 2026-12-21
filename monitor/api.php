<?php
header('Content-Type: application/json');
header('Cache-Control: no-cache');

// Shared lifetime rules (np_entry_is_fresh), same as the gossip merge
require dirname(__FILE__) . '/../nodepulse/verify.php';

$base = dirname(__FILE__) . '/../nodepulse/';

function np_read($path) {
    if (!file_exists($path)) return null;
    $raw = file_get_contents($path);
    if ($raw === false) return null;
    return json_decode($raw, true);
}

/**
 * Network seeds derived live from the signed directory (directory.json),
 * so a tunnel restart shows the new URL as soon as the directory carries it.
 * Same selection as before: tunnel entries only, fresh within ttl_hours,
 * last_seen taken from peers_online.json when available.
 */
function monitor_network_seeds(?array $directory, ?array $peers, ?array $config): array {
    $ttl_hours = (int)($config['ttl_hours'] ?? 24);
    $cutoff    = time() - $ttl_hours * 3600;
    $now       = time();

    $peer_last_seen = [];
    foreach ($peers['peers'] ?? [] as $p) {
        if (isset($p['node_id'], $p['last_seen'])) {
            $peer_last_seen[$p['node_id']] = $p['last_seen'];
        }
    }

    $seeds = [];
    foreach ($directory['entries'] ?? [] as $e) {
        if (!is_array($e) || empty($e['url']) || empty($e['node_id'])) continue;
        if (($e['type'] ?? 'tunnel') !== 'tunnel') continue;
        // Expired or future-dated entries are pruned network-wide: skip them
        if (!np_entry_is_fresh($e, $now)) continue;

        $last_seen = $peer_last_seen[$e['node_id']] ?? $e['last_seen'] ?? $e['signed_at'] ?? '';
        if ($last_seen === '' || strtotime($last_seen) < $cutoff) continue;

        $seeds[] = [
            'node_id'     => $e['node_id'],
            'url'         => $e['url'],
            'last_seen'   => $last_seen,
            'reliability' => 0.5,
        ];
    }

    usort($seeds, fn($a, $b) => strcmp($b['last_seen'], $a['last_seen']));

    return ['updated_at' => gmdate('Y-m-d\TH:i:s\Z'), 'seeds' => $seeds];
}

$directory   = np_read($base . 'directory.json');
$peers       = np_read($base . 'peers_online.json');
$node_config = np_read($base . 'node_config.json');

echo json_encode(array(
    'seeds_origin'  => np_read($base . 'seeds_origin.json'),
    'seeds_domain'  => np_read($base . 'seeds_domain.json'),
    'seeds_network' => monitor_network_seeds($directory, $peers, $node_config),
    'peers_online'  => $peers,
    'directory'     => $directory,
    'node_config'   => $node_config,
    'generated_at'  => gmdate('Y-m-d\TH:i:s\Z'),
));
