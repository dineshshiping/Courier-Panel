-- =====================================================================
-- Migration 004: बदलाव रिकॉर्ड (audit_log), login_attempts,
-- B2C/B2B अलग वॉल्यूमैट्रिक डिवाइजर सेटिंग
-- दोबारा चलाने पर भी सुरक्षित (IF NOT EXISTS / INSERT IGNORE)।
-- =====================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `audit_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `actor_type` ENUM('admin','customer','api','system') NOT NULL,
  `actor_id` INT UNSIGNED NULL DEFAULT NULL,
  `actor_name` VARCHAR(100) NULL DEFAULT NULL,
  `api_key_id` INT UNSIGNED NULL DEFAULT NULL,
  `source` ENUM('manual','import','api','system') NOT NULL DEFAULT 'manual',
  `action` VARCHAR(30) NOT NULL,
  `entity` VARCHAR(30) NOT NULL,
  `entity_id` INT UNSIGNED NULL DEFAULT NULL,
  `entity_ref` VARCHAR(100) NULL DEFAULT NULL,
  `customer_id` INT UNSIGNED NULL DEFAULT NULL,
  `changes` LONGTEXT NULL COMMENT 'JSON: {"field":[old,new]}',
  `note` VARCHAR(500) NULL DEFAULT NULL,
  `ip` VARCHAR(45) NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_audit_created` (`created_at`),
  KEY `idx_audit_entity` (`entity`, `entity_id`),
  KEY `idx_audit_customer` (`customer_id`, `created_at`),
  KEY `idx_audit_ref` (`entity_ref`),
  KEY `idx_audit_actor` (`actor_type`, `actor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(150) NOT NULL,
  `ip` VARCHAR(45) NOT NULL,
  `attempted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_login_attempts_user` (`username`, `attempted_at`),
  KEY `idx_login_attempts_ip` (`ip`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- पुरानी एक ही "vol_divisor" सेटिंग हो तो वही दोनों में, वरना 5000
INSERT IGNORE INTO `settings` (`name`, `value`)
  SELECT 'vol_divisor_b2c', COALESCE((SELECT `value` FROM `settings` WHERE `name` = 'vol_divisor'), '5000');
INSERT IGNORE INTO `settings` (`name`, `value`)
  SELECT 'vol_divisor_b2b', COALESCE((SELECT `value` FROM `settings` WHERE `name` = 'vol_divisor'), '5000');
