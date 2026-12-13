<?php
require_once __DIR__ . '/../../core/core.php';
require_once __DIR__ . '/../../core/newsletter_helpers.php';
require_admin();

if (empty($_SESSION['auth_csrf_token'])) {
    $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
}

$pageTitle = 'Newsletter — INRI Admin';
$bodyClass = 'interior-page admin-page';
$adminSection = 'newsletter';
$loadError = false;
$counts = ['subscribed' => 0, 'unsubscribed' => 0];
$remainingToday = 0;
$campaigns = [];
$subscribers = [];
$campaign = null;
$progress = null;
$subscriberSearch = isset($_GET['q']) && is_string($_GET['q']) ? substr(trim($_GET['q']), 0, 100) : '';
$selectedId = isset($_GET['campaign']) ? (int) $_GET['campaign'] : 0;
$autoSend = isset($_GET['autosend']) && $_GET['autosend'] === '1';

try {
    $connection = (new Database())->getConnection();
    if (!newsletter_ensure_schema($connection)) {
        throw new RuntimeException('Newsletter tables are not available.');
    }
    $counts = newsletter_counts($connection);
    $remainingToday = max(0, newsletter_daily_limit() - newsletter_sent_last_day($connection));

    $result = $connection->query(
        "SELECT c.campaign_id, c.subject, c.status, c.created_at, c.finished_at,
            SUM(s.status = 'sent') AS sent_count, COUNT(s.subscriber_id) AS total_count
        FROM inri_newsletter_campaigns c
        LEFT JOIN inri_newsletter_sends s ON s.campaign_id = c.campaign_id
        WHERE c.deleted_at IS NULL
        GROUP BY c.campaign_id
        ORDER BY c.created_at DESC, c.campaign_id DESC
        LIMIT 50"
    );
    while ($row = $result->fetch_assoc()) {
        $campaigns[] = $row;
    }
    $result->free();

    if ($selectedId > 0) {
        $campaign = newsletter_campaign($connection, $selectedId);
        if ($campaign !== null && $campaign['status'] !== 'draft') {
            $progress = newsletter_campaign_progress($connection, $selectedId);
        }
    }

    if ($subscriberSearch !== '') {
        $like = '%' . $subscriberSearch . '%';
        $statement = $connection->prepare(
            'SELECT subscriber_id, email, status, source, subscribed_at FROM inri_newsletter_subscribers
            WHERE email LIKE ? ORDER BY subscribed_at DESC LIMIT 100'
        );
        $statement->bind_param('s', $like);
    } else {
        $statement = $connection->prepare(
            'SELECT subscriber_id, email, status, source, subscribed_at FROM inri_newsletter_subscribers
            ORDER BY subscribed_at DESC LIMIT 100'
        );
    }
    $statement->execute();
    $statement->bind_result($subId, $subEmail, $subStatus, $subSource, $subDate);
    while ($statement->fetch()) {
        $subscribers[] = ['subscriber_id' => (int) $subId, 'email' => $subEmail, 'status' => $subStatus, 'source' => $subSource, 'subscribed_at' => $subDate];
    }
    $statement->close();
    $connection->close();
} catch (Throwable $exception) {
    error_log('INRI newsletter admin page failed: ' . $exception->getMessage());
    http_response_code(503);
    $loadError = true;
}

$adminMessage = $_SESSION['admin_message'] ?? '';
$adminMessageType = $_SESSION['admin_message_type'] ?? 'error';
unset($_SESSION['admin_message'], $_SESSION['admin_message_type']);
$testEmail = $_SESSION['newsletter_test_email'] ?? ($_SESSION['email'] ?? '');
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$formatDate = static function ($value) {
    $time = $value ? strtotime((string) $value) : false;
    return $time ? date('M j, Y g:i A', $time) : '—';
};
$isDraft = $campaign === null || $campaign['status'] === 'draft';
$editing = $campaign !== null && $campaign['status'] === 'draft' ? $campaign : null;
$composeRestore = isset($_SESSION['newsletter_compose']) && is_array($_SESSION['newsletter_compose']) ? $_SESSION['newsletter_compose'] : null;
unset($_SESSION['newsletter_compose']);
$field = static function ($name) use ($editing, $composeRestore) {
    if ($composeRestore !== null && isset($composeRestore[$name])) {
        return (string) $composeRestore[$name];
    }
    return $editing !== null ? (string) $editing[$name] : '';
};
if ($composeRestore !== null && !empty($composeRestore['test_email'])) {
    $testEmail = (string) $composeRestore['test_email'];
}
$csrf = $_SESSION['auth_csrf_token'];
$actionUrl = app_url('actions/newsletter_admin_action.php');

