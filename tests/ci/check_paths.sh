#!/usr/bin/env bash
# वेब सर्वर के नियम जांचें: संवेदनशील फाइलें/फोल्डर 403/404, listing बंद, पेज 200.
#   bash tests/ci/check_paths.sh <base-url> [expected-upload-limit, जैसे 12M]
# expected-upload-limit देने पर <base>/ini_probe.php (CI में बनाई गई) से upload_max_filesize जांचता है।
set -u
U="${1:?base-url दें}"
EXPECT_INI="${2:-}"
fail=0
code() { curl -s -o /dev/null -w '%{http_code}' "$U/$1"; }
check() {
  local c; c=$(code "$1")
  if [[ " $2 " == *" $c "* ]]; then echo "OK   $c /$1"; else echo "FAIL /$1 => $c (चाहिए: $2)"; fail=1; fi
}
check ""                      "302 303"
check login.php               "200"
check assets/css/style.css    "200"
check assets/js/app.js        "200"
check api/sync_parcel.php     "405"
for p in config/config.example.php config/ config/.htaccess includes/db.php includes/ includes/views/ledger.php \
         tests/api_test.php tests/ tests/ci/check_paths.sh migrations/ migrations/001_users_password_columns.sql \
         database.sql database_shared_hosting.sql sample_data.sql remove_sample_data.sql README.md docs/original_prompt.md \
         .htaccess .user.ini .gitignore tests/browser_test.mjs tmp/ tmp/.htaccess; do
  check "$p" "403 404"
done
# config.php हो या न हो, कभी 200 नहीं
check config/config.php "403 404"
c=$(code assets/)
if [ "$c" = "200" ] && curl -s "$U/assets/" | grep -qi 'index of'; then echo "FAIL /assets/ directory listing खुली"; fail=1; else echo "OK   $c /assets/ (listing बंद)"; fi
if [ -n "$EXPECT_INI" ]; then
  ini=$(curl -s "$U/ini_probe.php")
  echo "upload_max_filesize|post_max_size = $ini"
  [[ "$ini" == "$EXPECT_INI|"* ]] || { echo "FAIL PHP सेटिंग (.htaccess/.user.ini) नहीं लगी: '$ini'"; fail=1; }
fi
echo "--- headers"
curl -s -D - -o /dev/null "$U/login.php" | grep -iE '^(content-security-policy|x-frame-options|x-content-type-options|referrer-policy|set-cookie)'
exit $fail
