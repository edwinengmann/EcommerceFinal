<?php
require_once __DIR__ . '/../core/core.php';
require_login(auth_current_request_url());

$pageTitle = 'Gallery — INRI';
$bodyClass = 'interior-page information-page';
$events = [];
$galleryError = false;

try {
    $connection = (new Database())->getConnection();
    $result = $connection->query(
        'SELECT e.event_id, e.title, e.event_date, cover.image_path AS cover_image_path,
            COUNT(i.image_id) AS image_count
        FROM inri_gallery_events e
        INNER JOIN inri_images cover
            ON cover.image_id = e.cover_image_id
            AND cover.image_section = \'gallery\'
            AND cover.owner_id = e.event_id
        INNER JOIN inri_images i
            ON i.image_section = \'gallery\' AND i.owner_id = e.event_id
        GROUP BY e.event_id, e.title, e.event_date, cover.image_path
        ORDER BY e.event_date DESC, e.event_id DESC'
    );
    while ($event = $result->fetch_assoc()) {
        $events[] = $event;
    }
    $result->free();
} catch (mysqli_sql_exception $exception) {
    error_log('INRI pop-up event gallery failed: ' . $exception->getMessage());
    http_response_code(503);
    $galleryError = true;
}

$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

include __DIR__ . '/layout/header.php';
?>

<main class="information-main gallery-main">
    <header class="gallery-page-heading">
        <p class="information-eyebrow">1NRI WORLDWIDE</p>
        <h1>GALLERY</h1>
        <p class="gallery-page-category">POP-UP EVENTS</p>
    </header>

    <?php if ($galleryError): ?>
        <p class="gallery-empty-state" role="alert">Pop-up events are temporarily unavailable. Please try again later.</p>
    <?php elseif (count($events) === 0): ?>
        <p class="gallery-empty-state">Our pop-up event photos will be shared here soon.</p>
    <?php else: ?>
        <section class="gallery-collection-grid" aria-label="Pop-up event galleries">
            <?php foreach ($events as $event): ?>
                <?php
                $eventDate = strtotime($event['event_date']);
                $formattedDate = $eventDate === false ? '' : date('M j, Y', $eventDate);
                $imageCount = (int) $event['image_count'];
                $eventUrl = app_url('views/gallery_event.php?id=' . (int) $event['event_id']);
                ?>
                <a class="gallery-collection-card" href="<?php echo $escape($eventUrl); ?>">
                    <div class="gallery-collection-cover">
                        <img
                            src="<?php echo $escape(app_url($event['cover_image_path'])); ?>"
                            alt="<?php echo $escape($event['title'] . ' pop-up event'); ?>"
                            loading="lazy"
                        >
                    </div>
                    <h2><?php echo $escape($event['title']); ?></h2>
                    <p class="gallery-collection-meta">
                        <span class="gallery-live-dot" aria-hidden="true"></span>
                        <span><?php echo number_format($imageCount); ?> <?php echo $imageCount === 1 ? 'item' : 'items'; ?></span>
                        <span class="gallery-meta-separator" aria-hidden="true">•</span>
                        <time datetime="<?php echo $escape($event['event_date']); ?>"><?php echo $escape($formattedDate); ?></time>
                    </p>
                </a>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>
