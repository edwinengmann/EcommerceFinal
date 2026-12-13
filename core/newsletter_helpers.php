<?php
/*
 * Newsletter: subscribers, campaigns and batch sending through the site's
 * own email settings (core/mail_config.php).
 *
 * Gmail allows roughly 500 emails a day, shared with order emails, so
 * campaigns are sent in small batches with a daily newsletter cap
 * (INRI_NEWSLETTER_DAILY_LIMIT, default 400). Anything over the cap waits
 * and is sent when the admin presses "Continue sending" the next day.
 */
require_once __DIR__ . '/core.php';
require_once __DIR__ . '/mail_helpers.php';
require_once __DIR__ . '/tracking_helpers.php';
require_once __DIR__ . '/image_upload.php';

const NEWSLETTER_BATCH_SIZE = 8;

function newsletter_daily_limit()
{
    $value = (int) inri_mail_setting('INRI_NEWSLETTER_DAILY_LIMIT');
    return $value > 0 ? min($value, 2000) : 400;
}

/**
 * Creates the newsletter tables when they are missing.
 * Call it before starting a transaction: CREATE commits implicitly.
 */
function newsletter_ensure_schema($connection)
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $connection->query(
            "CREATE TABLE IF NOT EXISTS inri_newsletter_subscribers (
                subscriber_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(191) NOT NULL,
                customer_id INT UNSIGNED DEFAULT NULL,
                status ENUM('subscribed','unsubscribed') NOT NULL DEFAULT 'subscribed',
                unsubscribe_token CHAR(40) NOT NULL,
                source VARCHAR(30) DEFAULT NULL,
                subscribed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                unsubscribed_at DATETIME DEFAULT NULL,
                UNIQUE KEY uq_inri_newsletter_email (email),
                UNIQUE KEY uq_inri_newsletter_token (unsubscribe_token),
                INDEX idx_inri_newsletter_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $connection->query(
            "CREATE TABLE IF NOT EXISTS inri_newsletter_campaigns (
                campaign_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                subject VARCHAR(150) NOT NULL,
                preview_text VARCHAR(200) DEFAULT NULL,
                heading VARCHAR(150) DEFAULT NULL,
                body TEXT NOT NULL,
                image_url VARCHAR(255) DEFAULT NULL,
                button_label VARCHAR(40) DEFAULT NULL,
                button_url VARCHAR(255) DEFAULT NULL,
                status ENUM('draft','sending','sent') NOT NULL DEFAULT 'draft',
                created_by INT UNSIGNED DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                started_at DATETIME DEFAULT NULL,
                finished_at DATETIME DEFAULT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $connection->query(
            "CREATE TABLE IF NOT EXISTS inri_newsletter_sends (
                campaign_id INT UNSIGNED NOT NULL,
                subscriber_id INT UNSIGNED NOT NULL,
                status ENUM('pending','sending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
                claim_token CHAR(16) DEFAULT NULL,
                claimed_at DATETIME DEFAULT NULL,
                sent_at DATETIME DEFAULT NULL,
                PRIMARY KEY (campaign_id, subscriber_id),
                INDEX idx_inri_newsletter_sends_status (campaign_id, status),
                INDEX idx_inri_newsletter_sends_sent (sent_at),
                CONSTRAINT fk_inri_newsletter_sends_campaign FOREIGN KEY (campaign_id)
                    REFERENCES inri_newsletter_campaigns(campaign_id) ON DELETE CASCADE,
                CONSTRAINT fk_inri_newsletter_sends_subscriber FOREIGN KEY (subscriber_id)
                    REFERENCES inri_newsletter_subscribers(subscriber_id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        // Deleted sent newsletters are hidden, not erased, so today's send count
        // (used for the Gmail daily limit) stays correct.
        // 'images' holds uploaded photos (a JSON list of paths).
        $existingColumns = [];
        $columns = $connection->query(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inri_newsletter_campaigns'"
        );
        while ($columnRow = $columns->fetch_row()) {
            $existingColumns[$columnRow[0]] = true;
        }
        $columns->free();
        $missing = array_diff_key([
            'deleted_at' => 'ADD COLUMN deleted_at DATETIME DEFAULT NULL',
            'images' => 'ADD COLUMN images TEXT DEFAULT NULL',
        ], $existingColumns);
        if (count($missing) > 0) {
            $connection->query('ALTER TABLE inri_newsletter_campaigns ' . implode(', ', $missing));
        }
        $ready = true;
    } catch (mysqli_sql_exception $exception) {
        error_log('INRI newsletter schema could not be prepared: ' . $exception->getMessage());
        $ready = false;
    }
    return $ready;
}

function newsletter_normalise_email($email)
{
    $email = strtolower(trim((string) $email));
    if (strlen($email) > 191 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return null;
    }
    return $email;
}

function newsletter_new_token()
{
    return bin2hex(random_bytes(20));
}

/**
 * Adds (or re-subscribes) an email. Returns 'new', 'resubscribed' or 'existing'.
 */
function newsletter_subscribe($connection, $email, $customerId = null, $source = 'website')
{
    $email = newsletter_normalise_email($email);
    if ($email === null) {
        throw new InvalidArgumentException('Please enter a valid email address.');
    }
    $find = $connection->prepare('SELECT subscriber_id, status FROM inri_newsletter_subscribers WHERE email = ? LIMIT 1');
    $find->bind_param('s', $email);
    $find->execute();
    $find->bind_result($subscriberId, $status);
    $found = $find->fetch();
    $find->close();

    $customerId = $customerId === null ? null : (int) $customerId;
    if (!$found) {
        $token = newsletter_new_token();
        $insert = $connection->prepare(
            'INSERT INTO inri_newsletter_subscribers (email, customer_id, status, unsubscribe_token, source)
            VALUES (?, ?, \'subscribed\', ?, ?)'
        );
        $insert->bind_param('siss', $email, $customerId, $token, $source);
        $insert->execute();
        $insert->close();
        return 'new';
    }
    if ($status === 'subscribed') {
        return 'existing';
    }
    $update = $connection->prepare(
        'UPDATE inri_newsletter_subscribers
        SET status = \'subscribed\', unsubscribed_at = NULL, subscribed_at = CURRENT_TIMESTAMP,
            customer_id = COALESCE(customer_id, ?)
        WHERE subscriber_id = ?'
    );
    $update->bind_param('ii', $customerId, $subscriberId);
    $update->execute();
    $update->close();
    return 'resubscribed';
}

/** Returns ['subscriber_id','email','status'] for a token, or null. */
function newsletter_find_by_token($connection, $token)
{
    if (!is_string($token) || !preg_match('/\A[a-f0-9]{40}\z/', $token)) {
        return null;
    }
    $find = $connection->prepare(
        'SELECT subscriber_id, email, status FROM inri_newsletter_subscribers WHERE unsubscribe_token = ? LIMIT 1'
    );
    $find->bind_param('s', $token);
    $find->execute();
    $find->bind_result($subscriberId, $email, $status);
    $row = $find->fetch() ? ['subscriber_id' => (int) $subscriberId, 'email' => $email, 'status' => $status] : null;
    $find->close();
    return $row;
}

function newsletter_unsubscribe_id($connection, $subscriberId)
{
    $subscriberId = (int) $subscriberId;
    $update = $connection->prepare(
        'UPDATE inri_newsletter_subscribers
        SET status = \'unsubscribed\', unsubscribed_at = NOW()
        WHERE subscriber_id = ? AND status = \'subscribed\''
    );
    $update->bind_param('i', $subscriberId);
    $update->execute();
    $update->close();
    // Anything still waiting for this person is dropped.
    $skip = $connection->prepare(
        'UPDATE inri_newsletter_sends SET status = \'skipped\'
        WHERE subscriber_id = ? AND status IN (\'pending\', \'sending\')'
    );
    $skip->bind_param('i', $subscriberId);
    $skip->execute();
    $skip->close();
}

/* ---------------------------- This visitor ---------------------------- */

const NEWSLETTER_COOKIE = 'inri_newsletter';

/**
 * Remembers for this login session that the visitor subscribed.
 * No long-lived cookie: after logging out the sign-up box is shown empty again.
 */
function newsletter_remember_subscribed($email)
{
    $_SESSION['newsletter_subscribed'] = (string) $email;
    newsletter_clear_old_cookie();
}

/** Removes the year-long cookie older versions of the site set. */
function newsletter_clear_old_cookie()
{
    if (isset($_COOKIE[NEWSLETTER_COOKIE]) && !headers_sent()) {
        setcookie(NEWSLETTER_COOKIE, '', time() - 3600, '/', '', false, true);
    }
}

function newsletter_forget_subscribed()
{
    unset($_SESSION['newsletter_subscribed']);
    if (!headers_sent()) {
        setcookie(NEWSLETTER_COOKIE, '', time() - 3600, '/', '', false, true);
    }
}

/**
 * True only for a signed-in customer whose own email is subscribed.
 * Visitors who are not signed in always see the empty sign-up form.
 */
function newsletter_visitor_is_subscribed($connection = null)
{
    newsletter_clear_old_cookie();
    if (!is_logged_in() || empty($_SESSION['email'])) {
        return false;
    }
    $email = newsletter_normalise_email($_SESSION['email']);
    if ($email === null) {
        return false;
    }
    if ($connection !== null) {
        $find = $connection->prepare(
            "SELECT 1 FROM inri_newsletter_subscribers WHERE email = ? AND status = 'subscribed' LIMIT 1"
        );
        $find->bind_param('s', $email);
        $find->execute();
        $find->bind_result($one);
        $subscribed = (bool) $find->fetch();
        $find->close();
        return $subscribed;
    }
    // Database unavailable: trust only a subscription made for this same account in this session.
    return isset($_SESSION['newsletter_subscribed'])
        && newsletter_normalise_email($_SESSION['newsletter_subscribed']) === $email;
}

function newsletter_unsubscribe_url($token)
{
    return tracking_absolute_url('views/unsubscribe.php?token=' . rawurlencode($token));
}

function newsletter_counts($connection)
{
    $counts = ['subscribed' => 0, 'unsubscribed' => 0];
    $result = $connection->query('SELECT status, COUNT(*) FROM inri_newsletter_subscribers GROUP BY status');
    while ($row = $result->fetch_row()) {
        $counts[$row[0]] = (int) $row[1];
    }
    $result->free();
    return $counts;
}

/** Newsletter emails sent in the last 24 hours (for the daily cap). */
function newsletter_sent_last_day($connection)
{
    $result = $connection->query(
        "SELECT COUNT(*) FROM inri_newsletter_sends
        WHERE status IN ('sent', 'failed') AND sent_at >= (NOW() - INTERVAL 1 DAY)"
    );
    $row = $result->fetch_row();
    $result->free();
    return (int) $row[0];
}

function newsletter_campaign($connection, $campaignId)
{
    $campaignId = (int) $campaignId;
    $statement = $connection->prepare(
        'SELECT campaign_id, subject, preview_text, heading, body, image_url, button_label, button_url,
            status, created_at, started_at, finished_at, images
        FROM inri_newsletter_campaigns WHERE campaign_id = ? AND deleted_at IS NULL LIMIT 1'
    );
    $statement->bind_param('i', $campaignId);
    $statement->execute();
    $statement->bind_result($id, $subject, $preview, $heading, $body, $imageUrl, $buttonLabel, $buttonUrl, $status, $createdAt, $startedAt, $finishedAt, $imagesJson);
    $campaign = null;
    if ($statement->fetch()) {
        $campaign = [
            'campaign_id' => (int) $id,
            'subject' => $subject,
            'preview_text' => (string) $preview,
            'heading' => (string) $heading,
            'body' => $body,
            'image_url' => (string) $imageUrl,
            'button_label' => (string) $buttonLabel,
            'button_url' => (string) $buttonUrl,
            'status' => $status,
            'created_at' => $createdAt,
            'started_at' => $startedAt,
            'finished_at' => $finishedAt,
            'images' => newsletter_decode_images($imagesJson),
        ];
    }
    $statement->close();
    return $campaign;
}

/** Progress counts for one campaign: pending, sending, sent, failed, skipped, total. */
function newsletter_campaign_progress($connection, $campaignId)
{
    $campaignId = (int) $campaignId;
    $progress = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'total' => 0];
    $statement = $connection->prepare(
        'SELECT status, COUNT(*) FROM inri_newsletter_sends WHERE campaign_id = ? GROUP BY status'
    );
    $statement->bind_param('i', $campaignId);
    $statement->execute();
    $statement->bind_result($status, $count);
    while ($statement->fetch()) {
        $progress[$status] = (int) $count;
        $progress['total'] += (int) $count;
    }
    $statement->close();
    return $progress;
}

/* ---------------------------- Images ----------------------------------- */

const NEWSLETTER_MAX_IMAGES = 6;

/** Only paths the uploader created are accepted (no outside links, no "../"). */
function newsletter_valid_image_path($path)
{
    return is_string($path)
        && preg_match('~\Aimages/(?:gallery/|products/)?newsletter/[a-f0-9]{32}\.(jpg|png|webp)\z~', $path) === 1;
}

/**
 * Saves one newsletter photo. Tries images/newsletter first, then a "newsletter"
 * folder inside images/gallery or images/products: those folders belong to the
 * web server, so it can always create a folder there even when it may not create
 * one directly under images/ (the cause of "could not be saved on the server").
 */
function newsletter_save_image_upload($upload)
{
    $lastError = null;
    foreach (['newsletter', 'gallery/newsletter', 'products/newsletter'] as $directory) {
        try {
            return save_store_image_upload($upload, $directory);
        } catch (InvalidArgumentException $badPhoto) {
            throw $badPhoto; // Wrong type or too big: no other folder will help.
        } catch (RuntimeException $folderProblem) {
            $lastError = $folderProblem;
        }
    }
    throw $lastError ?? new RuntimeException('The image could not be saved.');
}

function newsletter_decode_images($json)
{
    $list = json_decode((string) $json, true);
    if (!is_array($list)) {
        return [];
    }
    return array_values(array_filter($list, 'newsletter_valid_image_path'));
}

/** Removes an uploaded newsletter photo from disk (drafts only: sent emails still link to theirs). */
function newsletter_delete_image_file($path)
{
    if (newsletter_valid_image_path($path)) {
        $file = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

/** $_FILES['images'] (a multiple upload) as a list of single-file arrays. */
function newsletter_uploaded_files($field)
{
    if (!isset($_FILES[$field]['name']) || !is_array($_FILES[$field]['name'])) {
        return [];
    }
    $files = [];
    foreach ($_FILES[$field]['name'] as $index => $name) {
        if (($_FILES[$field]['error'][$index] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $files[] = [
            'name' => $name,
            'type' => $_FILES[$field]['type'][$index] ?? '',
            'tmp_name' => $_FILES[$field]['tmp_name'][$index] ?? '',
            'error' => $_FILES[$field]['error'][$index] ?? UPLOAD_ERR_NO_FILE,
            'size' => $_FILES[$field]['size'][$index] ?? 0,
        ];
    }
    return $files;
}

/* ---------------------------- Email content ---------------------------- */

function newsletter_email_html(array $campaign, $unsubscribeUrl)
{
    $e = static function ($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    };
    $paragraphs = preg_split('/\R{2,}/u', trim((string) $campaign['body']));
    $bodyHtml = '';
    foreach ($paragraphs as $paragraph) {
        if (trim($paragraph) !== '') {
            $bodyHtml .= '<p style="margin:0 0 16px;font-size:15px;line-height:1.7;color:#3a3734;">' . nl2br($e(trim($paragraph))) . '</p>';
        }
    }
    $preview = $campaign['preview_text'] !== '' ? $campaign['preview_text'] : mb_substr(preg_replace('/\s+/u', ' ', strip_tags((string) $campaign['body'])), 0, 140);
    $shopUrl = tracking_absolute_url('index.php');
    $photoUrls = [];
    if ($campaign['image_url'] !== '') {
        $photoUrls[] = $campaign['image_url'];
    }
    foreach ($campaign['images'] ?? [] as $path) {
        if (newsletter_valid_image_path($path)) {
            $photoUrls[] = tracking_absolute_url($path);
        }
    }
    $photoRow = static function ($url, $padding) use ($e) {
        return '<tr><td style="padding:' . $padding . ';"><img src="' . $e($url) . '" alt="" width="600" style="display:block;width:100%;max-width:600px;height:auto;border:0;"></td></tr>';
    };
    $topPhoto = count($photoUrls) > 0 ? $photoRow($photoUrls[0], '18px 0 0') : '';
    $morePhotos = '';
    foreach (array_slice($photoUrls, 1) as $url) {
        $morePhotos .= $photoRow($url, '0 32px 16px');
    }

    return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $e($campaign['subject']) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f4f2ef;font-family:Helvetica,Arial,sans-serif;color:#111;">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;font-size:1px;line-height:1px;color:#f4f2ef;">' . $e($preview) . str_repeat('&#8204;&nbsp;', 40) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f2ef;padding:28px 12px;"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;">'
        . '<tr><td style="padding:28px 32px 8px;text-align:center;font-size:20px;letter-spacing:6px;font-weight:600;"><a href="' . $e($shopUrl) . '" style="color:#111;text-decoration:none;">1NRI</a></td></tr>'
        . $topPhoto
        . ($campaign['heading'] !== '' ? '<tr><td style="padding:24px 32px 4px;text-align:center;font-size:20px;letter-spacing:2px;">' . $e($campaign['heading']) . '</td></tr>' : '')
        . '<tr><td style="padding:16px 32px 8px;">' . $bodyHtml . '</td></tr>'
        . $morePhotos
        . ($campaign['button_label'] !== '' && $campaign['button_url'] !== ''
            ? '<tr><td align="center" style="padding:4px 32px 28px;"><a href="' . $e($campaign['button_url']) . '" style="display:inline-block;background:#111;color:#fff;text-decoration:none;padding:14px 26px;font-size:12px;letter-spacing:2px;">' . $e(strtoupper($campaign['button_label'])) . '</a></td></tr>'
            : '')
        . '<tr><td style="padding:18px 32px;border-top:1px solid #eee;text-align:center;font-size:11px;line-height:1.7;color:#8a857f;">'
        . 'You are receiving this because you subscribed to the 1NRI Worldwide newsletter.<br>'
        . '<a href="' . $e($unsubscribeUrl) . '" style="color:#8a857f;">Unsubscribe</a></td></tr>'
        . '</table></td></tr></table></body></html>';
}

function newsletter_email_text(array $campaign, $unsubscribeUrl)
{
    $text = ($campaign['heading'] !== '' ? strtoupper($campaign['heading']) . "\r\n\r\n" : '')
        . trim((string) $campaign['body']) . "\r\n";
    if ($campaign['button_label'] !== '' && $campaign['button_url'] !== '') {
        $text .= "\r\n" . $campaign['button_label'] . ': ' . $campaign['button_url'] . "\r\n";
    }
    return $text . "\r\n--\r\nYou are receiving this because you subscribed to the 1NRI Worldwide newsletter.\r\nUnsubscribe: " . $unsubscribeUrl . "\r\n";
}

function newsletter_send_one(array $campaign, $email, $token)
{
    $unsubscribeUrl = newsletter_unsubscribe_url($token);
    return inri_send_mail(
        $email,
        $campaign['subject'],
        newsletter_email_html($campaign, $unsubscribeUrl),
        newsletter_email_text($campaign, $unsubscribeUrl),
        [
            'List-Unsubscribe' => '<' . $unsubscribeUrl . '>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]
    );
}

function newsletter_send_welcome($email, $token)
{
    $campaign = [
        'subject' => 'Welcome to the 1NRI newsletter',
        'preview_text' => 'You are on the list for new drops, pop-ups and offers.',
        'heading' => "YOU'RE ON THE LIST",
        'body' => "Thank you for subscribing to 1NRI Worldwide.\n\nYou will be the first to hear about new collections, pop-up events and exclusive offers.",
        'image_url' => '',
        'images' => [],
        'button_label' => 'Shop the collection',
        'button_url' => tracking_absolute_url('views/all_products.php'),
    ];
    return newsletter_send_one($campaign, $email, $token);
}

/* ---------------------------- Sending ---------------------------------- */

/** Queues every current subscriber for a draft campaign and marks it as sending. */
function newsletter_start_campaign($connection, $campaignId)
{
    $campaignId = (int) $campaignId;
    $connection->begin_transaction();
    try {
        $lock = $connection->prepare('SELECT status FROM inri_newsletter_campaigns WHERE campaign_id = ? FOR UPDATE');
        $lock->bind_param('i', $campaignId);
        $lock->execute();
        $lock->bind_result($status);
        $found = $lock->fetch();
        $lock->close();
        if (!$found) {
            throw new InvalidArgumentException('That campaign could not be found.');
        }
        if ($status !== 'draft') {
            throw new InvalidArgumentException('This campaign has already been started.');
        }
        $queue = $connection->prepare(
            "INSERT IGNORE INTO inri_newsletter_sends (campaign_id, subscriber_id, status)
            SELECT ?, subscriber_id, 'pending' FROM inri_newsletter_subscribers WHERE status = 'subscribed'"
        );
        $queue->bind_param('i', $campaignId);
        $queue->execute();
        $queued = $queue->affected_rows;
        $queue->close();
        if ($queued < 1) {
            throw new InvalidArgumentException('There are no subscribers to send to yet.');
        }
        $update = $connection->prepare(
            "UPDATE inri_newsletter_campaigns SET status = 'sending', started_at = NOW() WHERE campaign_id = ?"
        );
        $update->bind_param('i', $campaignId);
        $update->execute();
        $update->close();
        $connection->commit();
        return $queued;
    } catch (Throwable $exception) {
        $connection->rollback();
        throw $exception;
    }
}

/**
 * Sends the next small batch of a campaign.
 * Returns ['state' => sending|done|limit, 'sent' => n, 'failed' => n, 'progress' => [...], 'remaining_today' => n].
 */
function newsletter_send_batch($connection, $campaignId)
{
    $campaignId = (int) $campaignId;
    $campaign = newsletter_campaign($connection, $campaignId);
    if ($campaign === null) {
        throw new InvalidArgumentException('That campaign could not be found.');
    }
    if ($campaign['status'] === 'draft') {
        throw new InvalidArgumentException('Start the campaign first.');
    }

    // Rows stuck in "sending" for 10+ minutes (e.g. a closed tab) go back in the queue.
    $reset = $connection->prepare(
        "UPDATE inri_newsletter_sends SET status = 'pending', claim_token = NULL
        WHERE campaign_id = ? AND status = 'sending' AND claimed_at < (NOW() - INTERVAL 10 MINUTE)"
    );
    $reset->bind_param('i', $campaignId);
    $reset->execute();
    $reset->close();

    $remainingToday = max(0, newsletter_daily_limit() - newsletter_sent_last_day($connection));
    $batchSize = min(NEWSLETTER_BATCH_SIZE, $remainingToday);
    $sent = 0;
    $failed = 0;

    if ($batchSize > 0) {
        // Claim rows first so two open admin tabs never email the same person twice.
        $claim = bin2hex(random_bytes(8));
        $claimStatement = $connection->prepare(
            "UPDATE inri_newsletter_sends SET status = 'sending', claim_token = ?, claimed_at = NOW()
            WHERE campaign_id = ? AND status = 'pending'
            ORDER BY subscriber_id LIMIT " . (int) $batchSize
        );
        $claimStatement->bind_param('si', $claim, $campaignId);
        $claimStatement->execute();
        $claimStatement->close();

        $recipients = [];
        $select = $connection->prepare(
            "SELECT s.subscriber_id, sub.email, sub.unsubscribe_token, sub.status
            FROM inri_newsletter_sends s
            INNER JOIN inri_newsletter_subscribers sub ON sub.subscriber_id = s.subscriber_id
            WHERE s.campaign_id = ? AND s.claim_token = ?"
        );
        $select->bind_param('is', $campaignId, $claim);
        $select->execute();
        $select->bind_result($subscriberId, $email, $token, $subscriberStatus);
        while ($select->fetch()) {
            $recipients[] = [(int) $subscriberId, $email, $token, $subscriberStatus];
        }
        $select->close();

        $mark = $connection->prepare(
            'UPDATE inri_newsletter_sends SET status = ?, sent_at = ?, claim_token = NULL
            WHERE campaign_id = ? AND subscriber_id = ?'
        );
        foreach ($recipients as $recipient) {
            list($subscriberId, $email, $token, $subscriberStatus) = $recipient;
            if ($subscriberStatus !== 'subscribed') {
                $status = 'skipped';
                $sentAt = null;
            } else {
                $ok = newsletter_send_one($campaign, $email, $token);
                $status = $ok ? 'sent' : 'failed';
                $sentAt = date('Y-m-d H:i:s');
                $ok ? $sent++ : $failed++;
            }
            $mark->bind_param('ssii', $status, $sentAt, $campaignId, $subscriberId);
            $mark->execute();
        }
        $mark->close();
    }

    $progress = newsletter_campaign_progress($connection, $campaignId);
    $state = 'sending';
    if ($progress['pending'] === 0 && $progress['sending'] === 0) {
        $state = 'done';
        $finish = $connection->prepare(
            "UPDATE inri_newsletter_campaigns SET status = 'sent', finished_at = COALESCE(finished_at, NOW())
            WHERE campaign_id = ?"
        );
        $finish->bind_param('i', $campaignId);
        $finish->execute();
        $finish->close();
    } elseif ($batchSize === 0 || $remainingToday - $sent - $failed <= 0) {
        $state = 'limit';
    }

    return [
        'state' => $state,
        'sent' => $sent,
        'failed' => $failed,
        'progress' => $progress,
        'remaining_today' => max(0, newsletter_daily_limit() - newsletter_sent_last_day($connection)),
    ];
}
