<?php
/*
 * ─────────────────────────────────────────────────────────────────────────────
 * Redirect Manager — Configuration
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * PASSWORD SETUP
 *   Leave PASSWORD_HASH empty to use the /connection/setup page on first visit.
 *   To set it manually, generate a hash and paste it here:
 *
 *     docker run --rm php:8.3-cli php -r "echo password_hash('YOUR_PASSWORD', PASSWORD_BCRYPT);"
 *
 * FALLBACK_URL
 *   All URLs that do NOT match any redirect rule will be sent here (301).
 *   Set this to the home page of your new domain before deploying.
 * ─────────────────────────────────────────────────────────────────────────────
 */
return [
    'password_hash' => '',                    // bcrypt hash — set via /connection/setup or manually
    'fallback_url'  => 'https://example.com', // ← CHANGE to your new domain
    'fallback_code' => 301,
];
