-- Newsletter: subscribers, campaigns and per-subscriber send status.
-- The site creates these automatically; run this in phpMyAdmin only if it cannot.

CREATE TABLE IF NOT EXISTS inri_newsletter_subscribers (
    subscriber_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(191) NOT NULL,
    customer_id INT UNSIGNED DEFAULT NULL,
    status ENUM('subscribed','unsubscribed') NOT NULL DEFAULT 'subscribed',
    unsubscribe_token CHAR(40) NOT NULL,
    source VARCHAR(30) DEFAULT NULL,
    subscribed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    unsubscribed_at DATETIME DEFAULT NULL,
    UNIQUE KEY uq_inri_newsletter_email (email),
    UNIQUE KEY uq_inri_newsletter_token (unsubscribe_token),
    INDEX idx_inri_newsletter_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS inri_newsletter_campaigns (
    campaign_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subject VARCHAR(150) NOT NULL,
    preview_text VARCHAR(200) DEFAULT NULL,
    heading VARCHAR(150) DEFAULT NULL,
    body TEXT NOT NULL,
    image_url VARCHAR(255) DEFAULT NULL,
    button_label VARCHAR(40) DEFAULT NULL,
    button_url VARCHAR(255) DEFAULT NULL,
    status ENUM('draft','sending','sent') NOT NULL DEFAULT 'draft',
    created_by INT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    started_at DATETIME DEFAULT NULL,
    finished_at DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS inri_newsletter_sends (
    campaign_id INT UNSIGNED NOT NULL,
    subscriber_id INT UNSIGNED NOT NULL,
    status ENUM('pending','sending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
    claim_token CHAR(16) DEFAULT NULL,
    claimed_at DATETIME DEFAULT NULL,
    sent_at DATETIME DEFAULT NULL,
    PRIMARY KEY (campaign_id, subscriber_id),
    INDEX idx_inri_newsletter_sends_status (campaign_id, status),
    INDEX idx_inri_newsletter_sends_sent (sent_at),
    CONSTRAINT fk_inri_newsletter_sends_campaign FOREIGN KEY (campaign_id)
        REFERENCES inri_newsletter_campaigns(campaign_id) ON DELETE CASCADE,
    CONSTRAINT fk_inri_newsletter_sends_subscriber FOREIGN KEY (subscriber_id)
        REFERENCES inri_newsletter_subscribers(subscriber_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
