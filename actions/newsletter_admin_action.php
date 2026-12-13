<?php
require_once __DIR__ . '/../core/admin_helpers.php';
require_once __DIR__ . '/../core/newsletter_helpers.php';

$destination = 'views/admin/newsletter.php';
$intent = isset($_POST['intent']) && is_string($_POST['intent']) ? $_POST['intent'] : '';
$campaignId = isset($_POST['campaign_id']) ? (int) $_POST['campaign_id'] : 0;
if ($campaignId > 0) {
    $destination = 'views/admin/newsletter.php?campaign=' . $campaignId . '#campaign';
}
admin_require_post($destination);
unset($_SESSION['newsletter_compose']);

$readText = static function ($name, $maxLength, $multiline = false) {
    $value = isset($_POST[$name]) && is_string($_POST[$name]) ? trim($_POST[$name]) : '';
    $value = $multiline
        ? preg_replace('/[^\P{C}\n\t]/u', '', str_replace("\r\n", "\n", $value))
        : preg_replace('/[^\P{C}]/u', '', $value);
    if (mb_strlen((string) $value) > $maxLength) {
        throw new InvalidArgumentException('One of the fields is too long.');
    }
    return (string) $value;
};
$readUrl = static function ($name, $label) use ($readText) {
    $url = $readText($name, 255);
    if ($url !== '' && (
        filter_var($url, FILTER_VALIDATE_URL) === false
        || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
    )) {
        throw new InvalidArgumentException($label . ' must be a full link starting with http:// or https://');
    }
    return $url;
};
$campaignPage = static function ($id, $extra = '') {
    return 'views/admin/newsletter.php?campaign=' . (int) $id . $extra . '#campaign';
};

