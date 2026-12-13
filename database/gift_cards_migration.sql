-- Gift cards: the cards, their spending history, and two columns on orders.
-- The site creates these automatically; run this in phpMyAdmin only if it cannot.
-- If the ALTER TABLE says "Duplicate column", the columns already exist: that is fine.

CREATE TABLE IF NOT EXISTS inri_gift_cards (
    gift_card_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(30) DEFAULT NULL,
    initial_amount DECIMAL(10,2) NOT NULL,
    balance DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    currency CHAR(3) NOT NULL DEFAULT 'GHS',
    status ENUM('pending','active','disabled','failed') NOT NULL DEFAULT 'pending',
    source ENUM('purchase','admin') NOT NULL DEFAULT 'purchase',
    send_to ENUM('self','someone') NOT NULL DEFAULT 'self',
    purchaser_customer_id INT UNSIGNED DEFAULT NULL,
    purchaser_name VARCHAR(200) DEFAULT NULL,
    purchaser_email VARCHAR(191) NOT NULL,
    recipient_name VARCHAR(200) DEFAULT NULL,
    recipient_email VARCHAR(191) NOT NULL,
    sender_name VARCHAR(100) DEFAULT NULL,
    message VARCHAR(500) DEFAULT NULL,
    payment_reference VARCHAR(191) DEFAULT NULL,
    payment_channel VARCHAR(50) DEFAULT NULL,
    paid_at DATETIME DEFAULT NULL,
    expires_at DATE DEFAULT NULL,
    email_sent_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_inri_gift_cards_code (code),
    UNIQUE KEY uq_inri_gift_cards_reference (payment_reference),
    INDEX idx_inri_gift_cards_purchaser (purchaser_customer_id),
    INDEX idx_inri_gift_cards_recipient (recipient_email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS inri_gift_card_transactions (
    transaction_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    gift_card_id INT UNSIGNED NOT NULL,
    order_id INT UNSIGNED DEFAULT NULL,
    amount DECIMAL(10,2) NOT NULL,
    type ENUM('redeem','adjust') NOT NULL DEFAULT 'redeem',
    status ENUM('held','completed','reversed') NOT NULL DEFAULT 'completed',
    note VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_inri_gift_tx_card FOREIGN KEY (gift_card_id)
        REFERENCES inri_gift_cards(gift_card_id) ON DELETE CASCADE,
    INDEX idx_inri_gift_tx_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE inri_orders
    ADD COLUMN gift_card_code VARCHAR(30) DEFAULT NULL,
    ADD COLUMN gift_card_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00;
