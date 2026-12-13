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
