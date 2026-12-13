<?php
/*
 * "Continue with Google" settings. PRIVATE: never share or publish this file.
 *
 * The keys below are from an OAuth client of type "TVs and Limited Input devices"
 * (Google Cloud Console → APIs & Services → Credentials). That type is needed while
 * the site runs on an http:// IP address: customers enter a code at google.com/device.
 * If the shop moves to an https domain, a "Web application" client can be used instead,
 * with redirect URI https://your-domain/actions/google_callback_action.php
 *
 * Empty values switch the Google button off.
 */
define('GOOGLE_CLIENT_ID_VALUE', '********');
define('GOOGLE_CLIENT_SECRET_VALUE', '********');

// Optional: the exact redirect URI registered with Google, if it differs from the automatic one.
define('GOOGLE_REDIRECT_URI_VALUE', '');
