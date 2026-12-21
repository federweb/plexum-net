<?php
/**
 * Secure Notes — configuration (single source of truth for limits/options).
 * Read by api.php (validation) and index.php (renders the option chips).
 */
return [
    // Public notes (board + link-only)
    'max_title_length'    => 100,
    'max_body_length'     => 5000,
    'max_public_notes'    => 2000,

    // Expiration choices for public notes, seconds => label
    'expirations' => [
        120     => '2 min',
        600     => '10 min',
        3600    => '1 hour',
        21600   => '6 hours',
        43200   => '12 hours',
        86400   => '24 hours',
        604800  => '7 days',
    ],
    'default_expiration' => 86400,

    // View-limit choices for public notes; 0 = unlimited (until expiry)
    'view_limits'        => [1, 3, 10, 50, 0],
    'default_view_limit' => 10,

    // Private notes (zero-knowledge, client-side encrypted)
    'max_private_text_length' => 20000,
    'max_private_notes'       => 5000,
    'pbkdf2_iterations'       => 600000,   // OWASP 2023 recommendation for PBKDF2-SHA256
    'pbkdf2_max_iterations'   => 5000000,

    // Rate limits (per client IP, sliding windows)
    'rate_limit' => [
        'requests_per_minute' => 60,
        'requests_per_hour'   => 1000,
        'creates_per_minute'  => 10,
        'creates_per_hour'    => 60,
        'auth_failures'       => 10,     // wrong private-note passwords per IP ...
        'auth_window'         => 900,    // ... within 15 minutes
    ],

    // Per-note brute-force lock for private notes
    'note_max_failures' => 5,
    'note_lock_seconds' => 900,
];
