#!/usr/bin/env bash
# CI: असली वेब सर्वर पर पैनल लगाएं (/var/www/html/courier-panel)
#   bash tests/ci/setup_webserver.sh apache-modphp | apache-fpm | apache-norewrite | nginx-fpm
set -euo pipefail
MODE="${1:?mode दें}"
SRC="$(cd "$(dirname "$0")/../.." && pwd)"
V=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
APP=/var/www/html/courier-panel
echo "PHP $V, mode $MODE"

sudo apt-get update -q
PKGS="php$V-mysql php$V-zip php$V-mbstring php$V-xml php$V-curl"
case "$MODE" in
  apache-modphp|apache-norewrite) sudo apt-get install -y -q apache2 "libapache2-mod-php$V" $PKGS ;;
  apache-fpm) sudo apt-get install -y -q apache2 "php$V-fpm" $PKGS ;;
  nginx-fpm) sudo apt-get install -y -q nginx "php$V-fpm" $PKGS ;;
  *) echo "अनजान mode"; exit 2 ;;
esac

sudo mkdir -p "$APP"
sudo cp -a "$SRC/." "$APP/"
sudo rm -rf "$APP/.git" "$APP/node_modules" "$APP/tests/output"
sudo tee "$APP/config/config.php" > /dev/null <<'EOF'
<?php
$cfg = require __DIR__ . '/config.example.php';
$cfg['db'] = ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'courier_panel', 'user' => 'root', 'pass' => 'root', 'socket' => ''];
return $cfg;
EOF
echo '<?php echo ini_get("upload_max_filesize"), "|", ini_get("post_max_size");' | sudo tee "$APP/ini_probe.php" > /dev/null
sudo rm -f /var/www/html/index.html /var/www/html/index.nginx-debian.html

if [[ "$MODE" == apache-* ]]; then
  sudo tee /etc/apache2/conf-available/courier.conf > /dev/null <<'EOF'
<Directory /var/www/html>
    AllowOverride All
    Require all granted
</Directory>
EOF
  sudo a2enconf -q courier
  sudo a2enmod -q headers expires
  if [ "$MODE" = "apache-norewrite" ]; then
    sudo a2dismod -q -f rewrite || true      # mod_rewrite नहीं: हर फोल्डर की अपनी .htaccess से ब्लॉक होना चाहिए
  else
    sudo a2enmod -q rewrite
  fi
  if [ "$MODE" = "apache-fpm" ]; then
    # mod_php नहीं (LiteSpeed/CloudLinux/PHP-FPM जैसी हालत): .htaccess की php_value लाइनें 500 न दें, .user.ini लगे
    sudo a2dismod -q -f "php$V" 2>/dev/null || true
    sudo a2dismod -q -f mpm_prefork 2>/dev/null || true
    sudo a2enmod -q mpm_event proxy_fcgi setenvif
    sudo a2enconf -q "php$V-fpm"
    sudo systemctl restart "php$V-fpm"
  fi
  sudo apache2ctl configtest
  sudo systemctl restart apache2
  apache2ctl -M 2>/dev/null | grep -E 'php|rewrite|proxy_fcgi|mpm' || true
else
  sudo tee /etc/nginx/sites-available/default > /dev/null <<EOF
server {
    listen 80 default_server;
    root /var/www/html;
    index index.php;
    client_max_body_size 16M;

    # README वाले नियम — PHP location से ऊपर
    location ~ /(config|includes|tests|migrations|tmp|docs)(/|\$) { deny all; }
    location ~ /\.(?!well-known) { deny all; }
    location ~* \.(sql|md|log|ini|mjs|sh|example|bak)\$ { deny all; }

    location / { try_files \$uri \$uri/ =404; }
    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php$V-fpm.sock;
    }
}
EOF
  sudo nginx -t
  sudo systemctl restart "php$V-fpm" nginx
fi
for i in $(seq 1 20); do curl -fs -o /dev/null http://127.0.0.1/courier-panel/login.php && break; sleep 1; done
curl -s -o /dev/null -w 'login.php -> %{http_code}\n' http://127.0.0.1/courier-panel/login.php
