<?php

function save_store_image_upload($file, $directoryName)
{
    // Newsletter photos can also live inside folders the web server already owns,
    // for hosts where PHP may not create new folders directly under images/.
    $directories = ['products', 'customers', 'gallery', 'newsletter', 'gallery/newsletter', 'products/newsletter'];
    if (!in_array($directoryName, $directories, true)) {
        throw new InvalidArgumentException('The image destination is not valid.');
    }

    if (!is_array($file) || !isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if (
        $file['error'] !== UPLOAD_ERR_OK ||
        !isset($file['tmp_name'], $file['size']) ||
        !is_string($file['tmp_name']) ||
        !is_uploaded_file($file['tmp_name'])
    ) {
        throw new InvalidArgumentException('The image upload could not be verified.');
    }

    if ((int) $file['size'] < 1 || (int) $file['size'] > 5 * 1024 * 1024) {
        throw new InvalidArgumentException('Images must be smaller than 5 MB.');
    }

    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($file['tmp_name']);
    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($extensions[$mimeType]) || getimagesize($file['tmp_name']) === false) {
        throw new InvalidArgumentException('Use a valid JPG, PNG, or WebP image.');
    }

    $relativeDirectory = 'images/' . $directoryName;
    $uploadDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $directoryName);
    if (!is_dir($uploadDirectory) && !@mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
        throw new RuntimeException('The image folder could not be created.');
    }
    if (!is_writable($uploadDirectory)) {
        throw new RuntimeException('The image folder is not writable.');
    }

    $fileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mimeType];
    if (!move_uploaded_file($file['tmp_name'], $uploadDirectory . DIRECTORY_SEPARATOR . $fileName)) {
        throw new RuntimeException('The image could not be saved.');
    }

    return $relativeDirectory . '/' . $fileName;
}

function register_store_image($connection, $section, $ownerId, $imagePath, $sortOrder = 0, $isCover = 0, $altText = null)
{
    $sections = ['product', 'gallery', 'category', 'brand', 'customer', 'site'];
    if (
        !($connection instanceof mysqli) ||
        !in_array($section, $sections, true) ||
        !is_int($ownerId) ||
        $ownerId < 0 ||
        ($section !== 'site' && $ownerId < 1) ||
        !is_string($imagePath) ||
        $imagePath === '' ||
        strlen($imagePath) > 255 ||
        !is_int($sortOrder) ||
        $sortOrder < 0 ||
        !in_array($isCover, [0, 1], true) ||
        ($altText !== null && (!is_string($altText) || strlen($altText) > 255))
    ) {
        throw new InvalidArgumentException('The image information is not valid.');
    }

    $statement = $connection->prepare(
        'INSERT INTO inri_images (image_section, owner_id, image_path, sort_order, is_cover, alt_text)
        VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE sort_order = VALUES(sort_order), is_cover = VALUES(is_cover), alt_text = VALUES(alt_text)'
    );
    $statement->bind_param('sisiis', $section, $ownerId, $imagePath, $sortOrder, $isCover, $altText);
    $statement->execute();
    $imageId = (int) $connection->insert_id;
    $statement->close();

    return $imageId;
}

function delete_store_images($connection, $section, $ownerId)
{
    $sections = ['product', 'gallery', 'category', 'brand', 'customer', 'site'];
    if (
        !($connection instanceof mysqli) ||
        !in_array($section, $sections, true) ||
        !is_int($ownerId) ||
        $ownerId < 0 ||
        ($section !== 'site' && $ownerId < 1)
    ) {
        throw new InvalidArgumentException('The image collection is not valid.');
    }

    $statement = $connection->prepare(
        'DELETE FROM inri_images WHERE image_section = ? AND owner_id = ?'
    );
    $statement->bind_param('si', $section, $ownerId);
    $statement->execute();
    $statement->close();
}

function discard_store_image_upload($imagePath, $directoryName)
{
    if (
        !in_array($directoryName, ['products', 'customers', 'gallery'], true) ||
        !is_string($imagePath) ||
        !preg_match('~^images/' . preg_quote($directoryName, '~') . '/[a-f0-9]{32}\.(jpg|png|webp)$~', $imagePath)
    ) {
        return;
    }

    $absolutePath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $imagePath);
    if (is_file($absolutePath)) {
        unlink($absolutePath);
    }
}
