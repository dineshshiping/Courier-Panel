# कोरियर पैनल — पार्सल बुकिंग और COD हिसाब-किताब

Core PHP 8 + MySQL/MariaDB पर बना वेब पैनल: एक एडमिन, कई कस्टमर, पार्सल एंट्री, Excel/CSV इम्पोर्ट,
REST API, COD सेटलमेंट, लेजर और बदलाव रिकॉर्ड (audit log)। कोई framework या Composer नहीं, इसलिए
सस्ती shared hosting (cPanel / DirectAdmin, जैसे InterServer) पर सीधे चलता है।

- बैकएंड: PHP 8.0+ (PHP 8.3 पर टेस्ट), PDO (real prepared statements)
- डेटाबेस: MySQL 5.7+ / MariaDB 10.3+ (MariaDB 10.6 पर टेस्ट), InnoDB, utf8mb4, time zone `+05:30`
- फ्रंटएंड: HTML5, CSS3, Vanilla JS; मोबाइल पर hamburger मेनू और कार्ड वाली टेबल
- Excel: अपना छोटा XLSX reader/writer (ZipArchive + SimpleXML) और CSV

---

## 1. फोल्डर स्ट्रक्चर

```
courier-panel/
├── .htaccess                     Apache/LiteSpeed नियम: listing बंद, संवेदनशील फोल्डर/फाइलें ब्लॉक, mod_php सेटिंग
├── .user.ini                     PHP-FPM/LiteSpeed होस्टिंग के लिए upload/time सीमा
├── .gitignore                    config/config.php और लॉग Git से बाहर
├── index.php                     रोल के हिसाब से डैशबोर्ड या लॉगिन पर भेजता है
├── login.php                     लॉगिन (यूजरनेम या ईमेल), rate limit
├── logout.php                    लॉगआउट (सिर्फ POST + CSRF)
├── change_password.php           पासवर्ड बदलना (पहली लॉगिन पर जरूरी)
├── database.sql                  स्कीमा + डिफ़ॉल्ट एडमिन, CREATE DATABASE के साथ (लोकल/XAMPP)
├── database_shared_hosting.sql   वही स्कीमा, CREATE DATABASE/USE के बिना (phpMyAdmin import)
├── sample_data.sql               5 डमी कस्टमर, 200 पार्सल, पेमेंट (तारीखें CURDATE() से)
├── remove_sample_data.sql        सिर्फ डमी कस्टमर और उनका डेटा हटाता है
├── config/
│   ├── config.example.php        config का नमूना (Environment Variables से भी चलता है)
│   └── .htaccess                 ब्राउज़र से पहुंच बंद
├── includes/                     (ब्राउज़र से पहुंच बंद)
│   ├── bootstrap.php             config, error handling, session, security headers, CSRF जांच
│   ├── db.php                    PDO कनेक्शन, query helpers, transaction retry (1062/1213/1205)
│   ├── auth.php                  session, लॉगिन, rate limit, CSRF token, पासवर्ड नियम, रोल जांच
│   ├── helpers.php               escaping, base URL, ₹ फॉर्मेट, client IP (Cloudflare/proxy), pagination
│   ├── audit.php                 बदलाव रिकॉर्ड लिखना/दिखाना
│   ├── normalize.php             कॉलम/key के अलग नाम, तारीख, रकम, वेट, मोबाइल, कोरियर, स्टेटस normalize
│   ├── parcel_service.php        पार्सल validation + save (Form, Import, API तीनों यही)
│   ├── settlement_service.php    पेमेंट और कस्टमर validation/save
│   ├── accounting.php            डैशबोर्ड समरी, लेजर, पार्सल फिल्टर/सर्च
│   ├── spreadsheet.php           XLSX reader/writer, CSV reader/writer
│   ├── import_service.php        Excel/CSV इम्पोर्ट और रिपोर्ट, टेम्पलेट कॉलम
│   ├── layout_header.php         टॉप बार, quick search, साइडबार
│   ├── layout_footer.php         JS फाइलें
│   └── views/                    डैशबोर्ड, पार्सल लिस्ट, लेजर, इतिहास (एडमिन+कस्टमर दोनों के लिए)
├── admin/
│   ├── index.php                 डैशबोर्ड (सभी + कस्टमर-वार टेबल)
│   ├── customers.php             कस्टमर लिस्ट, सर्च, Active/Inactive, देना/लेना बाकी फिल्टर
│   ├── customer_form.php         कस्टमर बनाना/एडिट/पासवर्ड रीसेट/Active-Inactive
│   ├── parcels.php               पार्सल लिस्ट (AJAX)
│   ├── parcel_form.php           पार्सल एंट्री/एडिट/डिलीट + लाइव वेट + इतिहास
│   ├── import.php                Excel/CSV बल्क इम्पोर्ट + रिपोर्ट
│   ├── template.php              सैंपल टेम्पलेट (.xlsx Instructions शीट के साथ / .csv)
│   ├── payments.php              नई पेमेंट एंट्री (लाइव बैलेंस) + हिस्ट्री
│   ├── payment_form.php          पेमेंट एडिट (कारण जरूरी) / डिलीट + इतिहास
│   ├── ledger.php                किसी भी कस्टमर का लेजर
│   ├── api_keys.php              API key बनाना/Disable/Delete
│   ├── settings.php              B2C/B2B वॉल्यूमैट्रिक डिवाइजर
│   └── audit.php                 बदलाव रिकॉर्ड (सिर्फ देखना)
├── customer/
│   ├── index.php                 अपना डैशबोर्ड
│   ├── parcels.php               अपने पार्सल
│   └── ledger.php                अपना लेजर
├── ajax/
│   ├── parcels.php               पार्सल लिस्ट JSON (फिल्टर, सर्च, कुल, पेज)
│   └── balance.php               कस्टमर का लाइव बैलेंस (एडमिन)
├── export/
│   ├── parcels.php               पार्सल Excel (Summary शीट के साथ) / CSV
│   └── ledger.php                लेजर Excel (Summary शीट के साथ) / CSV
├── api/
│   └── sync_parcel.php           REST API: पार्सल बनाना/अपडेट (X-API-KEY)
├── assets/
│   ├── css/style.css             पूरा responsive CSS
│   └── js/
│       ├── app.js                hamburger, "/" quick search, confirm, copy, ₹ फॉर्मेट
│       ├── parcels.js            AJAX लिस्ट, debounce सर्च, सुरक्षित हाइलाइट, URL में फिल्टर
│       ├── parcel_form.js        लाइव वेट कैलकुलेशन
│       └── payments.js           लाइव बैलेंस
├── migrations/                   पुरानी installation के लिए ALTER वाली SQL (001-004)
└── tests/                        (ब्राउज़र से पहुंच बंद)
    ├── api_test.php              API + सुरक्षा + concurrency + हिसाब टेस्ट (132 जांच)
    ├── import_test.php           XLSX/CSV reader, normalize, import टेस्ट (90 जांच)
    └── browser_test.mjs          Headless browser टेस्ट (72 जांच, screenshots tests/output/ में)
```

