<?php
require_once __DIR__ . '/core.php';
if (is_file(__DIR__ . '/mail_config.php')) {
    require_once __DIR__ . '/mail_config.php';
}

function inri_mail_setting($name)
{
    $value = getenv($name);
    if (is_string($value) && trim($value) !== '') {
        return trim($value);
    }
    $constant = $name . '_VALUE';
    return defined($constant) && is_string(constant($constant)) ? trim(constant($constant)) : '';
}

function inri_mail_uses_smtp()
{
    return inri_mail_setting('INRI_SMTP_HOST') !== ''
        && inri_mail_setting('INRI_SMTP_USERNAME') !== ''
        && inri_mail_setting('INRI_SMTP_PASSWORD') !== '';
}

function inri_mail_is_configured()
{
    $from = inri_mail_setting('INRI_MAIL_FROM');
    if ($from === '' || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
        return false;
    }
    return inri_mail_uses_smtp() || function_exists('mail');
}

/**
 * Sends an HTML email with a plain-text fallback.
 * Returns true when the message was accepted by the mail server.
 */
function inri_send_mail($recipient, $subject, $html, $text, array $extraHeaders = [])
{
    if (!inri_mail_is_configured()) {
        return false;
    }
    if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\r\n]/', $recipient . $subject)) {
        return false;
    }

    $from = inri_mail_setting('INRI_MAIL_FROM');
    $fromName = preg_replace('/[^\p{L}\p{N} .&\'-]/u', '', inri_mail_setting('INRI_MAIL_FROM_NAME')) ?: 'INRI';
    $replyTo = inri_mail_setting('INRI_MAIL_REPLY_TO');
    $boundary = 'inri_' . bin2hex(random_bytes(12));
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

    $headers = [
        'MIME-Version: 1.0',
        'From: =?UTF-8?B?' . base64_encode($fromName) . '?= <' . $from . '>',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
    ];
    if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL) !== false) {
        $headers[] = 'Reply-To: ' . $replyTo;
    }
    // Extra headers such as List-Unsubscribe (newsletters). Only "Name: value" lines.
    foreach ($extraHeaders as $name => $value) {
        if (preg_match('/\A[A-Za-z][A-Za-z0-9-]{1,40}\z/', (string) $name) && !preg_match('/[\r\n]/', (string) $value)) {
            $headers[] = $name . ': ' . $value;
        }
    }

    // Quoted-printable keeps the text readable to spam filters (base64 bodies score worse).
    $normalise = static function ($value) {
        return str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", (string) $value));
    };
    $body = '--' . $boundary . "\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
        . quoted_printable_encode($normalise($text)) . "\r\n"
        . '--' . $boundary . "\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
        . quoted_printable_encode($normalise($html)) . "\r\n"
        . '--' . $boundary . "--\r\n";

    if (inri_mail_uses_smtp()) {
        $fullHeaders = array_merge($headers, [
            'To: <' . $recipient . '>',
            'Subject: ' . $encodedSubject,
            'Date: ' . date('r'),
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . (substr(strrchr($from, '@'), 1) ?: 'inri.local') . '>',
        ]);
        $sent = inri_smtp_send($from, $recipient, implode("\r\n", $fullHeaders) . "\r\n\r\n" . $body);
    } else {
        $sent = @mail($recipient, $encodedSubject, $body, implode("\r\n", $headers), '-f' . $from);
        if (!$sent) {
            // Some hosts reject the -f parameter; try once without it.
            $sent = @mail($recipient, $encodedSubject, $body, implode("\r\n", $headers));
        }
    }

    if (!$sent) {
        error_log('INRI email to ' . $recipient . ' could not be sent: ' . $subject);
    }
    return $sent;
}

/**
 * Minimal SMTP client (SSL on 465, or STARTTLS on 587) with AUTH LOGIN.
 */
function inri_smtp_send($from, $recipient, $message)
{
    $host = inri_mail_setting('INRI_SMTP_HOST');
    $port = (int) (inri_mail_setting('INRI_SMTP_PORT') ?: 465);
    $username = inri_mail_setting('INRI_SMTP_USERNAME');
    $password = str_replace(' ', '', inri_mail_setting('INRI_SMTP_PASSWORD'));

    $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $address = ($port === 465 ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $socket = @stream_socket_client($address, $errorNumber, $errorText, 15, STREAM_CLIENT_CONNECT, $context);
    if ($socket === false) {
        error_log('INRI SMTP connection to ' . $host . ':' . $port . ' failed: ' . $errorText);
        return false;
    }
    stream_set_timeout($socket, 20);

    $read = static function () use ($socket) {
        $response = '';
        while (($line = fgets($socket, 515)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        return $response;
    };
    $command = static function ($text, array $expected) use ($socket, $read) {
        if ($text !== null) {
            fwrite($socket, $text . "\r\n");
        }
        $response = $read();
        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $expected, true)) {
            throw new RuntimeException('SMTP error after "' . strtok((string) $text, ' ') . '": ' . trim($response));
        }
        return $response;
    };

    try {
        $command(null, [220]);
        $hostname = gethostname() ?: 'localhost';
        $command('EHLO ' . $hostname, [250]);
        if ($port !== 465) {
            $command('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('SMTP STARTTLS failed.');
            }
            $command('EHLO ' . $hostname, [250]);
        }
        $command('AUTH LOGIN', [334]);
        $command(base64_encode($username), [334]);
        $command(base64_encode($password), [235]);
        $command('MAIL FROM:<' . $from . '>', [250]);
        $command('RCPT TO:<' . $recipient . '>', [250, 251]);
        $command('DATA', [354]);
        // Dot-stuffing: lines starting with "." must be doubled.
        $payload = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $message));
        $payload = str_replace("\n", "\r\n", $payload);
        $command($payload . "\r\n.", [250]);
        $command('QUIT', [221]);
        fclose($socket);
        return true;
    } catch (RuntimeException $exception) {
        error_log('INRI SMTP send failed: ' . $exception->getMessage());
        @fwrite($socket, "QUIT\r\n");
        fclose($socket);
        return false;
    }
}
