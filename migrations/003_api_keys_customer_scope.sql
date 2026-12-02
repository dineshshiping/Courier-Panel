-- =====================================================================
-- Migration 003: API key को एक कस्टमर तक सीमित करना + आखिरी इस्तेमाल का IP
-- पुरानी installation पर एक बार चलाएं। "Duplicate column/key" = पहले लग चुकी है।
-- =====================================================================
SET NAMES utf8mb4;

ALTER TABLE `api_keys`
  ADD COLUMN `customer_id` INT UNSIGNED NULL DEFAULT NULL COMMENT 'NULL = सभी कस्टमर' AFTER `key_hash`,
  ADD COLUMN `last_used_ip` VARCHAR(45) NULL DEFAULT NULL AFTER `last_used_at`,
  ADD KEY `idx_api_keys_customer` (`customer_id`),
  ADD CONSTRAINT `fk_api_keys_customer` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE ON DELETE CASCADE;
