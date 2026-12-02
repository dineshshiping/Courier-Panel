-- =====================================================================
-- डेमो डेटा हटाएं: सिर्फ 5 डमी कस्टमर (DEMO1-DEMO5, यूजरनेम demo_...)
-- और उनके पार्सल, पेमेंट, API keys और बदलाव रिकॉर्ड। असली डेटा को नहीं छूता।
-- =====================================================================
SET NAMES utf8mb4;

DELETE p FROM parcels p
  JOIN users u ON u.id = p.customer_id
 WHERE u.role = 'customer' AND u.customer_code IN ('DEMO1','DEMO2','DEMO3','DEMO4','DEMO5') AND u.username LIKE 'demo!_%' ESCAPE '!';

DELETE s FROM settlements s
  JOIN users u ON u.id = s.customer_id
 WHERE u.role = 'customer' AND u.customer_code IN ('DEMO1','DEMO2','DEMO3','DEMO4','DEMO5') AND u.username LIKE 'demo!_%' ESCAPE '!';

DELETE k FROM api_keys k
  JOIN users u ON u.id = k.customer_id
 WHERE u.role = 'customer' AND u.customer_code IN ('DEMO1','DEMO2','DEMO3','DEMO4','DEMO5') AND u.username LIKE 'demo!_%' ESCAPE '!';

DELETE a FROM audit_log a
  JOIN users u ON u.id = a.customer_id
 WHERE u.role = 'customer' AND u.customer_code IN ('DEMO1','DEMO2','DEMO3','DEMO4','DEMO5') AND u.username LIKE 'demo!_%' ESCAPE '!';

DELETE FROM login_attempts WHERE username IN ('demo_sharma','demo_gupta','demo_patel','demo_khan','demo_verma');

DELETE FROM users
 WHERE role = 'customer' AND customer_code IN ('DEMO1','DEMO2','DEMO3','DEMO4','DEMO5') AND username LIKE 'demo!_%' ESCAPE '!';
