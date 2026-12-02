-- =====================================================================
-- Migration 001: users में पहली लॉगिन पर पासवर्ड बदलना और आखिरी लॉगिन
-- पुरानी installation पर एक बार चलाएं (phpMyAdmin > SQL)।
-- "Duplicate column" एरर आए तो यह migration पहले ही लग चुकी है, आगे बढ़ें।
-- =====================================================================
SET NAMES utf8mb4;

ALTER TABLE `users`
  ADD COLUMN `must_change_password` TINYINT(1) NOT NULL DEFAULT 0 AFTER `password_hash`,
  ADD COLUMN `last_login_at` DATETIME NULL DEFAULT NULL AFTER `is_active`;

-- डिफ़ॉल्ट एडमिन का पासवर्ड अब भी Admin@123 हो तो अगली लॉगिन पर बदलना जरूरी
UPDATE `users` SET `must_change_password` = 1
 WHERE `role` = 'admin' AND `username` = 'admin'
   AND `password_hash` = '$2y$10$JW9iAh9QccQED9nRK3LlR.J4/WUOdxCoaeVqJfkbnuXjN/En9cLla';
