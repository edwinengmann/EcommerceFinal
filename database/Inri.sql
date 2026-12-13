CREATE TABLE IF NOT EXISTS inri_brands (
    brand_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    brand_name VARCHAR(150) NOT NULL UNIQUE,
    description TEXT DEFAULT NULL,
    logo VARCHAR(255) DEFAULT NULL,
    status ENUM('active','inactive') DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS inri_categories (
    category_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    category_name VARCHAR(150) NOT NULL UNIQUE,
    description TEXT DEFAULT NULL,
    image VARCHAR(255) DEFAULT NULL,
    status ENUM('active','inactive') DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS inri_customer (
    customer_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    email VARCHAR(191) NOT NULL UNIQUE,
    phone VARCHAR(30) DEFAULT NULL,
    password VARCHAR(255) NOT NULL,
    profile_image VARCHAR(255) DEFAULT NULL,
    role ENUM('customer','admin') DEFAULT 'customer',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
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
INSERT INTO inri_images (image_section, owner_id, image_path, alt_text, sort_order, is_cover)
VALUES
    ('site', 0, 'images/inri-logo.png', '1NRI logo', 0, 1),
    ('site', 0, 'images/inri-campaign.jpg', '1NRI home page image', 0, 1),
    ('site', 0, 'images/about-1nri.jpg', '1NRI Worldwide brand story image', 0, 1)
ON DUPLICATE KEY UPDATE alt_text = VALUES(alt_text);
CREATE TABLE IF NOT EXISTS inri_password_reset_tokens (
    reset_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_inri_password_reset_customer FOREIGN KEY (customer_id)
        REFERENCES inri_customer(customer_id) ON DELETE CASCADE,
    INDEX idx_inri_password_reset_customer_created (customer_id, created_at),
    INDEX idx_inri_password_reset_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS inri_customer_addresses (
    address_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_id INT UNSIGNED NOT NULL,
    address_label VARCHAR(80) NOT NULL DEFAULT 'Saved address',
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    country VARCHAR(100) NOT NULL,
    region VARCHAR(100) DEFAULT NULL,
    address TEXT NOT NULL,
    apartment VARCHAR(200) DEFAULT NULL,
    phone VARCHAR(30) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_inri_customer_addresses_customer FOREIGN KEY (customer_id)
        REFERENCES inri_customer(customer_id) ON DELETE CASCADE,
    INDEX idx_inri_customer_addresses_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS inri_products (
    product_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    brand_id INT UNSIGNED DEFAULT NULL,
    category_id INT UNSIGNED NOT NULL,
    product_name VARCHAR(200) NOT NULL,
    product_description TEXT DEFAULT NULL,
    sku VARCHAR(100) DEFAULT NULL UNIQUE,
    price DECIMAL(10,2) NOT NULL,
    sale_price DECIMAL(10,2) DEFAULT NULL,
    size VARCHAR(30) DEFAULT NULL,
    color VARCHAR(60) DEFAULT NULL,
    stock_quantity INT UNSIGNED DEFAULT 0,
    product_image VARCHAR(255) DEFAULT NULL,
    status ENUM('active','inactive') DEFAULT 'active',
    is_featured TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_inri_products_brand FOREIGN KEY (brand_id)
        REFERENCES inri_brands(brand_id) ON DELETE SET NULL,
    CONSTRAINT fk_inri_products_category FOREIGN KEY (category_id)
        REFERENCES inri_categories(category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS inri_cart (
    cart_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_id INT UNSIGNED DEFAULT NULL,
    product_id INT UNSIGNED NOT NULL,
    quantity INT UNSIGNED DEFAULT 1,
    selected_size VARCHAR(30) DEFAULT NULL,
    selected_color VARCHAR(60) DEFAULT NULL,
    added_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_inri_cart_customer FOREIGN KEY (customer_id)
        REFERENCES inri_customer(customer_id) ON DELETE CASCADE,
    CONSTRAINT fk_inri_cart_product FOREIGN KEY (product_id)
        REFERENCES inri_products(product_id) ON DELETE CASCADE,
    INDEX idx_inri_cart_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS inri_orders (
    order_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_id INT UNSIGNED DEFAULT NULL,
    order_number VARCHAR(50) NOT NULL UNIQUE,
    customer_name VARCHAR(200) NOT NULL,
    customer_email VARCHAR(191) NOT NULL,
    customer_phone VARCHAR(30) NOT NULL,
    delivery_address TEXT NOT NULL,
    delivery_apartment VARCHAR(200) DEFAULT NULL,
    delivery_zone VARCHAR(20) DEFAULT NULL,
    delivery_city VARCHAR(100) NOT NULL,
    delivery_region VARCHAR(100) DEFAULT NULL,
    delivery_country VARCHAR(100) DEFAULT 'Ghana',
    subtotal DECIMAL(10,2) DEFAULT 0.00,
    delivery_fee DECIMAL(10,2) DEFAULT 0.00,
    discount DECIMAL(10,2) DEFAULT 0.00,
    promo_code VARCHAR(50) DEFAULT NULL,
    total_amount DECIMAL(10,2) DEFAULT 0.00,
    currency CHAR(3) DEFAULT 'GHS',
    order_status ENUM('pending','processing','shipped','delivered','cancelled') DEFAULT 'pending',
    payment_status ENUM('unpaid','pending','paid','failed','refunded') DEFAULT 'unpaid',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_inri_orders_customer FOREIGN KEY (customer_id)
        REFERENCES inri_customer(customer_id) ON DELETE SET NULL,
    INDEX idx_inri_orders_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS inri_promo_codes (
    promo_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL UNIQUE,
    discount_type ENUM('fixed','percentage') NOT NULL,
    discount_value DECIMAL(10,2) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_inri_promo_codes_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS inri_orderdetails (
    orderdetail_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id INT UNSIGNED NOT NULL,
    product_id INT UNSIGNED DEFAULT NULL,
    product_name VARCHAR(200) NOT NULL,
    sku VARCHAR(100) DEFAULT NULL,
    selected_size VARCHAR(30) DEFAULT NULL,
    selected_color VARCHAR(60) DEFAULT NULL,
    unit_price DECIMAL(10,2) NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    line_total DECIMAL(10,2) NOT NULL,
    CONSTRAINT fk_inri_orderdetails_order FOREIGN KEY (order_id)
        REFERENCES inri_orders(order_id) ON DELETE CASCADE,
    CONSTRAINT fk_inri_orderdetails_product FOREIGN KEY (product_id)
        REFERENCES inri_products(product_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS inri_payment (
    payment_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id INT UNSIGNED NOT NULL,
    payment_method VARCHAR(50) DEFAULT 'Paystack',
    transaction_reference VARCHAR(191) DEFAULT NULL UNIQUE,
    amount DECIMAL(10,2) NOT NULL,
    currency CHAR(3) DEFAULT 'GHS',
    payment_status ENUM('initiated','pending','successful','failed','refunded') DEFAULT 'initiated',
    payment_channel VARCHAR(50) DEFAULT NULL,
    gateway_response TEXT DEFAULT NULL,
    paid_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_inri_payment_order FOREIGN KEY (order_id)
        REFERENCES inri_orders(order_id) ON DELETE RESTRICT,
    INDEX idx_inri_payment_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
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
