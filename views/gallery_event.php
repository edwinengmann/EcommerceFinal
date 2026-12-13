<?php
require_once __DIR__ . '/../core/core.php';
require_login(auth_current_request_url());

$eventId = isset($_GET['id']) && is_string($_GET['id'])
    ? filter_var($_GET['id'], FILTER_VALIDATE_INT)
    : false;
$event = null;
$images = [];

if ($eventId !== false && $eventId > 0) {
    try {
        $connection = (new Database())->getConnection();
        $eventStatement = $connection->prepare(
            'SELECT title, event_date FROM inri_gallery_events WHERE event_id = ? LIMIT 1'
        );
        $eventStatement->bind_param('i', $eventId);
        $eventStatement->execute();
        $eventStatement->bind_result($eventTitle, $eventDate);
        if ($eventStatement->fetch()) {
            $event = [
                'title' => $eventTitle,
                'event_date' => $eventDate,
            ];
        }
        $eventStatement->close();

        if ($event !== null) {
            $imageStatement = $connection->prepare(
                'SELECT image_path FROM inri_images
                WHERE image_section = \'gallery\' AND owner_id = ?
                ORDER BY sort_order ASC, image_id ASC'
            );
            $imageStatement->bind_param('i', $eventId);
            $imageStatement->execute();
            $imageStatement->bind_result($imagePath);
            while ($imageStatement->fetch()) {
                $images[] = $imagePath;
            }
            $imageStatement->close();
        }
    } catch (mysqli_sql_exception $exception) {
        error_log('INRI pop-up event gallery detail failed: ' . $exception->getMessage());
        http_response_code(503);
        $galleryError = true;
    }
}

if (!isset($galleryError) && ($event === null || count($images) === 0)) {
    http_response_code(404);
}

$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$pageTitle = $event === null ? 'Pop-up Event — INRI' : $event['title'] . ' — INRI Gallery';
$bodyClass = 'interior-page information-page';

include __DIR__ . '/layout/header.php';
?>

<main class="information-main gallery-event-main">
    <?php if (isset($galleryError)): ?>
        <p class="gallery-empty-state" role="alert">This pop-up event gallery is temporarily unavailable.</p>
    <?php elseif ($event === null || count($images) === 0): ?>
        <section class="gallery-event-not-found">
            <p class="information-eyebrow">1NRI WORLDWIDE / GALLERY</p>
            <h1>EVENT NOT FOUND</h1>
            <a class="gallery-back-link" href="<?php echo $escape(app_url('views/gallery.php')); ?>">BACK TO POP-UP EVENTS</a>
        </section>
    <?php else: ?>
        <?php
        $eventTimestamp = strtotime($event['event_date']);
        $formattedDate = $eventTimestamp === false ? '' : date('F j, Y', $eventTimestamp);
        ?>
        <header class="gallery-event-heading">
            <a class="gallery-back-link" href="<?php echo $escape(app_url('views/gallery.php')); ?>">← POP-UP EVENTS</a>
            <p class="information-eyebrow">1NRI WORLDWIDE / GALLERY</p>
            <h1><?php echo $escape($event['title']); ?></h1>
            <p class="gallery-event-date"><?php echo $escape($formattedDate); ?></p>
        </header>
        <section class="gallery-event-photo-grid" aria-label="<?php echo $escape($event['title']); ?> photos">
            <?php foreach ($images as $index => $imagePath): ?>
                <figure class="gallery-event-photo">
                    <img
                        src="<?php echo $escape(app_url($imagePath)); ?>"
                        alt="<?php echo $escape($event['title'] . ' photo ' . ($index + 1)); ?>"
                        loading="lazy"
                    >
                </figure>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>
