-- =====================================================================
-- Courier Panel - डेटाबेस स्कीमा (लोकल / XAMPP के लिए)
-- यह फाइल courier_panel नाम का डेटाबेस खुद बनाती है।
-- Shared hosting पर database_shared_hosting.sql इस्तेमाल करें।
-- MySQL 5.7+ / MariaDB 10.3+ , InnoDB , utf8mb4
-- डिफ़ॉल्ट एडमिन: admin / Admin@123 (पहली लॉगिन पर पासवर्ड बदलना जरूरी)
-- =====================================================================

SET NAMES utf8mb4;

CREATE DATABASE IF NOT EXISTS `courier_panel` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `courier_panel`;

SET time_zone = '+05:30';
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `role` ENUM('admin','customer') NOT NULL DEFAULT 'customer',
  `customer_code` VARCHAR(20) NULL DEFAULT NULL,
  `name` VARCHAR(100) NOT NULL,
  `company_name` VARCHAR(150) NULL DEFAULT NULL,
  `username` VARCHAR(50) NOT NULL,
  `email` VARCHAR(150) NULL DEFAULT NULL,
  `phone` VARCHAR(15) NULL DEFAULT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `must_change_password` TINYINT(1) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `last_login_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_username` (`username`),
  UNIQUE KEY `uq_users_email` (`email`),
  UNIQUE KEY `uq_users_customer_code` (`customer_code`),
  KEY `idx_users_role` (`role`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `parcels` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_id` INT UNSIGNED NOT NULL,
  `booking_date` DATE NOT NULL,
  `order_id` VARCHAR(64) NULL DEFAULT NULL,
  `awb` VARCHAR(64) NOT NULL,
  `receiver_name` VARCHAR(120) NULL DEFAULT NULL,
  `receiver_mobile` VARCHAR(10) NULL DEFAULT NULL,
  `receiver_city` VARCHAR(80) NULL DEFAULT NULL,
  `receiver_pincode` CHAR(6) NULL DEFAULT NULL,
  `courier` VARCHAR(50) NOT NULL,
  `shipment_type` ENUM('B2C','B2B') NOT NULL DEFAULT 'B2C',
  `payment_type` ENUM('Prepaid','COD') NOT NULL DEFAULT 'Prepaid',
  `cod_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `status` ENUM('Booked','In-Transit','Delivered','RTO') NOT NULL DEFAULT 'Booked',
  `actual_weight` DECIMAL(10,3) NOT NULL DEFAULT 0.000,
  `length_cm` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  `width_cm` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  `height_cm` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  `vol_divisor` INT UNSIGNED NOT NULL DEFAULT 5000,
  `volumetric_weight` DECIMAL(10,3) NOT NULL DEFAULT 0.000,
  `charged_weight` DECIMAL(10,3) NOT NULL DEFAULT 0.000,
  `weight_basis` ENUM('Actual','Volumetric') NOT NULL DEFAULT 'Actual',
  `delivery_charge` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `rto_charge` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `other_charge` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `remarks` VARCHAR(500) NULL DEFAULT NULL,
  `source` ENUM('manual','import','api') NOT NULL DEFAULT 'manual',
  `status_updated_at` DATETIME NULL DEFAULT NULL,
  `delivered_at` DATE NULL DEFAULT NULL,
  `rto_at` DATE NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_parcels_awb` (`awb`),
  KEY `idx_parcels_cust_booking` (`customer_id`, `booking_date`),
  KEY `idx_parcels_cust_delivered` (`customer_id`, `delivered_at`),
  KEY `idx_parcels_cust_rto` (`customer_id`, `rto_at`),
  KEY `idx_parcels_status` (`status`),
  KEY `idx_parcels_courier` (`courier`),
  KEY `idx_parcels_booking` (`booking_date`),
  CONSTRAINT `fk_parcels_customer` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `settlements` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_id` INT UNSIGNED NOT NULL,
  `payment_date` DATE NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `direction` ENUM('paid','received') NOT NULL DEFAULT 'paid',
  `mode` VARCHAR(30) NOT NULL DEFAULT 'Bank Transfer',
  `reference_no` VARCHAR(64) NULL DEFAULT NULL,
  `remarks` VARCHAR(500) NULL DEFAULT NULL,
  `created_by` INT UNSIGNED NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_settlements_cust_date` (`customer_id`, `payment_date`),
  KEY `idx_settlements_ref` (`reference_no`),
  CONSTRAINT `fk_settlements_customer` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `api_keys` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL,
  `key_prefix` VARCHAR(16) NOT NULL,
  `key_hash` CHAR(64) NOT NULL,
  `customer_id` INT UNSIGNED NULL DEFAULT NULL COMMENT 'NULL = सभी कस्टमर',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `last_used_at` DATETIME NULL DEFAULT NULL,
  `last_used_ip` VARCHAR(45) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_api_keys_hash` (`key_hash`),
  KEY `idx_api_keys_customer` (`customer_id`),
  CONSTRAINT `fk_api_keys_customer` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `settings` (
  `name` VARCHAR(50) NOT NULL,
  `value` VARCHAR(255) NOT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`name`)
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

SET FOREIGN_KEY_CHECKS = 1;

-- डिफ़ॉल्ट सेटिंग्स
INSERT IGNORE INTO `settings` (`name`, `value`) VALUES
  ('vol_divisor_b2c', '5000'),
  ('vol_divisor_b2b', '5000');

-- डिफ़ॉल्ट एडमिन (पासवर्ड: Admin@123)
INSERT IGNORE INTO `users`
  (`role`, `customer_code`, `name`, `company_name`, `username`, `email`, `phone`, `password_hash`, `must_change_password`, `is_active`)
VALUES
  ('admin', NULL, 'Administrator', NULL, 'admin', NULL, NULL,
   '$2y$10$JW9iAh9QccQED9nRK3LlR.J4/WUOdxCoaeVqJfkbnuXjN/En9cLla', 1, 1);