---

## 2. इंस्टॉलेशन

### 2.1 XAMPP (Windows / लोकल)

1. `courier-panel` फोल्डर को `C:\xampp\htdocs\` में रखें।
2. XAMPP Control Panel से Apache और MySQL चालू करें।
3. `http://localhost/phpmyadmin` → **Import** → `database.sql` चुनें → Go। (यह `courier_panel` डेटाबेस खुद बनाती है।)
4. डेमो डेटा चाहिए तो `courier_panel` डेटाबेस चुनकर `sample_data.sql` भी Import करें।
5. `config/config.example.php` की कॉपी `config/config.php` नाम से बनाएं और DB जानकारी भरें
   (XAMPP में आम तौर पर user `root`, password खाली):
   ```php
   'host' => 'localhost', 'name' => 'courier_panel', 'user' => 'root', 'pass' => '',
   ```
6. खोलें: `http://localhost/courier-panel/` → लॉगिन `admin` / `Admin@123` → नया पासवर्ड सेट करें।

`php.ini` में `extension=zip` चालू होना चाहिए (XAMPP में आम तौर पर पहले से होता है)।

### 2.2 cPanel / DirectAdmin (shared hosting, जैसे InterServer)

1. **PHP वर्जन**: cPanel → *Select PHP Version* (या *MultiPHP Manager*) में PHP 8.0 या नया चुनें।
   Extensions में `pdo_mysql`, `zip`, `mbstring`, `xml` (simplexml), `curl` चालू करें।
2. **डेटाबेस**: *MySQL Databases* में नया डेटाबेस और यूजर बनाएं, यूजर को डेटाबेस पर *ALL PRIVILEGES* दें।
   (cPanel नाम के आगे prefix लगाता है, जैसे `myuser_courier`।)
3. **Import**: phpMyAdmin में वह डेटाबेस चुनें → Import → `database_shared_hosting.sql`
   (इसमें CREATE DATABASE नहीं है, क्योंकि shared hosting पर उसकी अनुमति नहीं होती)। डेमो के लिए `sample_data.sql` भी।
