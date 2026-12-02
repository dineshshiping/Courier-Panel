# मूल प्रॉम्प्ट (Original Prompt)

यह वह मूल आवश्यकता-पत्र है जिसके आधार पर यह पैनल बनाया गया।

---

मुझे पार्सल बुकिंग और कोरियर हिसाब-किताब (Client Accounting & Tracking) के लिए एक पूरा, चलने लायक वेब पैनल बनाना है।
कोड पूरा लिखें (कोई "TODO" या अधूरा हिस्सा नहीं), हर फाइल पूरी दें, और हर हिस्से को चलाकर टेस्ट करें।
UI के सारे लेबल और मैसेज हिंदी में हों (तकनीकी शब्द जैसे AWB, COD, RTO, B2B अंग्रेजी में रहें)।

```
====================================================================
1. टेक्नोलॉजी और होस्टिंग
====================================================================
- बैकएंड: Core PHP 8.0+ (8.3 पर टेस्ट), PDO, real prepared statements (ATTR_EMULATE_PREPARES = false), ERRMODE_EXCEPTION, utf8mb4.
- डेटाबेस: MySQL 5.7+ / MariaDB 10.3+, InnoDB, time_zone '+05:30' (named timezone नहीं).
- फ्रंटएंड: HTML5, responsive CSS3 (कोई framework नहीं), Vanilla JS (fetch). मोबाइल पर टेबल कार्ड में बदलें, साइडबार hamburger मेनू बने.
- Excel: Composer के बिना. ZipArchive + SimpleXML से अपनी छोटी XLSX reader/writer, और CSV (UTF-8 BOM के साथ ताकि Excel में हिंदी सही दिखे).
  * XLSX पढ़ते समय: children($ns) के बाद attributes ($node['r'], ['t']) namespace के बिना attributes() से पढ़ें; inlineStr, shared strings,
    rich text, बिना sharedStrings.xml वाली फाइल (openpyxl जैसी), Excel serial date, 1.23E+11 वाले बड़े नंबर सब संभालें.
  * zip-bomb से बचाव (XML size limit), सिर्फ .xlsx/.csv, magic bytes जांचें.
  * CSV export में formula injection से बचाव (=, +, -, @ से शुरू वाले टेक्स्ट के आगे ').
- सस्ती shared hosting (cPanel/DirectAdmin, जैसे InterServer) पर बिना बदलाव चले:
  * database.sql (CREATE DATABASE + USE के साथ, लोकल के लिए) और database_shared_hosting.sql (इनके बिना, phpMyAdmin import के लिए).
  * config/config.example.php commit हो; config/config.php .gitignore में हो. config.php न हो तो example + Environment Variables
    (DB_HOST, DB_NAME, DB_USER, DB_PASS, APP_BASE_URL, APP_DEBUG) से चले.
  * base URL अपने-आप पता लगे (सब-फोल्डर में भी चले).
  * .htaccess: Options -Indexes; config/, includes/, tests/, migrations/ ब्लॉक; .sql/.md/.log फाइलें ब्लॉक.
  * php.ini की php_value लाइनें <IfModule mod_php.c> के अंदर हों (वरना LiteSpeed/CloudLinux पर 500 error).

====================================================================
2. यूजर रोल और लॉगिन
====================================================================
- सिर्फ एक एडमिन (multi-admin नहीं चाहिए) और कई कस्टमर. डिफ़ॉल्ट एडमिन: admin / Admin@123, पहली लॉगिन पर पासवर्ड बदलना जरूरी.
- लॉगिन यूजरनेम या ईमेल से. password_hash()/password_verify(), password_needs_rehash.
- यूजर न मिले तब भी dummy hash पर password_verify (timing attack से बचाव).
- Session: HttpOnly, SameSite=Lax, HTTPS पर Secure, use_strict_mode, लॉगिन पर session_regenerate_id, 2 घंटे idle timeout.
- हर request पर DB से यूजर जांचें, ताकि Inactive किया गया कस्टमर तुरंत बाहर हो जाए.
- CSRF token हर POST फॉर्म और AJAX POST पर. Logout सिर्फ POST + CSRF से.
- Login rate limit: 15 मिनट में एक यूजर पर 5 और एक IP से 20 गलत प्रयास. Client IP: REMOTE_ADDR, पर अगर request
  Cloudflare की IP range से आई है तो CF-Connecting-IP लें (वरना Cloudflare के पीछे सब यूजर एक IP दिखेंगे और सबका लॉगिन रुकेगा).
  Trusted proxy की list config में हो.
- Security headers: X-Frame-Options DENY, nosniff, Referrer-Policy, CSP (script-src 'self').
- पासवर्ड नियम: कम से कम 8 अक्षर, letter + number.

एडमिन पैनल:
- कस्टमर बनाना/एडिट/पासवर्ड रीसेट/Active-Inactive. customer_code खाली छोड़ें तो अपने-आप C0001 जैसा बने.
- पार्सल मैन्युअल एंट्री/एडिट/डिलीट, Excel से बल्क इम्पोर्ट/अपडेट.
- हर कस्टमर का लेजर, पेमेंट (COD सेटलमेंट) एंट्री/एडिट/डिलीट.
- API key जनरेट/Disable/Delete, वॉल्यूमैट्रिक डिवाइजर सेटिंग, बदलाव रिकॉर्ड (audit log).

कस्टमर पैनल:
- सिर्फ अपने पार्सल, चार्ज और हिसाब. customer_id हमेशा session से लें, कभी URL/request से नहीं
  (list, search, JSON, summary, export, ledger हर जगह).
- फिल्टर: तारीख रेंज, कोरियर, B2B/B2C, स्टेटस, पेमेंट टाइप, वेट बेसिस + सर्च. Excel/CSV डाउनलोड (पार्सल और लेजर).

====================================================================
3. डेटाबेस टेबल
====================================================================
users (role admin/customer, customer_code unique, name, company_name, username unique, email unique, phone,
       password_hash, must_change_password, is_active, last_login_at)
parcels:
- पहचान और बुकिंग: customer_id FK, booking_date, order_id, awb UNIQUE.
- प्राप्तकर्ता: receiver_name, receiver_mobile, receiver_city, receiver_pincode.
- शिपमेंट: courier, shipment_type (B2C/B2B), payment_type (Prepaid/COD), cod_amount,
  status (Booked/In-Transit/Delivered/RTO).
- वेट: actual_weight (kg), length_cm, width_cm, height_cm, vol_divisor, volumetric_weight, charged_weight,
  weight_basis (Actual/Volumetric).
- चार्ज: delivery_charge, rto_charge, other_charge.
- बाकी: remarks, source (manual/import/api), status_updated_at,
  delivered_at DATE, rto_at DATE (लेजर की तारीखों के लिए).
- Index: (customer_id, booking_date), (customer_id, delivered_at), (customer_id, rto_at), status, courier.
settlements (customer_id, payment_date, amount, direction paid/received, mode, reference_no, remarks, created_by)
api_keys (name, key_prefix, key_hash = sha256 (पूरी key DB में नहीं), customer_id NULL = सभी कस्टमर, is_active,
          last_used_at, last_used_ip)
settings (vol_divisor_b2c, vol_divisor_b2b)
login_attempts
audit_log (created_at, actor_type admin/customer/api/system, actor_id, actor_name, api_key_id, source manual/import/api/system,
           action, entity, entity_id, entity_ref (AWB/UTR/code), customer_id, changes JSON, note, ip)
पुरानी installation के लिए migrations/ फोल्डर में ALTER वाली SQL फाइलें.

====================================================================
4. वेट लॉजिक
====================================================================
- Volumetric = (L × B × H) / डिवाइजर. B2C और B2B का डिवाइजर सेटिंग्स में अलग (डिफ़ॉल्ट 5000), हर पार्सल पर अलग भी दिया जा सके.
- इस्तेमाल हुआ डिवाइजर पार्सल में सेव हो, ताकि सेटिंग बदलने से पुराना हिसाब न बदले.
- Charged = max(Actual, Volumetric). बराबर हो तो Actual. साफ लेबल: "Volumetric Weight लगा" / "Actual Weight लगा".
- वेट kg या ग्राम में ("500g", "1.2kg", actual_weight_g कॉलम). फॉर्म में लाइव कैलकुलेशन (JS) दिखे.

====================================================================
5. हिसाब-किताब
====================================================================
डैशबोर्ड समरी कार्ड (एडमिन: सभी + कस्टमर-वार टेबल, कस्टमर: सिर्फ अपना):
- कुल डिलीवर हुआ COD = सिर्फ status Delivered वाले cod_amount.
- कुल कोरियर चार्ज = सभी पार्सल का delivery_charge + other_charge, और सिर्फ RTO पार्सल का rto_charge.
- अब तक दिया गया पेमेंट = paid − received.
- नेट = COD − कोरियर चार्ज − दिया गया पेमेंट. + पर "कस्टमर को देना बाकी (COD Payable)", − पर "कस्टमर से लेना बाकी (Courier Due)".
- फॉर्मूला कार्ड के नीचे संख्याओं के साथ दिखे. स्टेटस गिनती की पट्टी. एडमिन पर कुल Payable और कुल Due अलग.
- रकम भारतीय फॉर्मेट में (₹1,23,456.00).

लेजर (running balance के साथ), हर एंट्री अपनी असली तारीख पर और अलग कैटेगरी में:
- बुकिंग चार्ज (Debit = delivery + other)  -> booking_date पर
- COD डिलीवर (Credit)                    -> delivered_at पर (status Delivered)
- RTO चार्ज (Debit)                       -> rto_at पर (status RTO)
- पेमेंट (paid = Debit, received = Credit) -> payment_date पर
- Opening balance (from तारीख से पहले का), Credit/Debit/Closing, हर कैटेगरी का कुल और गिनती.
- कैटेगरी फिल्टर (पेज और export दोनों में). बैलेंस कॉलम फिर भी सब एंट्री मिलाकर चले.
- बिना तारीख फिल्टर के लेजर closing = डैशबोर्ड नेट बैलेंस (हमेशा).
- delivered_at/rto_at: फॉर्म, Excel (status_date / delivered_date / rto_date) और API से दी जा सके.
  * न दी जाए: स्टेटस अभी बदला है तो आज की तारीख, वरना पुरानी तारीख वैसी ही रहे.
  * स्टेटस बदलकर Delivered/RTO न रहे तो वह तारीख NULL हो जाए.
  * बुकिंग से पहले की या आने वाले दिन की तारीख पर एरर.

====================================================================
6. पेमेंट सेटलमेंट
====================================================================
- नई एंट्री: कस्टमर, टाइप (कस्टमर को दिया / कस्टमर से मिला), अमाउंट, तारीख (भविष्य की नहीं), मोड, UTR/Ref, remarks.
- कस्टमर चुनते ही उसका लाइव बैलेंस (AJAX).
- एडिट: हर एंट्री पर बटन. "बदलाव का कारण" जरूरी (server-side भी जांचें), जो audit log में दर्ज हो.
- डिलीट: confirm के बाद, पूरा snapshot audit log में.
- हिस्ट्री फिल्टर: कस्टमर, तारीख, टाइप + सर्च (UTR, अमाउंट "5200" या "5,200", remarks, मोड, कस्टमर).

====================================================================
7. Excel / CSV इम्पोर्ट
====================================================================
- सैंपल टेम्पलेट डाउनलोड (.xlsx में Instructions शीट के साथ, .csv सिर्फ डेटा). कॉलम:
  booking_date, order_id, awb, customer_code, receiver_name, receiver_mobile, receiver_city, receiver_pincode, courier,
  shipment_type, payment_type, cod_amount, status, status_date, actual_weight_kg, length_cm, width_cm, height_cm,
  vol_divisor, delivery_charge, rto_charge, other_charge, remarks
- कोरियर कंपनियों के अलग हेडर नाम भी पहचानें (Tracking Number, AWB No, Consignee Name, Weight (g), Pin Code, Freight, COD Fee...).
- नया AWB = नया पार्सल. मौजूदा AWB = डुप्लीकेट नहीं, भरी हुई वैल्यू अपडेट. अपडेट में खाली सेल = पुरानी वैल्यू वैसी ही.
  अपडेट में कस्टमर नहीं बदलता. सिर्फ awb + status वाली शीट से भी अपडेट हो.
- "डिफ़ॉल्ट कस्टमर" विकल्प (जिन रो में customer_code खाली हो).
- रिपोर्ट: कितने नए, कितने अपडेट, कितने बिना बदलाव, कितने एरर. हर एरर वाली रो का नंबर, AWB और सभी कारण एक साथ.
  न पहचाने गए कॉलम भी बताएं.
- वैल्यू normalize करें:
  * तारीख: Excel date, YYYY-MM-DD, DD-MM-YYYY, DD/MM/YYYY.
  * रकम: ₹/Rs/कॉमा हटाकर.
  * मोबाइल: +91/0 हटाकर 10 अंक. पिनकोड: 6 अंक.
  * नाम: कोरियर का नाम (shadowfax -> Shadowfax), पेमेंट ("cash on delivery" -> COD).
  * स्टेटस: delivered, out for delivery, RTO Delivered, returned, picked up, manifested...
- customer_code सिर्फ code से मिलाएं. कस्टमर के अंदरूनी id (नंबर) को code न मानें
  (वरना गलत नंबर लिखने पर पार्सल दूसरे कस्टमर में चला जाएगा).

====================================================================
8. REST API: POST /api/sync_parcel.php
====================================================================
- Header X-API-KEY (cpk_ + 48 hex). DB में सिर्फ sha256. key URL में स्वीकार न हो.
- Key दो तरह की: "सभी कस्टमर" (नए पार्सल में customer_code जरूरी) या एक कस्टमर तक सीमित
  (सिर्फ उसी के पार्सल बना/बदल सके; उस कस्टमर के inactive होने पर 403).
- Body: एक object, सीधा array, या {"parcels": [...]}. अधिकतम 500 records, 2 MB, JSON depth 32. UTF-8 BOM हटाकर पढ़ें.
- हर record में action: upsert (डिफ़ॉल्ट) / create / update. ?mode= से पूरे batch का डिफ़ॉल्ट.
- Form/Import/API तीनों एक ही validation + save function इस्तेमाल करें.
- object/array/true/false को वैल्यू "नहीं दी" मानें.
- Upsert एक transaction में चले:
  * AWB की row SELECT ... FOR UPDATE से lock हो.
  * पार्सल का बदलाव और audit entry साथ में commit हों.
  * duplicate key (1062) या deadlock (1213/1205) पर request दोबारा चलाएं, ताकि एक AWB पर एक साथ कई request से एक ही पार्सल बने.
  * action=create पर duplicate आए तो साफ 422 मिले, 500 नहीं.
- Response हमेशा JSON: status, message, affected, total, inserted, updated, unchanged, failed, partial,
  और results[] (index, awb, status, action, id या message).
- HTTP codes:
  * 200 = सब सफल. 207 = कुछ सफल, कुछ फेल. 422 = कोई record सेव नहीं हुआ.
  * 400 = गलत JSON. 401 = key नहीं या गलत. 403 = key disabled. 405 = POST नहीं (Allow header के साथ).
  * 413 = बहुत बड़ा. 415 = Content-Type गलत.
- एरर में कभी SQL/stack trace न दिखे. last_used_at और last_used_ip अपडेट हों.
- README में cURL उदाहरण: नया पार्सल, स्टेटस + status_date अपडेट, बल्क.

====================================================================
9. बदलाव रिकॉर्ड (Audit Log)
====================================================================
- दर्ज हो:
  * पार्सल create/update/delete (manual, import में फाइल का नाम + रो नंबर, api में key का नाम).
  * पेमेंट create/update (कारण के साथ)/delete.
  * कस्टमर create/update/password reset/activate/deactivate.
  * API key create/enable/disable/delete. सेटिंग्स बदलाव. पासवर्ड बदलना.
- update पर सिर्फ बदली हुई फील्ड {"field": [old, new]}. delete पर पूरा snapshot. "unchanged" पर कोई entry नहीं.
- एडमिन पेज:
  * फिल्टर: entity, action, actor, source, customer, तारीख.
  * सर्च: AWB/UTR/code/key नाम/IP. पेज बदलने की सुविधा.
  * पुराना मान लाल काटकर, नया हरा. जहां हो सके record का लिंक.
- पार्सल और पेमेंट के edit पेज पर उनका अपना इतिहास.
- पैनल से न edit हो, न delete. कस्टमर को 403.

====================================================================
10. सर्च
====================================================================
- टॉप बार में हर पेज पर quick search (पार्सल पेज छोड़कर). "/" दबाने पर focus हो, Enter पर फिल्टर के साथ पार्सल लिस्ट खुले.
  मोबाइल पर पूरी चौड़ाई में.
- पार्सल सर्च: AWB, order, नाम, मोबाइल ("+91 98765-43210" भी), शहर, पिनकोड, कोरियर, remarks.
  एडमिन कस्टमर कोड/नाम/कंपनी से भी सर्च कर सके, कस्टमर नहीं. मिला हुआ शब्द हाइलाइट हो (HTML सुरक्षित रखते हुए).
- पार्सल लिस्ट: AJAX, फिल्टर बदलते ही लोड, सर्च में debounce, पेज बदलने की सुविधा, URL में फिल्टर सेव.
  फिल्टर के हिसाब से COD/चार्ज का कुल. Export लिंक में वही फिल्टर.
- कस्टमर पेज: कोड/नाम/कंपनी/यूजरनेम/ईमेल/मोबाइल सर्च + Active/Inactive + "देना बाकी / लेना बाकी" फिल्टर.

====================================================================
11. डेमो डेटा
====================================================================
- sample_data.sql:
  * 5 डमी कस्टमर (पासवर्ड Demo@1234): ज्यादा COD वाला, ज्यादा RTO वाला (बैलेंस माइनस), ज्यादातर B2B वाला आदि.
  * ~200 पार्सल, पिछले ~75 दिनों के, 7 कोरियर.
  * सभी स्टेटस, Actual और Volumetric दोनों वेट. असली जैसे नाम, शहर, पिनकोड, हर कोरियर के ढंग के AWB.
  * delivered_at/rto_at बुकिंग के बाद की.
  * पेमेंट: बैंक ट्रांसफर, UPI, चेक.
- तारीखें CURDATE() से गिनी जाएं (डेटा हमेशा हाल का दिखे). दोबारा चलाने पर डुप्लीकेट न बने.
- remove_sample_data.sql सिर्फ डमी कस्टमर और उनका डेटा हटाए.
- "हाल के पार्सल" बुकिंग तारीख से सॉर्ट हों (insert क्रम से नहीं).

====================================================================
12. टेस्ट (जरूरी)
====================================================================
- tests/api_test.php (PHP CLI + curl):
  * php tests/api_test.php <base-url> --allow-db-writes
  * अपने टेस्ट कस्टमर/keys/पार्सल बनाए और आखिर में सब हटाए (shutdown function में भी).
  * पास/फेल हिंदी में बताए, फेल होने पर exit code 1.
- कम से कम ये जांचें:
  A. GET/PUT 405, key नहीं/गलत/uppercase/disabled/inactive कस्टमर, URL में key, header नाम छोटे अक्षरों में.
  B. Content-Type, टूटा/खाली/scalar/null/[]/{} JSON, 40 लेवल गहरा, >2MB, 501 records, BOM, list में non-object.
  C. create, दोबारा भेजने पर unchanged, action=create/mode=create, B2B डिवाइजर, custom डिवाइजर, Actual vs Volumetric,
     alias keys और ₹/Rs/g/+91 फॉर्मेट, हिंदी/emoji, स्टेटस के अलग नाम.
  D. हर गलत फील्ड पर साफ मैसेज, सारी गलतियां एक साथ, AWB में spaces/<script>/65 अक्षर.
  E. update: status_date, बुकिंग से पहले/भविष्य की तारीख पर एरर, खाली फील्ड से डेटा न मिटे, कस्टमर न बदले,
     वेट बदलने पर basis बदले, COD -> Prepaid, अनजान AWB, audit का पुराना/नया मान.
  F. bulk: तीनों फॉर्मेट, mixed batch पर 207 और सही गिनती/index, एक batch में वही AWB दो बार, 500 records.
  G. सीमित key की सीमाएं (customer_code की जगह अंदरूनी id भी शामिल).
  H. SQL injection, XSS (HTML में escape), कस्टमर को दूसरे का डेटा सर्च/JSON/export में न दिखे.
  I. एक साथ कई request (curl_multi):
     - 20 parallel upsert, नया AWB: 1 row, 1 inserted.
     - 15 parallel create: 1 सफल, 14 × 422.
     - 16 parallel status update.
     - उल्टे क्रम वाले 4 bulk: किसी में 500 या deadlock नहीं.
  J. हिसाब: समरी = सीधा SQL, लेजर closing = नेट, opening + अवधि = closing, सभी कैटेगरी का जोड़ = closing.
  K. last_used_at अपडेट.
- Browser (headless) से भी जांचें: लॉगिन, हर पेज, मोबाइल लेआउट, लाइव वेट कैलकुलेशन, import रिपोर्ट, कोई JS error न हो.

====================================================================
13. मुझे क्या देना है
====================================================================
1. फोल्डर स्ट्रक्चर (हर फाइल का एक लाइन में काम).
2. database.sql, database_shared_hosting.sql, sample_data.sql, remove_sample_data.sql, migrations/.
3. config, bootstrap, DB, auth, helpers.
4. एडमिन: डैशबोर्ड, कस्टमर, पार्सल लिस्ट/फॉर्म, import + template, पेमेंट, लेजर, API keys, सेटिंग्स, audit log.
5. कस्टमर: डैशबोर्ड, पार्सल, लेजर.
6. Export (पार्सल और लेजर, Excel + CSV, Summary शीट के साथ).
7. API endpoint + cURL उदाहरण.
8. CSS और JS.
9. tests/api_test.php.
10. README (हिंदी):
    - इंस्टॉलेशन: XAMPP और cPanel/DirectAdmin shared hosting दोनों.
    - हिसाब के नियम, import के नियम, API.
    - सिक्योरिटी, डेमो डेटा, टेस्ट कैसे चलाएं.
    - आम समस्याएं और हल: 500 error, DB error, zip extension, HTTPS redirect, base_url.
आखिर में बताएं कि क्या-क्या टेस्ट किया और कौन सी कमियां अभी बाकी हैं.
```