try {
    $connection = (new Database())->getConnection();
    if (!newsletter_ensure_schema($connection)) {
        throw new InvalidArgumentException('The newsletter tables could not be created. Run database/newsletter_migration.sql in phpMyAdmin.');
    }

    if ($intent === 'export') {
        $result = $connection->query(
            "SELECT email, status, source, subscribed_at, unsubscribed_at
            FROM inri_newsletter_subscribers ORDER BY subscribed_at DESC"
        );
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="1nri-newsletter-subscribers-' . date('Y-m-d') . '.csv"');
        header('Cache-Control: no-store');
        $output = fopen('php://output', 'w');
        fputcsv($output, ['email', 'status', 'source', 'subscribed_at', 'unsubscribed_at']);
        while ($row = $result->fetch_row()) {
            // Stop spreadsheet formulas sneaking in through an email field.
            $row = array_map(static function ($cell) {
                $cell = (string) $cell;
                return preg_match('/\A[=+\-@]/', $cell) ? "'" . $cell : $cell;
            }, $row);
            fputcsv($output, $row);
        }
        fclose($output);
        $result->free();
        $connection->close();
        exit;
    }

    if ($intent === 'add_subscriber') {
        $email = $readText('email', 191);
        $outcome = newsletter_subscribe($connection, $email, null, 'admin');
        $connection->close();
        admin_redirect_message(
            $outcome === 'existing' ? 'That email is already subscribed.' : 'Subscriber added.',
            'success',
            'views/admin/newsletter.php#subscribers'
        );
    }

    if ($intent === 'remove_subscriber') {
        $subscriberId = isset($_POST['subscriber_id']) ? (int) $_POST['subscriber_id'] : 0;
        if ($subscriberId < 1) {
            throw new InvalidArgumentException('Choose a subscriber to remove.');
        }
        newsletter_unsubscribe_id($connection, $subscriberId);
        $connection->close();
        admin_redirect_message('Subscriber removed from the newsletter.', 'success', 'views/admin/newsletter.php#subscribers');
    }

    /* ---- The compose form: SAVE DRAFT, SEND TEST and SEND TO ALL SUBSCRIBERS ---- */
    if (in_array($intent, ['save_campaign', 'send_test', 'send_now'], true)) {
        // A second click (or a reload) after sending just shows the progress.
        if ($campaignId > 0) {
            $existing = newsletter_campaign($connection, $campaignId);
            if ($existing === null) {
                throw new InvalidArgumentException('That campaign could not be found.');
            }
            if ($existing['status'] !== 'draft') {
                $connection->close();
                admin_redirect_message(
                    $existing['status'] === 'sent' ? 'This newsletter has already been sent.' : 'This newsletter is already sending.',
                    'success',
                    $campaignPage($campaignId, $existing['status'] === 'sending' ? '&autosend=1' : '')
                );
            }
        }

        // Photos: the ones already on the draft (minus any ticked "Remove"), plus new uploads.
        $previousImages = $campaignId > 0 ? $existing['images'] : [];
        $removeList = isset($_POST['remove_images']) && is_array($_POST['remove_images'])
            ? array_map('strval', $_POST['remove_images'])
            : [];
        $keptImages = array_values(array_filter($previousImages, static function ($path) use ($removeList) {
            return !in_array($path, $removeList, true);
        }));
        $removedImages = array_values(array_diff($previousImages, $keptImages));
        $newUploads = newsletter_uploaded_files('images');
        if (count($keptImages) + count($newUploads) > NEWSLETTER_MAX_IMAGES) {
            throw new InvalidArgumentException('A newsletter can have up to ' . NEWSLETTER_MAX_IMAGES . ' photos. Remove some and try again.');
        }

        $subject = $readText('subject', 150);
        $preview = $readText('preview_text', 200);
        $heading = $readText('heading', 150);
        $body = $readText('body', 20000, true);
        $imageUrl = $readUrl('image_url', 'The image link');
        $buttonLabel = $readText('button_label', 40);
        $buttonUrl = $readUrl('button_url', 'The button link');
        if ($intent === 'save_campaign') {
            // A draft can be unfinished: it only needs something in it.
            if ($subject === '' && trim($body) === '' && $heading === '' && count($keptImages) + count($newUploads) === 0) {
                throw new InvalidArgumentException('Write something first (a subject, heading or message), then save the draft.');
            }
        } else {
            if ($subject === '' || trim($body) === '') {
                // Keep the work: save it as a draft before saying what is missing.
                if ($subject !== '' || trim($body) !== '' || $heading !== '') {
                    $intent = 'save_campaign_incomplete';
                } else {
                    throw new InvalidArgumentException('Add a subject and a message.');
                }
            } elseif (($buttonLabel === '') !== ($buttonUrl === '')) {
                throw new InvalidArgumentException('Add both the button text and the button link, or leave both empty.');
            }
        }
        $testEmail = null;
        if ($intent === 'send_test') {
            $testEmail = newsletter_normalise_email($readText('test_email', 191));
            if ($testEmail === null) {
                throw new InvalidArgumentException('Enter the email address the test should go to.');
            }
        }
        if (!in_array($intent, ['save_campaign', 'save_campaign_incomplete'], true) && !inri_mail_is_configured()) {
            throw new InvalidArgumentException('Email is not set up yet. Check core/mail_config.php.');
        }
        if ($intent === 'send_now' && newsletter_counts($connection)['subscribed'] < 1) {
            throw new InvalidArgumentException('There are no subscribers to send to yet.');
        }

        $savedUploads = [];
        try {
            foreach ($newUploads as $upload) {
                $savedUploads[] = save_store_image_upload($upload, 'newsletter');
            }
        } catch (Throwable $uploadException) {
            foreach ($savedUploads as $path) {
                newsletter_delete_image_file($path);
            }
            if ($uploadException instanceof InvalidArgumentException) {
                throw new InvalidArgumentException('Photo problem: ' . $uploadException->getMessage() . ' Nothing was saved, please add the photos again.');
            }
            error_log('INRI newsletter photo upload failed: ' . $uploadException->getMessage());
            throw new InvalidArgumentException('The photo could not be saved on the server (the images/newsletter folder may need write permission). Nothing was saved.');
        }
        $imagesJson = json_encode(array_merge($keptImages, $savedUploads));

        // Always keep what was written, whichever button was pressed.
        if ($campaignId > 0) {
            $update = $connection->prepare(
                'UPDATE inri_newsletter_campaigns
                SET subject = ?, preview_text = ?, heading = ?, body = ?, image_url = ?, button_label = ?, button_url = ?, images = ?
                WHERE campaign_id = ? AND status = \'draft\''
            );
            $update->bind_param('ssssssssi', $subject, $preview, $heading, $body, $imageUrl, $buttonLabel, $buttonUrl, $imagesJson, $campaignId);
            $update->execute();
            $update->close();
        } else {
            $adminId = isset($_SESSION['customer_id']) ? (int) $_SESSION['customer_id'] : null;
            $insert = $connection->prepare(
                'INSERT INTO inri_newsletter_campaigns
                (subject, preview_text, heading, body, image_url, button_label, button_url, images, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->bind_param('ssssssssi', $subject, $preview, $heading, $body, $imageUrl, $buttonLabel, $buttonUrl, $imagesJson, $adminId);
            $insert->execute();
            $campaignId = (int) $insert->insert_id;
            $insert->close();
        }
        $campaign = newsletter_campaign($connection, $campaignId);
        foreach ($removedImages as $path) {
            newsletter_delete_image_file($path);
        }

        if ($intent === 'save_campaign') {
            $connection->close();
            admin_redirect_message(
                'Draft saved at ' . date('g:i A') . '. Find it any time under DRAFTS on this page.',
                'success',
                $campaignPage($campaignId)
            );
        }
        if ($intent === 'save_campaign_incomplete') {
            $connection->close();
            admin_redirect_message(
                'Not sent yet: add ' . ($subject === '' ? 'an email subject' : 'a message') . ' first. Your work is saved as a draft.',
                'error',
                $campaignPage($campaignId)
            );
        }

        if ($intent === 'send_test') {
            $testCampaign = $campaign;
            $testCampaign['subject'] = '[TEST] ' . $campaign['subject'];
            // A test uses a dummy unsubscribe link so it never unsubscribes anyone.
            $sent = newsletter_send_one($testCampaign, $testEmail, str_repeat('0', 40));
            $_SESSION['newsletter_test_email'] = $testEmail;
            $connection->close();
            admin_redirect_message(
                $sent
                    ? 'Test sent to ' . $testEmail . ' (check Spam too). Your draft is saved.'
                    : 'The test email could not be sent. Check core/mail_config.php. Your draft is saved.',
                $sent ? 'success' : 'error',
                $campaignPage($campaignId)
            );
        }

        // send_now: queue every subscriber, send the first batch straight away,
        // and let the page carry on with the rest automatically.
        @set_time_limit(120);
        $queued = newsletter_start_campaign($connection, $campaignId);
        $batch = newsletter_send_batch($connection, $campaignId);
        $connection->close();
        if ($batch['state'] === 'done') {
            $sentTotal = $batch['progress']['sent'];
            admin_redirect_message(
                $sentTotal > 0
                    ? 'Newsletter sent to ' . $sentTotal . ' subscriber' . ($sentTotal === 1 ? '' : 's') . '.'
                    : 'The newsletter could not be sent. Use Retry failed below.',
                $sentTotal > 0 && $batch['progress']['failed'] === 0 ? 'success' : 'error',
                $campaignPage($campaignId)
            );
        }
        if ($batch['state'] === 'limit') {
            admin_redirect_message(
                'Today\'s sending limit is reached, so ' . $batch['progress']['sent'] . ' of ' . $queued
                    . ' have been sent. Come back tomorrow and press Continue sending for the rest.',
                'success',
                $campaignPage($campaignId)
            );
        }
        admin_redirect_message(
            'Sending your newsletter to ' . $queued . ' subscribers. Keep this page open until it says "Newsletter sent".',
            'success',
            $campaignPage($campaignId, $batch['state'] === 'limit' ? '' : '&autosend=1')
        );
    }

    $campaign = $campaignId > 0 ? newsletter_campaign($connection, $campaignId) : null;
    if ($campaign === null) {
        throw new InvalidArgumentException('That campaign could not be found.');
    }

    if ($intent === 'retry_failed') {
        $retry = $connection->prepare(
            "UPDATE inri_newsletter_sends SET status = 'pending', sent_at = NULL
            WHERE campaign_id = ? AND status = 'failed'"
        );
        $retry->bind_param('i', $campaignId);
        $retry->execute();
        $count = $retry->affected_rows;
        $retry->close();
        if ($count > 0) {
            $reopen = $connection->prepare("UPDATE inri_newsletter_campaigns SET status = 'sending', finished_at = NULL WHERE campaign_id = ?");
            $reopen->bind_param('i', $campaignId);
            $reopen->execute();
            $reopen->close();
        }
        $connection->close();
        admin_redirect_message(
            $count > 0 ? 'Trying ' . $count . ' failed email' . ($count === 1 ? '' : 's') . ' again…' : 'There are no failed emails to retry.',
            'success',
            $campaignPage($campaignId, $count > 0 ? '&autosend=1' : '')
        );
    }

    if ($intent === 'delete_campaign') {
        if ($campaign['status'] === 'draft') {
            foreach ($campaign['images'] as $path) {
                newsletter_delete_image_file($path);
            }
            $delete = $connection->prepare("DELETE FROM inri_newsletter_campaigns WHERE campaign_id = ? AND status = 'draft'");
            $delete->bind_param('i', $campaignId);
            $delete->execute();
            $delete->close();
            $connection->close();
            admin_redirect_message('Draft deleted.', 'success', 'views/admin/newsletter.php#drafts');
        }
        // Sent (or still sending): stop anything still waiting, then hide it.
        $stop = $connection->prepare(
            "UPDATE inri_newsletter_sends SET status = 'skipped', claim_token = NULL
            WHERE campaign_id = ? AND status IN ('pending', 'sending')"
        );
        $stop->bind_param('i', $campaignId);
        $stop->execute();
        $stopped = $stop->affected_rows;
        $stop->close();
        $hide = $connection->prepare(
            "UPDATE inri_newsletter_campaigns SET deleted_at = NOW(), status = 'sent', finished_at = COALESCE(finished_at, NOW())
            WHERE campaign_id = ?"
        );
        $hide->bind_param('i', $campaignId);
        $hide->execute();
        $hide->close();
        $connection->close();
        admin_redirect_message(
            'Newsletter deleted.' . ($stopped > 0 ? ' It was still sending: the ' . $stopped . ' email' . ($stopped === 1 ? '' : 's') . ' not sent yet were cancelled.' : ''),
            'success',
            'views/admin/newsletter.php'
        );
    }

    throw new InvalidArgumentException('That newsletter action is not valid.');
} catch (InvalidArgumentException $exception) {
    // Keep what was typed in the compose form so nothing has to be written again.
    if (in_array($intent, ['save_campaign', 'send_test', 'send_now'], true)) {
        $_SESSION['newsletter_compose'] = [];
        foreach (['subject', 'preview_text', 'heading', 'body', 'image_url', 'button_label', 'button_url', 'test_email'] as $name) {
            $_SESSION['newsletter_compose'][$name] = isset($_POST[$name]) && is_string($_POST[$name]) ? substr($_POST[$name], 0, 20000) : '';
        }
    }
    admin_redirect_message($exception->getMessage(), 'error', $campaignId > 0 ? $campaignPage($campaignId) : $destination);
} catch (Throwable $exception) {
    error_log('INRI newsletter admin action failed: ' . $exception->getMessage());
    admin_redirect_message('That could not be completed. Please try again.', 'error', $destination);
}