4. **फाइलें अपलोड**: File Manager से पूरा फोल्डर `public_html/` (या `public_html/panel/` जैसे सब-फोल्डर) में अपलोड करें।
   dot-files (`.htaccess`, `.user.ini`) भी अपलोड हों — File Manager में *Show Hidden Files* चालू करें।
5. **config**: `config/config.example.php` की कॉपी `config/config.php` बनाकर DB जानकारी भरें।
   (या hosting में Environment Variables `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` सेट करें; तब config.php की जरूरत नहीं।)
6. ब्राउज़र में खोलें, `admin` / `Admin@123` से लॉगिन करें और पासवर्ड बदलें।
7. HTTPS (AutoSSL / Let's Encrypt) चालू हो तो `config.php` में `'force_https' => true` करें।

Base URL अपने-आप पता लगता है, इसलिए पैनल root या किसी भी सब-फोल्डर में बिना बदलाव चलता है।

### 2.3 Environment Variables (config.php के बिना)

| Variable | मतलब | डिफ़ॉल्ट |
|---|---|---|
| `DB_HOST`, `DB_PORT` | DB सर्वर | `localhost`, `3306` |
| `DB_NAME`, `DB_USER`, `DB_PASS` | DB नाम/यूजर/पासवर्ड | `courier_panel`, `root`, खाली |
| `APP_BASE_URL` | पूरा URL, अगर अपने-आप पता न लगे | खाली (auto) |
| `APP_DEBUG` | `true` पर एरर का विवरण दिखे (सिर्फ लोकल) | `false` |
| `APP_FORCE_HTTPS` | HTTP को HTTPS पर भेजें | `false` |

### 2.4 पुरानी installation अपडेट करना

`migrations/` की फाइलें क्रम से (001, 002, 003, 004) phpMyAdmin → SQL में एक बार चलाएं। पहले डेटाबेस का Export (backup) जरूर लें।
अगर "Duplicate column" या "Duplicate key" एरर आए तो वह migration पहले लग चुकी है, अगली चलाएं।
002 पुराने Delivered/RTO पार्सल के लिए `delivered_at` / `rto_at` उनके आखिरी बदलाव की तारीख से भर देती है।

---

## 3. हिसाब के नियम

| चीज़ | नियम |
|---|---|
| कुल डिलीवर हुआ COD | सिर्फ status **Delivered** वाले पार्सल का `cod_amount` |
| कुल कोरियर चार्ज | सभी पार्सल का `delivery_charge + other_charge` + सिर्फ **RTO** पार्सल का `rto_charge` |
| अब तक दिया गया पेमेंट | `paid` (कस्टमर को दिया) − `received` (कस्टमर से मिला) |
| नेट | COD − कोरियर चार्ज − दिया गया पेमेंट |
| नेट + | **कस्टमर को देना बाकी (COD Payable)** |
| नेट − | **कस्टमर से लेना बाकी (Courier Due)** |

रकम भारतीय फॉर्मेट में दिखती है: `₹1,23,456.00`।

**वेट**
- Volumetric = (L × B × H cm) ÷ डिवाइजर। B2C और B2B का डिवाइजर सेटिंग्स में अलग (डिफ़ॉल्ट 5000), हर पार्सल पर अलग भी दे सकते हैं।
- इस्तेमाल हुआ डिवाइजर पार्सल में सेव रहता है, इसलिए सेटिंग बदलने से पुराना हिसाब नहीं बदलता।
  (अपडेट में शिपमेंट टाइप बदला और डिवाइजर नहीं दिया, तो नए टाइप का सेटिंग वाला डिवाइजर लगता है।)
- Charged = Actual और Volumetric में से बड़ा; बराबर हो तो Actual। लेबल: "Volumetric Weight लगा" / "Actual Weight लगा"।
- वेट `1.2`, `1.2kg`, `500g` या ग्राम वाले कॉलम (`actual_weight_g`, `Weight (g)`) में दे सकते हैं।

**लेजर** (running balance के साथ, Credit = कस्टमर के खाते में जमा)

| कैटेगरी | Credit/Debit | तारीख |
|---|---|---|
| बुकिंग चार्ज | Debit = delivery + other | `booking_date` |
| COD डिलीवर | Credit = cod_amount | `delivered_at` |
| RTO चार्ज | Debit = rto_charge | `rto_at` |
| पेमेंट | paid = Debit, received = Credit | `payment_date` |

- तारीख से फिल्टर करने पर उससे पहले का जोड़ **Opening balance** बनता है। Opening + Credit − Debit = Closing।
- कैटेगरी फिल्टर सिर्फ दिखने वाली एंट्री छांटता है; बैलेंस कॉलम सब एंट्री मिलाकर चलता है।
- बिना तारीख फिल्टर के लेजर का Closing हमेशा डैशबोर्ड के नेट बैलेंस के बराबर होता है।

**Delivered / RTO की तारीख**
- फॉर्म, Excel (`status_date`, `delivered_date`, `rto_date`) और API से दी जा सकती है।
- न दी जाए: स्टेटस अभी बदला है तो आज की तारीख, वरना पुरानी तारीख वैसी ही।
- स्टेटस बदलकर Delivered/RTO न रहे तो वह तारीख खाली (NULL) हो जाती है।
- बुकिंग से पहले की या आने वाले दिन की तारीख पर एरर।
- नया पार्सल बिना `booking_date` के पर पुरानी `status_date` के साथ आए, तो बुकिंग तारीख वही status तारीख मानी जाती है।

---

## 4. Excel / CSV इम्पोर्ट के नियम

- **एडमिन → Excel इम्पोर्ट** से `.xlsx` या `.csv` (अधिकतम 10 MB, 5000 रो)। पुरानी `.xls` नहीं चलती; Excel में "Save As → .xlsx" करें।
- सैंपल टेम्पलेट: `.xlsx` (Instructions शीट के साथ) और `.csv`। कॉलम:
  `booking_date, order_id, awb, customer_code, receiver_name, receiver_mobile, receiver_city, receiver_pincode, courier,
  shipment_type, payment_type, cod_amount, status, status_date, actual_weight_kg, length_cm, width_cm, height_cm,
  vol_divisor, delivery_charge, rto_charge, other_charge, remarks`
- कोरियर के अपने हेडर भी पहचाने जाते हैं: Tracking Number, AWB No, Waybill, Consignee Name, Consignee Mobile, Phone,
  Pin Code, Destination City, Weight (g), Dead Weight, Freight, COD Fee, COD Amount, Payment Mode, Current Status आदि।
  कई "other" चार्ज कॉलम (जैसे COD Fee + Other Charges) हों तो जुड़ जाते हैं।
- **नया AWB** = नया पार्सल। **मौजूदा AWB** = डुप्लीकेट नहीं, भरी हुई वैल्यू अपडेट। अपडेट में **खाली सेल = पुरानी वैल्यू**।
- अपडेट में कस्टमर नहीं बदलता (दूसरे कस्टमर का कोड होने पर उस रो में एरर)।
- सिर्फ `awb` + `status` (+ `status_date`) वाली शीट से भी स्टेटस अपडेट होता है।
- **डिफ़ॉल्ट कस्टमर**: जिन नए पार्सल की रो में `customer_code` खाली है, वे इस कस्टमर में जाते हैं।
- तरीका: "नए + अपडेट" (डिफ़ॉल्ट), "सिर्फ नए", "सिर्फ अपडेट"।
- `customer_code` सिर्फ कस्टमर कोड से मिलाया जाता है। कस्टमर का अंदरूनी id (जैसे 7) लिखने पर एरर आएगा,
  ताकि गलत नंबर से पार्सल दूसरे कस्टमर में न चला जाए। इसी वजह से कस्टमर कोड सिर्फ अंकों का नहीं बन सकता।
- वैल्यू अपने-आप साफ होती हैं:
  - तारीख: Excel date, `YYYY-MM-DD`, `DD-MM-YYYY`, `DD/MM/YYYY`, `DD.MM.YY`, `05-Nov-2026`
  - रकम: `₹`, `Rs`, `INR`, कॉमा, `/-` हटते हैं
  - मोबाइल: `+91`/`0` हटाकर 10 अंक; पिनकोड 6 अंक
  - कोरियर: `shadowfax` → Shadowfax, `bluedart` → Blue Dart; पेमेंट: `cash on delivery` → COD, `ppd` → Prepaid
  - स्टेटस: delivered, out for delivery, RTO Delivered (→ RTO), returned, picked up, manifested, pickup pending...
- AWB/मोबाइल का कॉलम Excel में Number हो तो बड़े नंबर `1.23E+11` बन सकते हैं। `.xlsx` में पूरा नंबर सही पढ़ा जाता है;
  `.csv` में Excel अंक पहले ही काट चुका होता है, इसलिए वहां साफ एरर आता है। ऐसे कॉलम को Text बनाकर सेव करें।
- रिपोर्ट: कुल रो, कितने नए, कितने अपडेट, कितने बिना बदलाव, कितने एरर; हर एरर वाली रो का नंबर, AWB और सभी कारण एक साथ;
  न पहचाने गए कॉलम।
- सुरक्षा: extension + अंदरूनी फॉर्मेट (magic bytes) जांच, zip-bomb से बचाव (हर अंदरूनी XML की साइज सीमा), DOCTYPE/ENTITY वाली XML रद्द।

---

## 5. REST API

**Endpoint:** `POST https://आपकी-साइट/api/sync_parcel.php`

- Header: `X-API-KEY: cpk_<48 hex>` (header नाम किसी भी case में), `Content-Type: application/json`
- key URL में (`?api_key=`) भेजने पर 401 — URL लॉग में दिख जाते हैं।
- Key दो तरह की (एडमिन → API Keys):
  - **सभी कस्टमर**: नए पार्सल में `customer_code` जरूरी।
  - **एक कस्टमर तक सीमित**: सिर्फ उसी कस्टमर के पार्सल बना/बदल सकती है; `customer_code` न दें तो वही कस्टमर; वह कस्टमर Inactive हो तो 403।
- DB में key का सिर्फ sha256 hash रहता है; पूरी key बनाते समय एक ही बार दिखती है।
- Body: एक object, सीधा array, या `{"parcels": [...]}`। अधिकतम 500 records, 2 MB, JSON depth 32। UTF-8 BOM चलता है।
- हर record में `action`: `upsert` (डिफ़ॉल्ट) / `create` / `update`। URL में `?mode=create` से पूरे batch का डिफ़ॉल्ट।
- फील्ड वही हैं जो Excel टेम्पलेट में हैं (और उनके alias भी: `Tracking Number`, `Weight (g)`...)।
  `null`, खाली string, object, array, `true`/`false` = "वैल्यू नहीं दी" (अपडेट में पुरानी वैल्यू रहती है)।
- हर record अपने transaction में सेव होता है: AWB की row `SELECT ... FOR UPDATE` से lock, पार्सल और audit entry साथ commit।
  Duplicate key / deadlock पर अपने-आप retry, इसलिए एक ही AWB पर एक साथ कई request आने पर भी एक ही पार्सल बनता है।

**HTTP codes**

| Code | मतलब |
|---|---|
| 200 | सब records सफल (inserted / updated / unchanged) |
| 207 | कुछ सफल, कुछ फेल |
| 422 | कोई record सेव नहीं हुआ (जैसे गलत फील्ड, action=create पर मौजूदा AWB) |
| 400 | गलत/खाली JSON, गलत `?mode=` |
| 401 | key नहीं, गलत, या URL में |
| 403 | key Disabled, या सीमित key का कस्टमर Inactive |
| 405 | POST नहीं (`Allow: POST` header के साथ) |
| 413 | 2 MB से बड़ा या 500 से ज्यादा records |
| 415 | Content-Type `application/json` नहीं |

**Response**
```json
{
  "status": "partial", "message": "1 record सफल, 1 फेल।",
  "affected": 1, "total": 2, "inserted": 1, "updated": 0, "unchanged": 0, "failed": 1, "partial": true,
  "results": [
    {"index": 0, "awb": "1490012345678", "status": "ok", "action": "inserted", "id": 812, "message": "नया पार्सल बना।"},
    {"index": 1, "awb": "BAD AWB", "status": "error", "action": "failed", "message": "AWB में space नहीं हो सकता।", "errors": ["AWB में space नहीं हो सकता।"]}
  ]
}
```
`index` 0 से शुरू होता है। न पहचानी गई keys `ignored_fields` में बताई जाती हैं। एरर में कभी SQL या stack trace नहीं आता।

**cURL उदाहरण**

नया पार्सल:
```bash
curl -X POST 'https://example.com/api/sync_parcel.php' \
  -H 'Content-Type: application/json' \
  -H 'X-API-KEY: cpk_आपकी_48_अक्षर_वाली_key' \
  -d '{
        "awb": "1490012345678",
        "customer_code": "C0001",
        "booking_date": "2026-12-01",
        "order_id": "ORD-1001",
        "courier": "Delhivery",
        "shipment_type": "B2C",
        "payment_type": "COD",
        "cod_amount": "₹1,299",
        "receiver_name": "अमित कुमार",
        "receiver_mobile": "+91 98765-43210",
        "receiver_city": "Jaipur",
        "receiver_pincode": "302001",
        "actual_weight": "800g",
        "length_cm": 30, "width_cm": 20, "height_cm": 10,
        "delivery_charge": 65, "other_charge": 30
      }'
```

स्टेटस + status_date अपडेट:
```bash
curl -X POST 'https://example.com/api/sync_parcel.php' \
  -H 'Content-Type: application/json' \
  -H 'X-API-KEY: cpk_आपकी_key' \
  -d '{"awb": "1490012345678", "status": "Delivered", "status_date": "2026-12-02", "action": "update"}'
```

बल्क (एक साथ कई, अधिकतम 500):
```bash
curl -X POST 'https://example.com/api/sync_parcel.php?mode=upsert' \
  -H 'Content-Type: application/json' \
  -H 'X-API-KEY: cpk_आपकी_key' \
  -d '{"parcels": [
        {"awb": "1490012345678", "status": "Delivered", "status_date": "2026-12-02"},
        {"awb": "50712345678", "status": "RTO", "rto_charge": 65},
        {"awb": "SF123456789FPL", "customer_code": "C0002", "courier": "Shadowfax", "payment_type": "Prepaid", "actual_weight": 1.5}
      ]}'
```

---

## 6. सिक्योरिटी

- PDO real prepared statements (`ATTR_EMULATE_PREPARES = false`), `ERRMODE_EXCEPTION`, utf8mb4।
- पासवर्ड `password_hash()` / `password_verify()`, `password_needs_rehash`। यूजर न मिले तब भी dummy hash पर verify (timing attack से बचाव)।
- पासवर्ड नियम: कम से कम 8 अक्षर, letter + number। डिफ़ॉल्ट एडमिन को पहली लॉगिन पर पासवर्ड बदलना जरूरी; एडमिन जिस कस्टमर को बनाता/रीसेट करता है उसे भी।
- Session: HttpOnly, SameSite=Lax, HTTPS पर Secure, `use_strict_mode`, लॉगिन पर `session_regenerate_id`, 2 घंटे idle timeout,
  cookie path ऐप के फोल्डर तक सीमित।
- हर request पर यूजर DB से जांचा जाता है: Inactive किया गया कस्टमर, या जिसका पासवर्ड रीसेट हुआ, अगली request पर बाहर।
- CSRF token हर POST फॉर्म पर (AJAX POST में `X-CSRF-Token` header)। Logout सिर्फ POST + CSRF।
- Login rate limit: 15 मिनट में एक यूजर पर 5 और एक IP से 20 गलत प्रयास।
- Client IP: `REMOTE_ADDR`; request Cloudflare की IP range से आए तभी `CF-Connecting-IP`। अपना reverse proxy हो तो
  `config.php` में `trusted_proxies` में उसका IP/CIDR डालें, तब `X-Forwarded-For` पढ़ा जाता है।
- Headers: `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, CSP (`script-src 'self'`, कोई inline JS/CSS नहीं)।
- कस्टमर का `customer_id` हमेशा session से (list, सर्च, JSON, समरी, export, लेजर)। कस्टमर customer code/नाम से सर्च नहीं कर सकता।
- HTML में सब escape; सर्च हाइलाइट JS में `textContent` से (कोई `innerHTML` नहीं)।
- CSV export में `=`, `+`, `-`, `@` से शुरू वाले टेक्स्ट के आगे `'` (formula injection से बचाव)।
- `.htaccess`: listing बंद; `config/`, `includes/`, `tests/`, `migrations/` और `.sql/.md/.log/.ini` फाइलें ब्लॉक
  (हर संवेदनशील फोल्डर में अपनी `.htaccess` भी, ताकि mod_rewrite न हो तब भी ब्लॉक रहे)।
- बदलाव रिकॉर्ड पैनल से न edit होता है, न delete; कस्टमर को 403।

**Nginx** पर `.htaccess` नहीं चलती; server block में ये जोड़ें। Nginx पहला मेल खाने वाला regex `location` लेता है,
इसलिए ये लाइनें `location ~ \.php$` से **ऊपर** रखें (वरना `config/config.php` जैसी फाइल चल जाएगी)।
Nginx की डिफ़ॉल्ट upload सीमा 1 MB है; Excel import और 2 MB API के लिए `client_max_body_size` बढ़ाएं:
```nginx
client_max_body_size 16M;
location ~ /(config|includes|tests|migrations|tmp|docs)(/|$) { deny all; }
location ~ /\.(?!well-known) { deny all; }
location ~* \.(sql|md|log|ini|mjs|sh|example|bak)$ { deny all; }
# इसके बाद आपका location ~ \.php$ { ... fastcgi_pass ...; }
```
यह config GitHub Actions में Nginx + PHP-FPM पर टेस्ट होता है (`.github/workflows/tests.yml`)।

---

## 7. डेमो डेटा

`sample_data.sql` (पहले स्कीमा import करें):

| कोड | कस्टमर | खासियत |
|---|---|---|
| DEMO1 | Sharma Fashion House (`demo_sharma`) | ज्यादा COD, बैलेंस + |
| DEMO2 | Gupta Electronics (`demo_gupta`) | ज्यादा RTO, बैलेंस − |
| DEMO3 | Patel Industrial Supplies (`demo_patel`) | ज्यादातर B2B Prepaid, बैलेंस − |
| DEMO4 | Khan Handicrafts (`demo_khan`) | मिला-जुला |
| DEMO5 | Verma Organics (`demo_verma`) | छोटा, ज्यादातर Prepaid |

- सबका पासवर्ड `Demo@1234` (ईमेल से भी लॉगिन: `demo.sharma@example.com`)।
- 200 पार्सल, पिछले ~75 दिनों के, 7 कोरियर (हर कोरियर के ढंग के AWB), सभी स्टेटस, Actual और Volumetric दोनों।
- पेमेंट: Bank Transfer, UPI, Cheque।
- तारीखें `CURDATE()` से गिनी जाती हैं, इसलिए डेटा हमेशा हाल का दिखता है। दोबारा चलाने पर डुप्लीकेट नहीं बनते।
- हटाने के लिए `remove_sample_data.sql` — सिर्फ DEMO1-DEMO5 (यूजरनेम `demo_...`) और उनके पार्सल, पेमेंट, keys, audit entries हटाती है।

---

## 8. टेस्ट कैसे चलाएं

ये टेस्ट उसी कंप्यूटर/सर्वर पर चलाएं जहां `config/config.php` है (SSH या लोकल), क्योंकि वे DB में अस्थायी डेटा बनाकर जांचते हैं।
Live साइट पर चलाने से पहले backup लें।

```bash
# API, सुरक्षा, concurrency, हिसाब (132 जांच)
php tests/api_test.php http://localhost/courier-panel --allow-db-writes

# XLSX/CSV reader, normalize (DB नहीं) और import (DB के साथ)
php tests/import_test.php
php tests/import_test.php --allow-db-writes

# Headless browser (Node 18+)
npm i -D playwright && npx playwright install chromium
node tests/browser_test.mjs http://localhost/courier-panel --admin=admin:आपका_पासवर्ड --customer=demo_sharma:Demo@1234
```

- टेस्ट अपने कस्टमर/keys/पार्सल बनाते हैं और आखिर में (बीच में रुकें तब भी shutdown function से) सब हटा देते हैं।
- पास/फेल हिंदी में; कोई फेल हो तो exit code 1।
- `api_test.php` के 20/15/16 parallel request वाले टेस्ट के लिए सर्वर को एक साथ कई request संभालनी चाहिए
  (Apache/PHP-FPM पर होता है; `php -S` के साथ `PHP_CLI_SERVER_WORKERS=8` दें)।
- `unit_test.php` (सर्वर/DB के बिना) और `smoke_test.php` (हर पेज + असली फॉर्म POST; `--big` = 5000 रो upload) भी हैं:
  ```bash
  php tests/unit_test.php
  php tests/smoke_test.php http://localhost/courier-panel --allow-db-writes [--big]
  ```
  `smoke_test.php` एडमिन का पासवर्ड कुछ देर के लिए बदलता है और आखिर में पुराना वापस रख देता है।
- `browser_test.mjs` डेमो डेटा (DEMO1) मांगता है। एडमिन का पासवर्ड अभी `Admin@123` हो तो टेस्ट उसे बदलता है और नया पासवर्ड
  console में छापता है (`--new-pass=` से खुद दे सकते हैं)। Screenshots `tests/output/` में।

### GitHub पर अपने-आप टेस्ट (GitHub Actions)

हर push और pull request पर `.github/workflows/tests.yml` ये सब चलाता है:

| समूह | किन हालात में |
|---|---|
| Unit | PHP 8.0, 8.1, 8.2, 8.3, 8.4, 8.5 |
| DB | PHP × MySQL 5.7 / 8.0 / 8.4 / 9 और MariaDB 10.3 / 10.6 / 10.11 / 11.4 |
| हालात | डोमेन root में, फोल्डर नाम में space, `APP_BASE_URL`, HTTPS proxy + Cloudflare (force_https, Secure cookie, हर यूजर का अलग IP), zip extension के बिना, कम memory (64M) में 5000 रो upload, hardened hosting (`open_basedir`, `disable_functions`, /tmp बंद), strict SQL mode (`ANSI_QUOTES`, `NO_BACKSLASH_ESCAPES`) + अलग time zone, debug mode + `database.sql`, पुरानी installation + migrations |
| वेब सर्वर | Apache + mod_php, Apache + PHP-FPM (mod_php नहीं), Apache बिना mod_rewrite, Nginx + PHP-FPM |
| Browser | Chromium, Firefox, WebKit (डेस्कटॉप, मोबाइल, टैबलेट); screenshots Artifacts में |

---

## 9. आम समस्याएं और हल

**500 Internal Server Error**
- `.htaccess` में `php_value` लाइनें सिर्फ `<IfModule mod_php.c>` के अंदर हैं; LiteSpeed/CloudLinux/PHP-FPM पर उनकी जगह `.user.ini` पढ़ी जाती है।
  फिर भी 500 आए तो `.htaccess` का नाम अस्थायी रूप से बदलकर देखें; ठीक हो जाए तो hosting से पूछें कि कौन सा directive मना है
  (कुछ होस्ट `Options` की अनुमति नहीं देते — तब `Options -Indexes` लाइन हटा दें)।
- PHP वर्जन 8.0 से कम हो तो पेज पर साफ मैसेज आता है; cPanel में वर्जन बदलें।
- असली एरर देखने के लिए: cPanel → *Errors* / `error_log` फाइल, या लोकल पर `APP_DEBUG=true`।

**"डेटाबेस से जुड़ने में समस्या"**
- `config/config.php` में host/नाम/यूजर/पासवर्ड जांचें। cPanel पर नाम और यूजर दोनों में prefix होता है (`myuser_courier`)।
- यूजर को डेटाबेस पर ALL PRIVILEGES दिए हों। Host आम तौर पर `localhost` होता है।
- Import के समय "#1044 Access denied ... CREATE DATABASE" आए तो `database_shared_hosting.sql` इस्तेमाल करें।
- MySQL 5.7 पर "Unknown collation utf8mb4_0900_ai_ci" जैसी एरर हमारी फाइलों से नहीं आती (हम `utf8mb4_unicode_ci` इस्तेमाल करते हैं)।

**Excel import/export पर "zip extension चालू नहीं है"**
- cPanel → *Select PHP Version* → *Extensions* में `zip` पर टिक लगाएं। तब तक CSV इस्तेमाल करें (CSV import/export zip के बिना चलता है)।

**HTTPS redirect / redirect loop**
- `force_https` तभी `true` करें जब SSL सच में लगा हो।
- Cloudflare "Flexible" SSL पर सर्वर तक request HTTP में आती है; पैनल Cloudflare IP से आई request में `X-Forwarded-Proto` / `CF-Visitor`
  देखकर HTTPS पहचानता है, इसलिए loop नहीं बनता। बेहतर है Cloudflare में "Full (strict)" और सर्वर पर AutoSSL।
- `.htaccess` वाला HTTPS redirect (comment किया हुआ) और `force_https` में से एक ही चालू रखें।

**गलत base URL (CSS नहीं लगती, लिंक 404)**
- आम तौर पर अपने-आप पता लगता है। अजीब setup (alias, symlink, proxy के पीछे सब-फोल्डर) में `config.php` में
  `'base_url' => 'https://example.com/panel'` लिखें (या `APP_BASE_URL`)।

**लॉगिन के बाद फिर से लॉगिन पेज**
- ब्राउज़र cookies बंद हैं, या `session.save_path` लिखने योग्य नहीं। HTTP साइट पर HTTPS वाली पुरानी cookie हो तो cookies साफ करें।

**सब यूजर का लॉगिन "बहुत ज्यादा गलत प्रयास" पर रुकता है**
- साइट किसी अपने proxy/load balancer के पीछे है तो उसका IP `trusted_proxies` में डालें, वरना सबका IP एक दिखेगा।
  Cloudflare के लिए कुछ करने की जरूरत नहीं (`trust_cloudflare` = true)।

**बड़ी फाइल अपलोड नहीं होती**
- `.user.ini` / `.htaccess` में 12 MB सीमा है। होस्ट इससे कम रखे तो cPanel → *Select PHP Version* → *Options* में `upload_max_filesize`
  और `post_max_size` बढ़ाएं, या फाइल को हिस्सों में बांटें।
