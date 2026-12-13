-- Attempt limits (sign-in guessing, mass sign-ups, newsletter spam, gift card code guessing).
-- The site creates this table by itself; run this in phpMyAdmin only if it cannot.
CREATE TABLE IF NOT EXISTS inri_rate_limits (
    hit_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bucket VARCHAR(40) NOT NULL,
    key_hash CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_inri_rate_limits_lookup (bucket, key_hash, created_at),
    INDEX idx_inri_rate_limits_age (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
