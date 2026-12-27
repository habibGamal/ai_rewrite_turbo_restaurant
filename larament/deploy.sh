#!/bin/sh
set -e

cd /var/www/turbo_restaurant

git reset --hard

git pull

echo "::step:: system تحديث حزم النظام"

if [ ! -x /usr/local/bin/wkhtmltoimage ]; then

    if [ -f ./wkhtmltoimage ]; then

        echo "Installing wkhtmltoimage to /usr/local/bin"

        cp ./wkhtmltoimage /usr/local/bin/wkhtmltoimage

        chmod +x /usr/local/bin/wkhtmltoimage

    else

        echo "Warning: ./wkhtmltoimage not found, skipping installation"

    fi

fi

if ! apk info -e font-dejavu > /dev/null 2>&1; then

  echo "🖋 Installing font-dejavu..."

  apk update && apk add font-dejavu

  echo "✅ font-dejavu installed successfully."

else

  echo "✔ font-dejavu is already installed."

fi

if ! apk info -e font-droid-nonlatin > /dev/null 2>&1; then

  echo "🖋 Installing font-droid-nonlatin..."

  apk update && apk add font-droid-nonlatin

  echo "✅ font-droid-nonlatin installed successfully."

else

  echo "✔ font-droid-nonlatin is already installed."

fi



cd /var/www/turbo_restaurant/larament
# --- PHP Upgrade & Extension Section ---
if ! php -v | grep -q "PHP 8.4"; then
  echo "🚀 Upgrading PHP to 8.4..."

  apk add php84 \
    php84-cli php84-common php84-fpm php84-opcache php84-pcntl \
    php84-mbstring php84-intl php84-xml php84-curl \
    php84-gd php84-zip php84-pdo php84-pdo_mysql \
    php84-mysqli php84-phar php84-session php84-tokenizer \
    php84-calendar php84-fileinfo php84-dom php84-iconv php84-mysqlnd \
    php84-xmlreader php84-xmlwriter php84-simplexml php84-sodium

  ln -sf /usr/bin/php84 /usr/bin/php
  [ -f /usr/bin/composer ] && sed -i 's/php83/php84/g' /usr/bin/composer

  # --- SOCKET CONFIGURATION ---
  echo "🔧 Configuring PHP-FPM 8.4 Socket..."
  WWW_CONF="/etc/php84/php-fpm.d/www.conf"
  sed -i 's|^listen =.*|listen = /run/php-fpm84/php-fpm.sock|' $WWW_CONF
  sed -i 's|^;listen.owner =.*|listen.owner = nginx|' $WWW_CONF
  sed -i 's|^;listen.group =.*|listen.group = nginx|' $WWW_CONF
  sed -i 's|^;listen.mode =.*|listen.mode = 0660|' $WWW_CONF

  rc-service php-fpm83 stop || true
  rc-update del php-fpm83 || true
  rc-service php-fpm84 restart
  rc-update add php-fpm84

  NGINX_CONF="/etc/nginx/http.d/localturbo.system.conf"
  if [ -f "$NGINX_CONF" ]; then
    sed -i 's|fastcgi_pass .*|fastcgi_pass unix:/run/php-fpm84/php-fpm.sock;|' $NGINX_CONF
    nginx -t && rc-service nginx reload || true
  fi

  NGINX_CONF="/etc/nginx/http.d/phpmyadmin.conf"
  if [ -f "$NGINX_CONF" ]; then
    sed -i 's|fastcgi_pass .*|fastcgi_pass unix:/run/php-fpm84/php-fpm.sock;|' $NGINX_CONF
    nginx -t && rc-service nginx reload || true
  fi
fi

# Ensure required PHP extensions are installed (e.g. for Passport / JWT)
if ! php -m | grep -qi "^sodium$"; then
  echo "🔐 Installing php84-sodium extension..."
  apk update && apk add php84-sodium
  rc-service php-fpm84 restart || true
fi

# --- Deployment Logic ---
cd /var/www/turbo_restaurant/larament

# Ensure scheduler cron entry exists
CRON_JOB="* * * * * cd /var/www/turbo_restaurant/larament && php artisan schedule:run >> /dev/null 2>&1"
(crontab -l 2>/dev/null | grep -qF "$CRON_JOB") || (crontab -l 2>/dev/null; echo "$CRON_JOB") | crontab -

# Export APP_VERSION into .env, ensure TRUSTED_PROXIES is set for HTTPS/OAuth metadata, and pause Pulse
APP_VERSION=$(git describe --tags --always)
if [ -f .env ]; then
  # Without a final newline the appends below would join onto the last line
  if [ -s .env ] && [ -n "$(tail -c 1 .env)" ]; then
    echo >> .env
  fi

  if grep -q "^APP_VERSION=" .env; then
    sed -i "s|^APP_VERSION=.*|APP_VERSION=${APP_VERSION}|" .env
  else
    echo "APP_VERSION=${APP_VERSION}" >> .env
  fi

  if grep -q "^TRUSTED_PROXIES=[[:space:]]*$" .env; then
    sed -i 's|^TRUSTED_PROXIES=.*|TRUSTED_PROXIES=*|' .env
  elif ! grep -q "^TRUSTED_PROXIES=" .env; then
    echo "TRUSTED_PROXIES=*" >> .env
  fi

  if grep -q "^PULSE_ENABLED=" .env; then
    sed -i 's|^PULSE_ENABLED=.*|PULSE_ENABLED=false|' .env
  else
    echo "PULSE_ENABLED=false" >> .env
  fi
