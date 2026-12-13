-- Run once on existing INRI databases to register media and enable pop-up galleries.
-- Deploy the project images/ directory alongside the database so the stored paths resolve.
CREATE TABLE IF NOT EXISTS inri_images (
    image_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    image_section ENUM('product','gallery','category','brand','customer','site') NOT NULL,
    owner_id INT UNSIGNED NOT NULL DEFAULT 0,
    image_path VARCHAR(255) NOT NULL,
    alt_text VARCHAR(255) DEFAULT NULL,
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    is_cover TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_inri_images_owner_path (image_section, owner_id, image_path(180)),
    INDEX idx_inri_images_section_owner (image_section, owner_id, sort_order, image_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO inri_images (image_section, owner_id, image_path, sort_order, is_cover)
SELECT 'product', product_id, product_image, 0, 1
FROM inri_products
WHERE product_image IS NOT NULL AND product_image <> ''
ON DUPLICATE KEY UPDATE is_cover = VALUES(is_cover);

INSERT INTO inri_images (image_section, owner_id, image_path, sort_order, is_cover)
SELECT 'category', category_id, image, 0, 1
FROM inri_categories
WHERE image IS NOT NULL AND image <> ''
ON DUPLICATE KEY UPDATE is_cover = VALUES(is_cover);

INSERT INTO inri_images (image_section, owner_id, image_path, sort_order, is_cover)
SELECT 'brand', brand_id, logo, 0, 1
FROM inri_brands
WHERE logo IS NOT NULL AND logo <> ''
ON DUPLICATE KEY UPDATE is_cover = VALUES(is_cover);

INSERT INTO inri_images (image_section, owner_id, image_path, sort_order, is_cover)
SELECT 'customer', customer_id, profile_image, 0, 1
FROM inri_customer
WHERE profile_image IS NOT NULL AND profile_image <> ''
ON DUPLICATE KEY UPDATE is_cover = VALUES(is_cover);

INSERT INTO inri_images (image_section, owner_id, image_path, alt_text, sort_order, is_cover)
VALUES
    ('site', 0, 'images/inri-logo.png', '1NRI logo', 0, 1),
    ('site', 0, 'images/inri-campaign.jpg', '1NRI home page image', 0, 1),
    ('site', 0, 'images/about-1nri.jpg', '1NRI Worldwide brand story image', 0, 1)
ON DUPLICATE KEY UPDATE alt_text = VALUES(alt_text);

CREATE TABLE IF NOT EXISTS inri_gallery_events (
    event_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    event_date DATE NOT NULL,
    cover_image_id INT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_inri_gallery_events_cover FOREIGN KEY (cover_image_id)
        REFERENCES inri_images(image_id) ON DELETE SET NULL,
    INDEX idx_inri_gallery_events_date (event_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
