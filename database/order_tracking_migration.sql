-- Order tracking: tracking numbers, courier details and tracking history.
-- The site creates these automatically; run this in phpMyAdmin only if that fails
-- (for example if your database user is not allowed to ALTER tables).

ALTER TABLE inri_orders
    ADD COLUMN tracking_number VARCHAR(30) DEFAULT NULL,
    ADD COLUMN courier_name VARCHAR(100) DEFAULT NULL,
    ADD COLUMN courier_tracking_number VARCHAR(100) DEFAULT NULL,
    ADD COLUMN courier_tracking_url VARCHAR(255) DEFAULT NULL,
    ADD COLUMN estimated_delivery DATE DEFAULT NULL,
    ADD UNIQUE INDEX uq_inri_orders_tracking (tracking_number);

CREATE TABLE IF NOT EXISTS inri_order_tracking (
    tracking_event_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id INT UNSIGNED NOT NULL,
    stage VARCHAR(30) NOT NULL,
    title VARCHAR(150) NOT NULL,
    location VARCHAR(150) DEFAULT NULL,
    note TEXT DEFAULT NULL,
    created_by INT UNSIGNED DEFAULT NULL,
    email_sent TINYINT(1) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_inri_order_tracking_order FOREIGN KEY (order_id)
        REFERENCES inri_orders(order_id) ON DELETE CASCADE,
    INDEX idx_inri_order_tracking_order (order_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