include __DIR__ . '/../layout/header.php';
?>

<main class="admin-main">
    <header class="admin-heading">
        <p class="eyebrow">INRI / ADMINISTRATION</p>
        <h1>NEWSLETTER</h1>
        <p>Write campaigns and send them to everyone who subscribed on the website.</p>
    </header>

    <?php include __DIR__ . '/admin_navigation.php'; ?>

    <?php if ($adminMessage !== ''): ?>
        <p class="admin-message admin-message--<?php echo $escape($adminMessageType); ?>" role="status"><?php echo $escape($adminMessage); ?></p>
    <?php endif; ?>

    <?php if ($loadError): ?>
        <div class="admin-message admin-message--error" role="alert">The newsletter could not be loaded. Check the database connection, or run database/newsletter_migration.sql in phpMyAdmin.</div>
    <?php else: ?>
        <?php if (!inri_mail_is_configured()): ?>
            <p class="admin-message admin-message--error">Email is not set up yet, so campaigns cannot be sent. Fill in core/mail_config.php.</p>
        <?php endif; ?>

        <section class="admin-stats" aria-label="Newsletter overview">
            <article><span>SUBSCRIBERS</span><strong><?php echo number_format($counts['subscribed']); ?></strong></article>
            <article><span>UNSUBSCRIBED</span><strong><?php echo number_format($counts['unsubscribed']); ?></strong></article>
            <article><span>CAMPAIGNS</span><strong><?php echo number_format(count($campaigns)); ?></strong></article>
            <article><span>CAN STILL SEND TODAY</span><strong><?php echo number_format($remainingToday); ?></strong></article>
        </section>
        <p class="newsletter-admin-note">Gmail allows about 500 emails a day in total, shared with order emails, so newsletters stop at <?php echo number_format(newsletter_daily_limit()); ?> a day. Bigger lists send over several days: come back and press <strong>Continue sending</strong>.</p>

        <section class="admin-panel" id="campaign">
            <?php if ($campaign !== null && !$isDraft): ?>
                <?php
                $done = $progress['sent'] + $progress['failed'] + $progress['skipped'];
                $percent = $progress['total'] > 0 ? (int) floor($done / $progress['total'] * 100) : 0;
                ?>
                <div class="admin-section-heading">
                    <h2><?php echo $escape($campaign['subject']); ?></h2>
                    <div class="admin-heading-actions">
                        <a class="admin-button admin-button--light" href="<?php echo $escape(app_url('views/admin/newsletter.php')); ?>">+ NEW NEWSLETTER</a>
                        <form class="newsletter-heading-delete" method="post" action="<?php echo $escape($actionUrl); ?>" data-confirm="<?php echo $campaign['status'] === 'sending' ? 'Delete this newsletter? It is still sending: anyone not emailed yet will not get it.' : 'Delete this newsletter from the list? People who already got it keep their email.'; ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo $escape($csrf); ?>">
                                <input type="hidden" name="intent" value="delete_campaign">
                                <input type="hidden" name="campaign_id" value="<?php echo (int) $campaign['campaign_id']; ?>">
                                <button class="admin-button admin-button--danger" type="submit">DELETE</button>
                            </form>
                    </div>
                </div>
                <div class="newsletter-sent-banner" data-newsletter-sent-banner <?php echo $campaign['status'] === 'sent' ? '' : 'hidden'; ?>>
                    <strong>✓ NEWSLETTER SENT</strong>
                    <span data-newsletter-sent-summary>Sent to <?php echo number_format($progress['sent']); ?> subscriber<?php echo $progress['sent'] === 1 ? '' : 's'; ?><?php echo $campaign['finished_at'] ? ' on ' . $escape($formatDate($campaign['finished_at'])) : ''; ?>.</span>
                </div>
                <div class="newsletter-progress" data-newsletter-sender
                    data-campaign-id="<?php echo (int) $campaign['campaign_id']; ?>"
                    data-csrf="<?php echo $escape($csrf); ?>"
                    data-endpoint="<?php echo $escape(app_url('actions/newsletter_send_batch_action.php')); ?>"
                    data-status="<?php echo $escape($campaign['status']); ?>"
                    data-autostart="<?php echo $autoSend && $campaign['status'] === 'sending' ? '1' : '0'; ?>">
                    <div class="newsletter-progress-bar"><span data-newsletter-bar style="width: <?php echo $percent; ?>%"></span></div>
                    <p class="newsletter-progress-counts" data-newsletter-counts>
                        <?php echo number_format($progress['sent']); ?> sent ·
                        <?php echo number_format($progress['pending'] + $progress['sending']); ?> waiting ·
                        <?php echo number_format($progress['failed']); ?> failed ·
                        <?php echo number_format($progress['skipped']); ?> skipped (unsubscribed)
                        — <?php echo number_format($progress['total']); ?> in total
                    </p>
                    <p class="newsletter-progress-status" data-newsletter-status role="status">
                        <?php if ($campaign['status'] === 'sent'): ?>
                            Finished <?php echo $escape($formatDate($campaign['finished_at'])); ?>.
                        <?php else: ?>
                            Not finished yet. Press Continue sending and keep this page open.
                        <?php endif; ?>
                    </p>
                    <div class="newsletter-progress-actions">
                        <?php if ($campaign['status'] === 'sending'): ?>
                            <button class="admin-button" type="button" data-newsletter-start>CONTINUE SENDING</button>
                            <button class="admin-button admin-button--light" type="button" data-newsletter-pause hidden>PAUSE</button>
                        <?php endif; ?>
                        <?php if ($progress['failed'] > 0): ?>
                            <form method="post" action="<?php echo $escape($actionUrl); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo $escape($csrf); ?>">
                                <input type="hidden" name="campaign_id" value="<?php echo (int) $campaign['campaign_id']; ?>">
                                <input type="hidden" name="intent" value="retry_failed">
                                <button class="admin-button admin-button--light" type="submit">RETRY <?php echo (int) $progress['failed']; ?> FAILED</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <details class="newsletter-sent-copy">
                    <summary>VIEW WHAT WAS SENT</summary>
                    <p><strong>Subject:</strong> <?php echo $escape($campaign['subject']); ?></p>
                    <?php if ($campaign['heading'] !== ''): ?><p><strong>Heading:</strong> <?php echo $escape($campaign['heading']); ?></p><?php endif; ?>
                    <p><?php echo nl2br($escape($campaign['body'])); ?></p>
                    <?php if (count($campaign['images']) > 0): ?>
                        <ul class="newsletter-photo-list">
                            <?php foreach ($campaign['images'] as $path): ?>
                                <li><img src="<?php echo $escape(app_url($path)); ?>" alt=""></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </details>
                <p class="newsletter-next-step">Want to send something else? <a href="<?php echo $escape(app_url('views/admin/newsletter.php')); ?>">Write a new newsletter</a>.</p>
            <?php else: ?>
                <div class="admin-section-heading">
                    <h2><?php echo $editing !== null ? 'EDIT DRAFT' : 'NEW NEWSLETTER'; ?></h2>
                    <?php if ($editing !== null): ?>
                        <div class="admin-heading-actions">
                            <a class="admin-button admin-button--light" href="<?php echo $escape(app_url('views/admin/newsletter.php')); ?>">+ NEW NEWSLETTER</a>
                            <form class="newsletter-heading-delete" method="post" action="<?php echo $escape($actionUrl); ?>" data-confirm="Delete this draft?">
                                <input type="hidden" name="csrf_token" value="<?php echo $escape($csrf); ?>">
                                <input type="hidden" name="intent" value="delete_campaign">
                                <input type="hidden" name="campaign_id" value="<?php echo (int) $editing['campaign_id']; ?>">
                                <button class="admin-button admin-button--danger" type="submit">DELETE DRAFT</button>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>
                <form class="admin-form admin-form-grid" method="post" action="<?php echo $escape($actionUrl); ?>" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?php echo $escape($csrf); ?>">
                    <?php if ($editing !== null): ?>
                        <input type="hidden" name="campaign_id" value="<?php echo (int) $editing['campaign_id']; ?>">
                    <?php endif; ?>
                    <label class="admin-field admin-field--wide">
                        <span>EMAIL SUBJECT</span>
                        <input name="subject" type="text" maxlength="150" required value="<?php echo $escape($field('subject')); ?>" placeholder="e.g. New drop: The Ivory Collection is here">
                    </label>
                    <label class="admin-field admin-field--wide">
                        <span>PREVIEW LINE (OPTIONAL)</span>
                        <input name="preview_text" type="text" maxlength="200" value="<?php echo $escape($field('preview_text')); ?>" placeholder="The short line shown after the subject in the inbox">
                    </label>
                    <label class="admin-field admin-field--wide">
                        <span>HEADING (OPTIONAL)</span>
                        <input name="heading" type="text" maxlength="150" value="<?php echo $escape($field('heading')); ?>" placeholder="e.g. THE IVORY COLLECTION">
                    </label>
                    <label class="admin-field admin-field--wide">
                        <span>MESSAGE</span>
                        <textarea name="body" rows="9" maxlength="20000" required placeholder="Write your news here. Leave an empty line between paragraphs."><?php echo $escape($field('body')); ?></textarea>
                    </label>
                    <?php $currentImages = $editing !== null ? $editing['images'] : []; ?>
                    <div class="admin-field admin-field--wide newsletter-photos">
                        <span>PHOTOS (OPTIONAL)</span>
                        <?php if (count($currentImages) > 0): ?>
                            <ul class="newsletter-photo-list">
                                <?php foreach ($currentImages as $index => $path): ?>
                                    <li>
                                        <img src="<?php echo $escape(app_url($path)); ?>" alt="Newsletter photo <?php echo $index + 1; ?>">
                                        <label class="newsletter-photo-remove">
                                            <input type="checkbox" name="remove_images[]" value="<?php echo $escape($path); ?>"> Remove
                                        </label>
                                        <?php if ($index === 0): ?><small>Top of the email</small><?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                        <input name="images[]" type="file" accept="image/jpeg,image/png,image/webp" multiple <?php echo count($currentImages) >= NEWSLETTER_MAX_IMAGES ? 'disabled' : ''; ?>>
                        <small class="newsletter-photo-hint">Up to <?php echo NEWSLETTER_MAX_IMAGES; ?> photos (JPG, PNG or WebP, 5 MB each). The first photo goes at the top of the email, the others under your message.</small>
                    </div>
                    <label class="admin-field admin-field--wide">
                        <span>OR A PHOTO LINK (OPTIONAL)</span>
                        <input name="image_url" type="url" maxlength="255" value="<?php echo $escape($field('image_url')); ?>" placeholder="http://… a full link to a photo already online">
                    </label>
                    <label class="admin-field">
                        <span>BUTTON TEXT (OPTIONAL)</span>
                        <input name="button_label" type="text" maxlength="40" value="<?php echo $escape($field('button_label')); ?>" placeholder="e.g. Shop now">
                    </label>
                    <label class="admin-field">
                        <span>BUTTON LINK</span>
                        <input name="button_url" type="url" maxlength="255" value="<?php echo $escape($field('button_url')); ?>" placeholder="http://169.239.251.102:442/~edwin.engmann/ecomlab/Inri/views/all_products.php">
                    </label>
                    <div class="newsletter-compose-actions admin-field--wide">
                        <button class="admin-button newsletter-send-all" type="submit" name="intent" value="send_now"
                            data-confirm-submit="Send this newsletter to all <?php echo number_format($counts['subscribed']); ?> subscriber<?php echo $counts['subscribed'] === 1 ? '' : 's'; ?> now?"
                            <?php echo $counts['subscribed'] < 1 ? 'disabled' : ''; ?>>SEND</button>
                        <button class="admin-button admin-button--light" type="submit" name="intent" value="save_campaign" formnovalidate>SAVE DRAFT</button>
                        <span class="newsletter-compose-hint">
                            <?php if ($counts['subscribed'] > 0): ?>
                                SEND goes to all <?php echo number_format($counts['subscribed']); ?> subscriber<?php echo $counts['subscribed'] === 1 ? '' : 's'; ?>.
                            <?php endif; ?>
                            <?php echo $editing !== null ? 'This draft is saved: changes are kept when you press SAVE DRAFT.' : 'SAVE DRAFT keeps it to finish later, even if it is not complete.'; ?>
                        </span>
                    </div>
                    <?php if ($counts['subscribed'] < 1): ?>
                        <p class="admin-empty admin-field--wide">No one has subscribed yet, so there is no one to send to. You can still save a draft.</p>
                    <?php endif; ?>
                </form>

            <?php endif; ?>
        </section>

        <?php
        $drafts = array_values(array_filter($campaigns, static function ($row) {
            return $row['status'] === 'draft';
        }));
        $sentCampaigns = array_values(array_filter($campaigns, static function ($row) {
            return $row['status'] !== 'draft';
        }));
        ?>
        <section class="admin-section" id="drafts">
            <div class="admin-section-heading">
                <h2>DRAFTS <span>(<?php echo count($drafts); ?>)</span></h2>
            </div>
            <?php if (count($drafts) === 0): ?>
                <p class="admin-empty">No drafts. Press SAVE DRAFT while writing to keep a newsletter here and finish it later.</p>
            <?php else: ?>
                <ul class="newsletter-draft-list">
                    <?php foreach ($drafts as $row): ?>
                        <?php $isOpen = $editing !== null && (int) $editing['campaign_id'] === (int) $row['campaign_id']; ?>
                        <li class="<?php echo $isOpen ? 'is-open' : ''; ?>">
                            <div>
                                <strong><?php echo $escape($row['subject'] !== '' ? $row['subject'] : '(No subject yet)'); ?></strong>
                                <span>Started <?php echo $escape($formatDate($row['created_at'])); ?><?php echo $isOpen ? ' · open above' : ''; ?></span>
                            </div>
                            <div class="admin-heading-actions">
                                <a class="admin-button admin-button--light" href="<?php echo $escape(app_url('views/admin/newsletter.php?campaign=' . (int) $row['campaign_id'] . '#campaign')); ?>"><?php echo $isOpen ? 'EDITING' : 'OPEN'; ?></a>
                                <form class="newsletter-row-delete" method="post" action="<?php echo $escape($actionUrl); ?>" data-confirm="Delete this draft?">
                                <input type="hidden" name="csrf_token" value="<?php echo $escape($csrf); ?>">
                                <input type="hidden" name="intent" value="delete_campaign">
                                <input type="hidden" name="campaign_id" value="<?php echo (int) $row['campaign_id']; ?>">
                                <button class="newsletter-delete-link" type="submit">Delete</button>
                            </form>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="admin-section">
            <div class="admin-section-heading">
                <h2>SENT CAMPAIGNS <span>(<?php echo count($sentCampaigns); ?>)</span></h2>
            </div>
            <?php if (count($sentCampaigns) === 0): ?>
                <p class="admin-empty">Nothing sent yet.</p>
            <?php else: ?>
                <div class="admin-table-wrap">
                    <table class="admin-data-table">
                        <thead>
                            <tr><th scope="col">SUBJECT</th><th scope="col">STATUS</th><th scope="col">SENT</th><th scope="col">CREATED</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sentCampaigns as $row): ?>
                                <tr>
                                    <td><a href="<?php echo $escape(app_url('views/admin/newsletter.php?campaign=' . (int) $row['campaign_id'] . '#campaign')); ?>"><?php echo $escape($row['subject']); ?></a></td>
                                    <td><span class="newsletter-status newsletter-status--<?php echo $escape($row['status']); ?>"><?php echo $escape(strtoupper($row['status'])); ?></span></td>
                                    <td><?php echo $row['status'] === 'draft' ? '—' : number_format((int) $row['sent_count']) . ' / ' . number_format((int) $row['total_count']); ?></td>
                                    <td><?php echo $escape($formatDate($row['created_at'])); ?></td>
                                    <td>
                                        <form class="newsletter-row-delete" method="post" action="<?php echo $escape($actionUrl); ?>" data-confirm="Delete this newsletter from the list?">
                                <input type="hidden" name="csrf_token" value="<?php echo $escape($csrf); ?>">
                                <input type="hidden" name="intent" value="delete_campaign">
                                <input type="hidden" name="campaign_id" value="<?php echo (int) $row['campaign_id']; ?>">
                                <button class="newsletter-delete-link" type="submit">Delete</button>
                            </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="admin-section" id="subscribers">
            <div class="admin-section-heading">
                <h2>SUBSCRIBERS <span>(<?php echo number_format($counts['subscribed']); ?>)</span></h2>
                <form method="post" action="<?php echo $escape($actionUrl); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $escape($csrf); ?>">
                    <input type="hidden" name="intent" value="export">
                    <button class="admin-button admin-button--light" type="submit">DOWNLOAD CSV</button>
                </form>
            </div>
            <div class="newsletter-subscriber-tools">
                <form class="admin-customer-search" method="get" action="<?php echo $escape(app_url('views/admin/newsletter.php')); ?>">
                    <input type="search" name="q" value="<?php echo $escape($subscriberSearch); ?>" placeholder="Search by email" aria-label="Search subscribers">
                    <button class="admin-button admin-button--light" type="submit">SEARCH</button>
                </form>
                <form class="admin-customer-search" method="post" action="<?php echo $escape($actionUrl); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $escape($csrf); ?>">
                    <input type="hidden" name="intent" value="add_subscriber">
                    <input type="email" name="email" maxlength="191" required placeholder="Add someone who asked to join" aria-label="Email to add">
                    <button class="admin-button admin-button--light" type="submit">ADD</button>
                </form>
            </div>
            <?php if (count($subscribers) === 0): ?>
                <p class="admin-empty"><?php echo $subscriberSearch !== '' ? 'No subscribers match that search.' : 'No one has subscribed yet. Sign-ups from the homepage newsletter box appear here.'; ?></p>
            <?php else: ?>
                <div class="admin-table-wrap">
                    <table class="admin-data-table">
                        <thead>
                            <tr><th scope="col">EMAIL</th><th scope="col">STATUS</th><th scope="col">JOINED FROM</th><th scope="col">DATE</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($subscribers as $subscriber): ?>
                                <tr>
                                    <td><?php echo $escape($subscriber['email']); ?></td>
                                    <td><span class="newsletter-status newsletter-status--<?php echo $escape($subscriber['status']); ?>"><?php echo $escape(strtoupper($subscriber['status'])); ?></span></td>
                                    <td><?php echo $escape(ucfirst((string) $subscriber['source'])); ?></td>
                                    <td><?php echo $escape($formatDate($subscriber['subscribed_at'])); ?></td>
                                    <td>
                                        <?php if ($subscriber['status'] === 'subscribed'): ?>
                                            <form method="post" action="<?php echo $escape($actionUrl); ?>" data-confirm="Remove <?php echo $escape($subscriber['email']); ?> from the newsletter?">
                                                <input type="hidden" name="csrf_token" value="<?php echo $escape($csrf); ?>">
                                                <input type="hidden" name="intent" value="remove_subscriber">
                                                <input type="hidden" name="subscriber_id" value="<?php echo (int) $subscriber['subscriber_id']; ?>">
                                                <button class="newsletter-delete-link" type="submit">Remove</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($counts['subscribed'] + $counts['unsubscribed'] > count($subscribers)): ?>
                    <p class="admin-empty">Showing the latest <?php echo count($subscribers); ?>. Search, or download the CSV for everyone.</p>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/../layout/footer.php'; ?>