fi

echo "::step:: composer تثبيت حزم PHP"
echo "📦 Installing Dependencies..."
composer install --no-dev --optimize-autoloader --no-interaction
echo "::step:: frontend بناء الواجهة"
npm install && npm run build

echo "::step:: permissions ضبط صلاحيات الملفات"
# --- PERMISSIONS SECTION ---
echo "🔐 Setting Laravel Permissions for Filament..."

# 1. Ensure the directories exist
mkdir -p storage/framework/cache/data
mkdir -p storage/framework/sessions
mkdir -p storage/framework/views
mkdir -p storage/logs
mkdir -p bootstrap/cache

# 2. Set Ownership (nobody is the typical Alpine web user)
# We give ownership to nobody so it can write uploads and cache files
chown -R nobody:nobody storage bootstrap/cache public

# 3. Set Permissions
# 775 allows the owner and group (nginx) to write, while others can read
chmod -R 775 storage bootstrap/cache public

# 4. Create the symbolic link for storage if it doesn't exist
php artisan storage:link --force

echo "::step:: migrate تحديث قاعدة البيانات"
# --- Optimization ---
php artisan migrate --force
# OAuth signing keys for the AI assistant (MCP); created once, kept across deploys.
[ -f storage/oauth-private.key ] || php artisan passport:keys --no-interaction
php artisan db:seed --class=RolesAndPermissionsSeeder --force
echo "::step:: cache تجهيز الذاكرة المؤقتة"
php artisan permission:cache-reset
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan cache:clear
php artisan optimize:clear
php artisan optimize

echo "::step:: server ضبط إعدادات PHP وNginx"
echo "🔧 Configuring PHP 8.4 and Nginx Limits (Upload/Post: 300MB, Memory: 1536MB)..."

PHP_INI="/etc/php84/php.ini"
if [ -f "$PHP_INI" ]; then
  sed -i 's|^upload_max_filesize =.*|upload_max_filesize = 300M|' "$PHP_INI"
  sed -i 's|^post_max_size =.*|post_max_size = 300M|' "$PHP_INI"
  sed -i 's|^memory_limit =.*|memory_limit = 1536M|' "$PHP_INI"
  sed -i 's|^max_execution_time =.*|max_execution_time = 300|' "$PHP_INI"
  sed -i 's|^max_input_time =.*|max_input_time = 300|' "$PHP_INI"
  rc-service php-fpm84 restart
fi

echo "✅ PHP 8.4 and Nginx Limits Configured Successfully."
# --- NGINX HTTP & VHOST CONFIGURATION ---
if [ -f /etc/nginx/nginx.conf ]; then
  if grep -q "client_max_body_size" /etc/nginx/nginx.conf; then
    sed -i 's|client_max_body_size .*|client_max_body_size 300M;|' /etc/nginx/nginx.conf
  else
    sed -i '/http {/a \        client_max_body_size 300M;' /etc/nginx/nginx.conf
  fi

  # Bigger FastCGI buffers: large Inertia headers (e.g. /orders) otherwise fail
  # with 502 "upstream sent too big header". Delete then re-add = idempotent.
  VHOST_CONF="/etc/nginx/http.d/localturbo.system.conf"
  if [ -f "$VHOST_CONF" ]; then
    sed -i -E '/fastcgi_(buffer_size|buffers|busy_buffers_size) /d' "$VHOST_CONF"
    sed -i \
      -e '/fastcgi_pass /a \        fastcgi_buffer_size 32k;' \
      -e '/fastcgi_pass /a \        fastcgi_buffers 16 32k;' \
      -e '/fastcgi_pass /a \        fastcgi_busy_buffers_size 64k;' \
      "$VHOST_CONF"
  fi

  nginx -t && rc-service nginx reload
fi

echo "::step:: services ضبط الساعة وبرنامج الإدارة"
# Keep the clock synced: ntpd was found crashed on shop VMs; chrony is the Alpine default.
if ! rc-update show default | grep -q chronyd; then
  echo "⏱ Switching time sync from ntpd to chrony..."
  if apk add chrony; then
    rc-service ntpd stop 2>/dev/null || true
    rc-update del ntpd default 2>/dev/null || true
    rc-update add chronyd default
    rc-service chronyd start || true
  else
    echo "Warning: could not install chrony, time sync unchanged"
  fi
fi

# turbo-agent: live updates from manage_operations (and cloud backup later).
# A failure here never fails the deploy.
sh scripts/install-turbo-agent.sh || echo "Warning: turbo-agent install failed (see above)"
