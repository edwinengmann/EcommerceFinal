<?php
/*
 * Paystack settings.
 *
 * Get your keys from the Paystack dashboard:
 *   Settings -> API Keys & Webhooks
 * While testing, use the TEST keys (they start with sk_test_ and pk_test_).
 * When you go live, swap them for the LIVE keys (sk_live_ / pk_live_).
 *
 * Never share the secret key or commit it anywhere public.
 */

// Secret key (server side only) — starts with sk_test_ in test mode.
define('PAYSTACK_SECRET_KEY_VALUE', '********');

// Public key — starts with pk_test_ in test mode.
define('PAYSTACK_PUBLIC_KEY_VALUE', '********');

// Full web address of the live site, with no trailing slash,
// e.g. https://www.example.com or https://example.com/Inri
// Plain http is only allowed with TEST keys; live keys need an https address.
define('APP_BASE_URL_VALUE', 'http://169.239.251.102:442/~edwin.engmann/ecomlab/Inri');
