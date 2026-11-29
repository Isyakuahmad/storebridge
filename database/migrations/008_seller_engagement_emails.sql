-- Opt-in seller engagement email reminders (up to three per week).
ALTER TABLE users
  ADD COLUMN engagement_email_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER account_status;

CREATE TABLE seller_engagement_email_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  scheduled_date DATE NOT NULL,
  campaign_key VARCHAR(40) NOT NULL,
  status ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 1,
  last_error VARCHAR(500) NULL,
  sent_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_seller_engagement_user_date (user_id, scheduled_date),
  INDEX idx_seller_engagement_status_date (status, scheduled_date),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
