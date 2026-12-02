-- =====================================================================
-- Migration 002: parcels में डिवाइजर, वेट बेसिस, source, status_updated_at,
-- delivered_at / rto_at (लेजर की तारीखें) और नए index
-- पुरानी installation पर एक बार चलाएं। "Duplicate column/key" = पहले लग चुकी है।
-- =====================================================================
SET NAMES utf8mb4;
SET time_zone = '+05:30';

ALTER TABLE `parcels`
  ADD COLUMN `vol_divisor` INT UNSIGNED NOT NULL DEFAULT 5000 AFTER `height_cm`,
  ADD COLUMN `weight_basis` ENUM('Actual','Volumetric') NOT NULL DEFAULT 'Actual' AFTER `charged_weight`,
  ADD COLUMN `source` ENUM('manual','import','api') NOT NULL DEFAULT 'manual' AFTER `remarks`,
  ADD COLUMN `status_updated_at` DATETIME NULL DEFAULT NULL AFTER `source`,
  ADD COLUMN `delivered_at` DATE NULL DEFAULT NULL AFTER `status_updated_at`,
  ADD COLUMN `rto_at` DATE NULL DEFAULT NULL AFTER `delivered_at`;

ALTER TABLE `parcels`
  ADD KEY `idx_parcels_cust_delivered` (`customer_id`, `delivered_at`),
  ADD KEY `idx_parcels_cust_rto` (`customer_id`, `rto_at`);

-- पुराने डेटा को भरें
UPDATE `parcels` SET `status_updated_at` = `updated_at` WHERE `status_updated_at` IS NULL;

UPDATE `parcels`
   SET `weight_basis` = CASE WHEN `volumetric_weight` > `actual_weight` THEN 'Volumetric' ELSE 'Actual' END,
       `charged_weight` = GREATEST(`actual_weight`, `volumetric_weight`);

-- Delivered/RTO की तारीख: आखिरी बदलाव की तारीख (बुकिंग से पहले नहीं, आज के बाद नहीं)
UPDATE `parcels`
   SET `delivered_at` = LEAST(CURDATE(), GREATEST(`booking_date`, DATE(`status_updated_at`)))
 WHERE `status` = 'Delivered' AND `delivered_at` IS NULL;

UPDATE `parcels`
   SET `rto_at` = LEAST(CURDATE(), GREATEST(`booking_date`, DATE(`status_updated_at`)))
 WHERE `status` = 'RTO' AND `rto_at` IS NULL;
