<?php
/*
 * Email settings for order confirmations and tracking updates.
 * Leave INRI_MAIL_FROM_VALUE empty to switch emails off: orders and tracking
 * still work, customers just won't be emailed.
 *
 * RECOMMENDED: send through a Gmail account (works on most servers)
 *   1. In the Google account, turn on 2-Step Verification.
 *   2. Go to https://myaccount.google.com/apppasswords and create an app password.
 *   3. Fill in:
 *        INRI_MAIL_FROM_VALUE      = the Gmail address
 *        INRI_SMTP_HOST_VALUE      = 'smtp.gmail.com'
 *        INRI_SMTP_PORT_VALUE      = '465'
 *        INRI_SMTP_USERNAME_VALUE  = the Gmail address
 *        INRI_SMTP_PASSWORD_VALUE  = the 16-letter app password (no spaces)
 *
 * Without SMTP settings the site falls back to the server's own mail() function,
 * which only works if your host has configured outgoing mail.
 *
 * Keep this file private: it contains a password.
 */
define('INRI_MAIL_FROM_VALUE', '1nriglobal@gmail.com');
define('INRI_MAIL_FROM_NAME_VALUE', '1NRI Worldwide');
define('INRI_MAIL_REPLY_TO_VALUE', '1nriglobal@gmail.com');

define('INRI_SMTP_HOST_VALUE', 'smtp.gmail.com');
define('INRI_SMTP_PORT_VALUE', '465');
define('INRI_SMTP_USERNAME_VALUE', '1nriglobal@gmail.com');
define('INRI_SMTP_PASSWORD_VALUE', '********');
