<?php
// NodePulse Desktop — redirect to noVNC.
// Uses an absolute Location header (PHP only rewrites relative URLs to http://host:8080/...).
// The scheme follows the transport that delivered the request:
//   cloudflared -> always adds X-Forwarded-Proto: https; strip any backend port
//   Tor onion   -> no X-Forwarded-Proto (tor forwards the raw HTTP request) -> http
//   direct      -> no X-Forwarded-Proto -> http, KEEP the port (localhost:8080)
// Never default to https: onion services are plain http and would break.
$fwd  = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null;
$host = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost';
if ($fwd === 'https' || $fwd === 'http') {
    $proto = $fwd;
    $host  = strtok($host, ':'); // strip :8080 (nginx backend port)
} else {
    $proto = 'http';
}
$qs = 'path=desktop/websockify&autoconnect=1&resize=scale&reconnect=1';
header("Location: {$proto}://{$host}/desktop/vnc.html?{$qs}", true, 302);
exit;
