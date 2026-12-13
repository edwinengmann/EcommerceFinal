-- Run once on existing INRI databases to enable checkout, promo codes, saved addresses, and Paystack payments.
ALTER TABLE inri_orders
    ADD COLUMN delivery_apartment VARCHAR(200) DEFAULT NULL AFTER delivery_address,
    ADD COLUMN delivery_zone VARCHAR(20) DEFAULT NULL AFTER delivery_apartment,
    ADD COLUMN promo_code VARCHAR(50) DEFAULT NULL AFTER discount;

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
