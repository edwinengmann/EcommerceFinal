<?php
require_once __DIR__ . '/../core/admin_helpers.php';

$destination = 'views/admin/galleries.php';
admin_require_post($destination);

$mode = isset($_POST['mode']) && is_string($_POST['mode']) ? $_POST['mode'] : '';
$uploadedPaths = [];
$connection = null;
$transactionStarted = false;

$readId = static function ($field) {
    $value = isset($_POST[$field]) && is_string($_POST[$field]) ? $_POST[$field] : '';
    $id = filter_var($value, FILTER_VALIDATE_INT);
    if ($id === false || $id < 1) {
        throw new InvalidArgumentException('Choose a valid pop-up event.');
    }
    return $id;
};
$readEventDate = static function () {
    $value = isset($_POST['event_date']) && is_string($_POST['event_date'])
        ? $_POST['event_date']
        : '';
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    $dateErrors = DateTime::getLastErrors();
    if (
        $date === false
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $date->format('Y-m-d') !== $value
    ) {
        throw new InvalidArgumentException('Enter a valid date for the event.');
    }
    return $value;
};
$readTitle = static function () {
    $title = isset($_POST['title']) && is_string($_POST['title']) ? trim($_POST['title']) : '';
    if ($title === '' || strlen($title) > 200) {
        throw new InvalidArgumentException('Enter an event name between 1 and 200 characters.');
    }
    return $title;
};
$saveUploads = static function ($files) use (&$uploadedPaths) {
    if ($files === null) {
        return [];
    }
    if (
        !is_array($files)
        || !isset($files['name'], $files['type'], $files['tmp_name'], $files['error'], $files['size'])
        || !is_array($files['name'])
        || !is_array($files['type'])
        || !is_array($files['tmp_name'])
        || !is_array($files['error'])
        || !is_array($files['size'])
    ) {
        throw new InvalidArgumentException('Select one or more valid image files.');
    }

    $fileCount = count($files['name']);
    if (
        $fileCount === 0
        || $fileCount > 20
        || count($files['type']) !== $fileCount
        || count($files['tmp_name']) !== $fileCount
        || count($files['error']) !== $fileCount
        || count($files['size']) !== $fileCount
    ) {
        throw new InvalidArgumentException('Upload between 1 and 20 images at a time.');
    }

    $paths = [];
    for ($index = 0; $index < $fileCount; $index++) {
        if ((int) $files['error'][$index] === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $file = [
            'name' => $files['name'][$index],
            'type' => $files['type'][$index],
            'tmp_name' => $files['tmp_name'][$index],
            'error' => $files['error'][$index],
            'size' => $files['size'][$index],
        ];
        $path = save_store_image_upload($file, 'gallery');
        $paths[] = $path;
        $uploadedPaths[] = $path;
    }

    return $paths;
};
$cleanupUploads = static function () use (&$uploadedPaths) {
    foreach ($uploadedPaths as $path) {
        discard_store_image_upload($path, 'gallery');
    }
};

try {
    $connection = (new Database())->getConnection();

    if ($mode === 'create') {
        $title = $readTitle();
        $eventDate = $readEventDate();
        $imagePaths = $saveUploads($_FILES['gallery_images'] ?? null);
        if (count($imagePaths) === 0) {
            throw new InvalidArgumentException('Choose at least one photo for the new event gallery.');
        }

        $connection->begin_transaction();
        $transactionStarted = true;
        $statement = $connection->prepare(
            'INSERT INTO inri_gallery_events (title, event_date) VALUES (?, ?)'
        );
        $statement->bind_param('ss', $title, $eventDate);
        $statement->execute();
        $eventId = (int) $connection->insert_id;
        $statement->close();

        $coverImageId = 0;
        foreach ($imagePaths as $sortOrder => $imagePath) {
            $imageId = register_store_image(
                $connection,
                'gallery',
                $eventId,
                $imagePath,
                $sortOrder,
                0,
                $title . ' photo ' . ($sortOrder + 1)
            );
            if ($sortOrder === 0) {
                $coverImageId = $imageId;
            }
        }

        $coverImageStatement = $connection->prepare(
            'UPDATE inri_images SET is_cover = 1
            WHERE image_id = ? AND image_section = \'gallery\' AND owner_id = ?'
        );
        $coverImageStatement->bind_param('ii', $coverImageId, $eventId);
        $coverImageStatement->execute();
        $coverImageStatement->close();
        $coverStatement = $connection->prepare(
            'UPDATE inri_gallery_events SET cover_image_id = ? WHERE event_id = ?'
        );
        $coverStatement->bind_param('ii', $coverImageId, $eventId);
        $coverStatement->execute();
        $coverStatement->close();
        $connection->commit();
        $transactionStarted = false;

        admin_redirect_message('Pop-up event gallery created. You can now select its cover photo or add more images.', 'success', $destination . '#gallery-' . $eventId);
    }

    if ($mode === 'save') {
        $eventId = $readId('event_id');
        $title = $readTitle();
        $eventDate = $readEventDate();
        $coverImageValue = isset($_POST['cover_image_id']) && is_string($_POST['cover_image_id'])
            ? $_POST['cover_image_id']
            : '0';
        $coverImageId = filter_var($coverImageValue, FILTER_VALIDATE_INT);
        if ($coverImageId === false || $coverImageId < 0) {
            throw new InvalidArgumentException('Choose a valid cover image.');
        }

        $connection->begin_transaction();
        $transactionStarted = true;
        $eventStatement = $connection->prepare(
            'SELECT event_id FROM inri_gallery_events WHERE event_id = ? FOR UPDATE'
        );
        $eventStatement->bind_param('i', $eventId);
        $eventStatement->execute();
        $eventStatement->store_result();
        $eventExists = $eventStatement->num_rows === 1;
        $eventStatement->close();
        if (!$eventExists) {
            throw new InvalidArgumentException('That pop-up event no longer exists.');
        }

        $imageSection = 'gallery';
        if ($coverImageId > 0) {
            $coverStatement = $connection->prepare(
                'SELECT image_id FROM inri_images
                WHERE image_id = ? AND image_section = ? AND owner_id = ? LIMIT 1'
            );
            $coverStatement->bind_param('isi', $coverImageId, $imageSection, $eventId);
            $coverStatement->execute();
            $coverStatement->bind_result($verifiedCoverId);
            if (!$coverStatement->fetch()) {
                $coverStatement->close();
                throw new InvalidArgumentException('The selected cover photo does not belong to this event.');
            }
            $coverStatement->close();
        }

        $resetCoverStatement = $connection->prepare(
            'UPDATE inri_images SET is_cover = 0 WHERE image_section = ? AND owner_id = ?'
        );
        $resetCoverStatement->bind_param('si', $imageSection, $eventId);
        $resetCoverStatement->execute();
        $resetCoverStatement->close();
        if ($coverImageId > 0) {
            $setCoverStatement = $connection->prepare(
                'UPDATE inri_images SET is_cover = 1
                WHERE image_id = ? AND image_section = ? AND owner_id = ?'
            );
            $setCoverStatement->bind_param('isi', $coverImageId, $imageSection, $eventId);
            $setCoverStatement->execute();
            $setCoverStatement->close();
        }

        $updateStatement = $coverImageId > 0
            ? $connection->prepare('UPDATE inri_gallery_events SET title = ?, event_date = ?, cover_image_id = ? WHERE event_id = ?')
            : $connection->prepare('UPDATE inri_gallery_events SET title = ?, event_date = ?, cover_image_id = NULL WHERE event_id = ?');
        if ($coverImageId > 0) {
            $updateStatement->bind_param('ssii', $title, $eventDate, $coverImageId, $eventId);
        } else {
            $updateStatement->bind_param('ssi', $title, $eventDate, $eventId);
        }
        $updateStatement->execute();
        $updateStatement->close();
        $connection->commit();
        $transactionStarted = false;

        admin_redirect_message('Pop-up event details and cover photo saved.', 'success', $destination . '#gallery-' . $eventId);
    }

    if ($mode === 'upload') {
        $eventId = $readId('event_id');
        $imagePaths = $saveUploads($_FILES['gallery_images'] ?? null);
        if (count($imagePaths) === 0) {
            throw new InvalidArgumentException('Choose at least one photo to upload.');
        }

        $connection->begin_transaction();
        $transactionStarted = true;
        $eventStatement = $connection->prepare(
            'SELECT cover_image_id FROM inri_gallery_events WHERE event_id = ? FOR UPDATE'
        );
        $eventStatement->bind_param('i', $eventId);
        $eventStatement->execute();
        $eventStatement->bind_result($currentCoverPath);
        if (!$eventStatement->fetch()) {
            $eventStatement->close();
            throw new InvalidArgumentException('That pop-up event no longer exists.');
        }
        $eventStatement->close();

        $imageSection = 'gallery';
        $orderStatement = $connection->prepare(
            'SELECT COALESCE(MAX(sort_order), -1) + 1 FROM inri_images
            WHERE image_section = ? AND owner_id = ?'
        );
        $orderStatement->bind_param('si', $imageSection, $eventId);
        $orderStatement->execute();
        $orderStatement->bind_result($nextSortOrder);
        $orderStatement->fetch();
        $orderStatement->close();

        $firstImageId = 0;
        foreach ($imagePaths as $index => $imagePath) {
            $sortOrder = (int) $nextSortOrder + $index;
            $imageId = register_store_image(
                $connection,
                'gallery',
                $eventId,
                $imagePath,
                $sortOrder,
                0,
                'Pop-up event photo ' . ($index + 1)
            );
            if ($index === 0) {
                $firstImageId = $imageId;
            }
        }

        if ($currentCoverPath === null) {
            $coverFlag = 1;
            $coverStatement = $connection->prepare(
                'UPDATE inri_images SET is_cover = ?
                WHERE image_id = ? AND image_section = \'gallery\' AND owner_id = ?'
            );
            $coverStatement->bind_param('iii', $coverFlag, $firstImageId, $eventId);
            $coverStatement->execute();
            $coverStatement->close();
            $coverEventStatement = $connection->prepare(
                'UPDATE inri_gallery_events SET cover_image_id = ? WHERE event_id = ?'
            );
            $coverEventStatement->bind_param('ii', $firstImageId, $eventId);
            $coverEventStatement->execute();
            $coverEventStatement->close();
        }

        $connection->commit();
        $transactionStarted = false;
        admin_redirect_message('Photos uploaded to the pop-up event.', 'success', $destination . '#gallery-' . $eventId);
    }

    if ($mode === 'delete_image') {
        $eventId = $readId('event_id');
        $imageId = $readId('image_id');

        $connection->begin_transaction();
        $transactionStarted = true;
        $imageStatement = $connection->prepare(
            'SELECT image_path FROM inri_images
            WHERE image_id = ? AND image_section = \'gallery\' AND owner_id = ? FOR UPDATE'
        );
        $imageStatement->bind_param('ii', $imageId, $eventId);
        $imageStatement->execute();
        $imageStatement->bind_result($imagePath);
        if (!$imageStatement->fetch()) {
            $imageStatement->close();
            throw new InvalidArgumentException('That photo no longer exists in this event.');
        }
        $imageStatement->close();

        $eventStatement = $connection->prepare(
            'SELECT cover_image_id FROM inri_gallery_events WHERE event_id = ? FOR UPDATE'
        );
        $eventStatement->bind_param('i', $eventId);
        $eventStatement->execute();
        $eventStatement->bind_result($currentCoverPath);
        if (!$eventStatement->fetch()) {
            $eventStatement->close();
            throw new InvalidArgumentException('That pop-up event no longer exists.');
        }
        $eventStatement->close();

        $deleteStatement = $connection->prepare(
            'DELETE FROM inri_images
            WHERE image_id = ? AND image_section = \'gallery\' AND owner_id = ?'
        );
        $deleteStatement->bind_param('ii', $imageId, $eventId);
        $deleteStatement->execute();
        $deleteStatement->close();

        if ((int) $currentCoverPath === $imageId) {
            $nextCoverImageId = null;
            $nextCoverStatement = $connection->prepare(
                'SELECT image_id FROM inri_images
                WHERE image_section = \'gallery\' AND owner_id = ?
                ORDER BY sort_order ASC, image_id ASC LIMIT 1'
            );
            $nextCoverStatement->bind_param('i', $eventId);
            $nextCoverStatement->execute();
            $nextCoverStatement->bind_result($nextCoverImageId);
            $nextCoverStatement->fetch();
            $nextCoverStatement->close();

            if ($nextCoverImageId !== null) {
                $nextCoverFlag = 1;
                $nextCoverImageStatement = $connection->prepare(
                    'UPDATE inri_images SET is_cover = ? WHERE image_id = ?'
                );
                $nextCoverImageStatement->bind_param('ii', $nextCoverFlag, $nextCoverImageId);
                $nextCoverImageStatement->execute();
                $nextCoverImageStatement->close();
                $coverStatement = $connection->prepare(
                    'UPDATE inri_gallery_events SET cover_image_id = ? WHERE event_id = ?'
                );
                $coverStatement->bind_param('ii', $nextCoverImageId, $eventId);
            } else {
                $coverStatement = $connection->prepare(
                    'UPDATE inri_gallery_events SET cover_image_id = NULL WHERE event_id = ?'
                );
                $coverStatement->bind_param('i', $eventId);
            }
            $coverStatement->execute();
            $coverStatement->close();
        }

        $connection->commit();
        $transactionStarted = false;
        discard_store_image_upload($imagePath, 'gallery');
        admin_redirect_message('Photo removed from the pop-up event.', 'success', $destination . '#gallery-' . $eventId);
    }

    if ($mode === 'delete_event') {
        $eventId = $readId('event_id');

        $connection->begin_transaction();
        $transactionStarted = true;
        $eventStatement = $connection->prepare(
            'SELECT event_id FROM inri_gallery_events WHERE event_id = ? FOR UPDATE'
        );
        $eventStatement->bind_param('i', $eventId);
        $eventStatement->execute();
        $eventStatement->store_result();
        $eventExists = $eventStatement->num_rows === 1;
        $eventStatement->close();
        if (!$eventExists) {
            throw new InvalidArgumentException('That pop-up event no longer exists.');
        }

        $imageStatement = $connection->prepare(
            'SELECT image_path FROM inri_images
            WHERE image_section = \'gallery\' AND owner_id = ?'
        );
        $imageStatement->bind_param('i', $eventId);
        $imageStatement->execute();
        $imageStatement->bind_result($imagePath);
        $pathsToDelete = [];
        while ($imageStatement->fetch()) {
            $pathsToDelete[] = $imagePath;
        }
        $imageStatement->close();

        $deleteImagesStatement = $connection->prepare(
            'DELETE FROM inri_images WHERE image_section = \'gallery\' AND owner_id = ?'
        );
        $deleteImagesStatement->bind_param('i', $eventId);
        $deleteImagesStatement->execute();
        $deleteImagesStatement->close();

        $deleteStatement = $connection->prepare(
            'DELETE FROM inri_gallery_events WHERE event_id = ?'
        );
        $deleteStatement->bind_param('i', $eventId);
        $deleteStatement->execute();
        $deleteStatement->close();
        $connection->commit();
        $transactionStarted = false;

        foreach ($pathsToDelete as $path) {
            discard_store_image_upload($path, 'gallery');
        }
        admin_redirect_message('Pop-up event gallery and its photos deleted.', 'success', $destination);
    }

    throw new InvalidArgumentException('Choose a valid gallery action.');
} catch (InvalidArgumentException $exception) {
    if ($connection instanceof mysqli && $transactionStarted) {
        $connection->rollback();
    }
    $cleanupUploads();
    admin_redirect_message($exception->getMessage(), 'error', $destination);
} catch (mysqli_sql_exception $exception) {
    if ($connection instanceof mysqli && $transactionStarted) {
        $connection->rollback();
    }
    $cleanupUploads();
    error_log('INRI pop-up event save failed: ' . $exception->getMessage());
    admin_redirect_message('The pop-up event could not be saved. Check database access and try again.', 'error', $destination);
} catch (RuntimeException $exception) {
    if ($connection instanceof mysqli && $transactionStarted) {
        $connection->rollback();
    }
    $cleanupUploads();
    error_log('INRI pop-up event image upload failed: ' . $exception->getMessage());
    admin_redirect_message($exception->getMessage(), 'error', $destination);
}
