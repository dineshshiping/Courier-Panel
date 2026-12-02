#!/usr/bin/env bash
# पुरानी installation का schema बनाकर migrations/001-004 चलाएं और नई installation से तुलना करें।
# आखिर में migrated डेटाबेस (DB_NAME) में डेमो डेटा डाल देता है, ताकि बाकी टेस्ट उसी पर चलें।
#   DB_HOST DB_USER DB_PASS DB_NAME env चाहिए
set -euo pipefail
cd "$(dirname "$0")/../.."
MY="mysql -h${DB_HOST:-127.0.0.1} -u${DB_USER:-root} -p${DB_PASS:-root} --default-character-set=utf8mb4"
DB="${DB_NAME:-courier_panel}"

$MY -e "DROP DATABASE IF EXISTS cp_fresh; CREATE DATABASE cp_fresh CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
        DROP DATABASE IF EXISTS \`$DB\`; CREATE DATABASE \`$DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
$MY cp_fresh < database_shared_hosting.sql
$MY "$DB" < database_shared_hosting.sql

echo "== पुराना schema (migration से पहले जैसा)"
$MY "$DB" -e "
DROP TABLE audit_log; DROP TABLE login_attempts;
ALTER TABLE api_keys DROP FOREIGN KEY fk_api_keys_customer;
ALTER TABLE api_keys DROP KEY idx_api_keys_customer, DROP COLUMN customer_id, DROP COLUMN last_used_ip;
ALTER TABLE parcels DROP KEY idx_parcels_cust_delivered, DROP KEY idx_parcels_cust_rto,
  DROP COLUMN vol_divisor, DROP COLUMN weight_basis, DROP COLUMN source, DROP COLUMN status_updated_at, DROP COLUMN delivered_at, DROP COLUMN rto_at;
ALTER TABLE users DROP COLUMN must_change_password, DROP COLUMN last_login_at;
DELETE FROM settings; INSERT INTO settings (name, value) VALUES ('vol_divisor', '4500');
INSERT INTO users (role, customer_code, name, username, password_hash) VALUES ('customer', 'OLD01', 'Old Customer', 'old_customer', 'x');
INSERT INTO parcels (customer_id, booking_date, awb, courier, status, payment_type, cod_amount, actual_weight, volumetric_weight, charged_weight, delivery_charge)
SELECT id, CURDATE() - INTERVAL 10 DAY, 'OLDAWB1', 'DTDC', 'Delivered', 'COD', 500, 1, 2.5, 1, 50 FROM users WHERE username = 'old_customer';
INSERT INTO parcels (customer_id, booking_date, awb, courier, status, payment_type, cod_amount, actual_weight, volumetric_weight, charged_weight, rto_charge)
SELECT id, CURDATE() - INTERVAL 3 DAY, 'OLDAWB2', 'DTDC', 'RTO', 'Prepaid', 0, 3, 1, 3, 40 FROM users WHERE username = 'old_customer';
"

echo "== migrations"
for f in migrations/*.sql; do echo "  $f"; $MY "$DB" < "$f"; done
echo "  004 दोबारा (सुरक्षित होनी चाहिए)"; $MY "$DB" < migrations/004_audit_log_settings_login_attempts.sql

Q="SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY 1, 2"
QI="SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() GROUP BY 1, 2, 3 ORDER BY 1, 2"
diff <($MY -N cp_fresh -e "$Q") <($MY -N "$DB" -e "$Q") && echo "OK   columns नई installation जैसे"
diff <($MY -N cp_fresh -e "$QI") <($MY -N "$DB" -e "$QI") && echo "OK   indexes नई installation जैसे"

echo "== पुराने डेटा की backfill"
$MY "$DB" -e "SELECT awb, status, weight_basis, charged_weight, delivered_at, rto_at FROM parcels; SELECT * FROM settings ORDER BY name;"
test "$($MY -N "$DB" -e "SELECT COUNT(*) FROM parcels WHERE awb='OLDAWB1' AND weight_basis='Volumetric' AND charged_weight=2.5 AND delivered_at IS NOT NULL AND delivered_at >= booking_date")" = 1
test "$($MY -N "$DB" -e "SELECT COUNT(*) FROM parcels WHERE awb='OLDAWB2' AND rto_at IS NOT NULL AND delivered_at IS NULL")" = 1
test "$($MY -N "$DB" -e "SELECT value FROM settings WHERE name='vol_divisor_b2b'")" = 4500
test "$($MY -N "$DB" -e "SELECT must_change_password FROM users WHERE username='admin'")" = 1
echo "OK   backfill सही (weight_basis, delivered_at/rto_at, पुराना डिवाइजर, एडमिन पासवर्ड बदलना जरूरी)"

$MY -e "DROP DATABASE cp_fresh"
$MY "$DB" < sample_data.sql
echo "OK   migrated DB में डेमो डेटा डाला"
