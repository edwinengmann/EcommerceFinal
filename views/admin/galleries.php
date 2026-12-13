<?php
require_once __DIR__ . '/../../core/core.php';
require_admin();

if (empty($_SESSION['auth_csrf_token'])) {
    $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
}

$pageTitle = 'Pop-up event galleries — INRI Admin';
$bodyClass = 'interior-page admin-page';
$adminSection = 'galleries';
$events = [];
$loadError = false;

try {
    $connection = (new Database())->getConnection();
    $eventResult = $connection->query(
        'SELECT e.event_id, e.title, e.event_date, cover.image_path AS cover_image_path,
            COUNT(i.image_id) AS image_count
        FROM inri_gallery_events e
        LEFT JOIN inri_images cover
            ON cover.image_id = e.cover_image_id
            AND cover.image_section = \'gallery\'
            AND cover.owner_id = e.event_id
        LEFT JOIN inri_images i
            ON i.image_section = \'gallery\' AND i.owner_id = e.event_id
        GROUP BY e.event_id, e.title, e.event_date, cover.image_path
        ORDER BY e.event_date DESC, e.event_id DESC'
    );
    $eventIndexes = [];
    while ($event = $eventResult->fetch_assoc()) {
        $event['images'] = [];
        $eventIndexes[(int) $event['event_id']] = count($events);
        $events[] = $event;
    }
    $eventResult->free();

    if (count($events) > 0) {
        $imageResult = $connection->query(
            'SELECT image_id, owner_id AS event_id, image_path
            FROM inri_images
            WHERE image_section = \'gallery\'
            ORDER BY sort_order ASC, image_id ASC'
        );
        while ($image = $imageResult->fetch_assoc()) {
            $eventId = (int) $image['event_id'];
            if (isset($eventIndexes[$eventId])) {
                $events[$eventIndexes[$eventId]]['images'][] = $image;
            }
        }
        $imageResult->free();
    }
} catch (mysqli_sql_exception $exception) {
    error_log('INRI pop-up event manager failed: ' . $exception->getMessage());
    http_response_code(503);
    $loadError = true;
}

$adminMessage = $_SESSION['admin_message'] ?? '';
$adminMessageType = $_SESSION['admin_message_type'] ?? 'error';
unset($_SESSION['admin_message'], $_SESSION['admin_message_type']);
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$galleryActionUrl = app_url('actions/save_gallery_action.php');

include __DIR__ . '/../layout/header.php';
?>

