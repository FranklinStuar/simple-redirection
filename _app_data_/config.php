<?php
/*
 * ─────────────────────────────────────────────────────────────────────────────
 * Redirect Manager — Configuration
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * PASSWORD
 *   La contraseña NO se guarda aquí. Vive en _app_data_/.env (PASSWORD_HASH).
 *   Ver _app_data_/.env.example para instrucciones.
 *
 * FALLBACK_URL
 *   Todas las URLs que no coincidan con ninguna regla se redirigen aquí (301).
 *   Cambiar al home del nuevo dominio antes de subir al servidor.
 * ─────────────────────────────────────────────────────────────────────────────
 */
return [
    'fallback_url'  => 'https://example.com', // ← CHANGE to your new domain
    'fallback_code' => 301,
];