<main class="admin-main">
    <header class="admin-heading">
        <p class="eyebrow">INRI / STOREFRONT</p>
        <h1>POP-UP EVENTS</h1>
        <p>Create event galleries, upload photos, and choose the cover image shown to customers.</p>
    </header>

    <?php include __DIR__ . '/admin_navigation.php'; ?>

    <?php if ($adminMessage !== ''): ?>
        <p class="admin-message admin-message--<?php echo $escape($adminMessageType); ?>" role="status"><?php echo $escape($adminMessage); ?></p>
    <?php endif; ?>

    <?php if ($loadError): ?>
        <div class="admin-message admin-message--error" role="alert">Pop-up event galleries could not be loaded. Run database/media_gallery_migration.sql and check database access.</div>
    <?php else: ?>
        <section class="admin-panel">
            <h2>CREATE A POP-UP EVENT</h2>
            <p class="gallery-admin-help">Add the event name, the date it happened, and one or more photos. The first uploaded photo is the initial cover; you can choose a different cover after saving.</p>
            <form class="admin-form admin-form-grid gallery-create-form" method="post" enctype="multipart/form-data" action="<?php echo $escape($galleryActionUrl); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                <input type="hidden" name="mode" value="create">
                <label class="admin-field">
                    <span>EVENT NAME / TITLE</span>
                    <input name="title" type="text" maxlength="200" required>
                </label>
                <label class="admin-field">
                    <span>DATE OF EVENT</span>
                    <input name="event_date" type="date" required>
                </label>
                <label class="admin-field admin-field--wide">
                    <span>EVENT PHOTOS</span>
                    <input name="gallery_images[]" type="file" accept="image/jpeg,image/png,image/webp" multiple required>
                    <small>JPG, PNG, or WebP; up to 5 MB per image and 20 images per upload.</small>
                </label>
                <button class="admin-button admin-field--wide" type="submit">CREATE EVENT GALLERY</button>
            </form>
        </section>

        <section class="admin-section">
            <div class="admin-section-heading">
                <h2>EVENT GALLERIES <span>(<?php echo count($events); ?>)</span></h2>
            </div>
            <?php if (count($events) === 0): ?>
                <p class="admin-empty">No pop-up event galleries have been created yet.</p>
            <?php else: ?>
                <div class="gallery-admin-list">
                    <?php foreach ($events as $event): ?>
                        <?php
                        $eventId = (int) $event['event_id'];
                        $editFormId = 'gallery-edit-' . $eventId;
                        $eventTimestamp = strtotime($event['event_date']);
                        $formattedDate = $eventTimestamp === false ? '' : date('M j, Y', $eventTimestamp);
                        $coverPath = (string) ($event['cover_image_path'] ?? '');
                        $coverImageUrl = $coverPath === '' ? '' : app_url($coverPath);
                        ?>
                        <details class="admin-panel gallery-admin-card" id="gallery-<?php echo $eventId; ?>">
                            <summary class="gallery-admin-summary">
                                <?php if ($coverImageUrl !== ''): ?>
                                    <img src="<?php echo $escape($coverImageUrl); ?>" alt="" loading="lazy">
                                <?php else: ?>
                                    <span class="gallery-admin-cover-placeholder">INRI</span>
                                <?php endif; ?>
                                <span class="gallery-admin-summary-copy">
                                    <strong><?php echo $escape($event['title']); ?></strong>
                                    <small><?php echo number_format((int) $event['image_count']); ?> photos · <?php echo $escape($formattedDate); ?></small>
                                </span>
                                <span class="product-admin-edit-hint">MANAGE EVENT</span>
                            </summary>

                            <form class="admin-form admin-form-grid gallery-edit-form" id="<?php echo $escape($editFormId); ?>" method="post" action="<?php echo $escape($galleryActionUrl); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                                <input type="hidden" name="mode" value="save">
                                <input type="hidden" name="event_id" value="<?php echo $eventId; ?>">
                                <label class="admin-field">
                                    <span>EVENT NAME / TITLE</span>
                                    <input name="title" type="text" maxlength="200" value="<?php echo $escape($event['title']); ?>" required>
                                </label>
                                <label class="admin-field">
                                    <span>DATE OF EVENT</span>
                                    <input name="event_date" type="date" value="<?php echo $escape($event['event_date']); ?>" required>
                                </label>
                                <button class="admin-button admin-field--wide" type="submit">SAVE EVENT DETAILS AND COVER</button>
                            </form>

                            <?php if (count($event['images']) > 0): ?>
                                <div class="gallery-admin-images" aria-label="Choose the event cover and manage photos">
                                    <?php foreach ($event['images'] as $imageIndex => $image): ?>
                                        <?php
                                        $isCover = $coverPath === $image['image_path'];
                                        $imageAlt = $event['title'] . ' photo ' . ($imageIndex + 1);
                                        ?>
                                        <article class="gallery-admin-image-card<?php echo $isCover ? ' is-cover' : ''; ?>">
                                            <label class="gallery-admin-cover-choice">
                                                <input
                                                    type="radio"
                                                    name="cover_image_id"
                                                    value="<?php echo (int) $image['image_id']; ?>"
                                                    form="<?php echo $escape($editFormId); ?>"
                                                    <?php echo $isCover ? 'checked' : ''; ?>
                                                    aria-label="<?php echo $escape('Use photo ' . ($imageIndex + 1) . ' as the cover image'); ?>"
                                                >
                                                <img src="<?php echo $escape(app_url($image['image_path'])); ?>" alt="<?php echo $escape($imageAlt); ?>" loading="lazy">
                                                <span><?php echo $isCover ? 'CURRENT COVER' : 'USE AS COVER'; ?></span>
                                            </label>
                                            <form class="gallery-delete-image-form" method="post" action="<?php echo $escape($galleryActionUrl); ?>" data-gallery-delete>
                                                <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                                                <input type="hidden" name="mode" value="delete_image">
                                                <input type="hidden" name="event_id" value="<?php echo $eventId; ?>">
                                                <input type="hidden" name="image_id" value="<?php echo (int) $image['image_id']; ?>">
                                                <button class="admin-button admin-button--light" type="submit">REMOVE PHOTO</button>
                                            </form>
                                        </article>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <p class="admin-empty">This event has no photos yet, so it is not shown in the public gallery.</p>
                            <?php endif; ?>

                            <form class="admin-form gallery-upload-form" method="post" enctype="multipart/form-data" action="<?php echo $escape($galleryActionUrl); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                                <input type="hidden" name="mode" value="upload">
                                <input type="hidden" name="event_id" value="<?php echo $eventId; ?>">
                                <label class="admin-field">
                                    <span>ADD MORE PHOTOS</span>
                                    <input name="gallery_images[]" type="file" accept="image/jpeg,image/png,image/webp" multiple required>
                                    <small>JPG, PNG, or WebP; up to 5 MB per image and 20 images per upload.</small>
                                </label>
                                <button class="admin-button admin-button--light" type="submit">UPLOAD PHOTOS</button>
                            </form>

                            <form class="gallery-delete-event-form" method="post" action="<?php echo $escape($galleryActionUrl); ?>" data-gallery-delete data-confirm-message="<?php echo $escape('Delete ' . $event['title'] . ' and all of its photos?'); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                                <input type="hidden" name="mode" value="delete_event">
                                <input type="hidden" name="event_id" value="<?php echo $eventId; ?>">
                                <button class="admin-button admin-button--light" type="submit">DELETE EVENT GALLERY</button>
                            </form>
                        </details>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/../layout/footer.php'; ?>
