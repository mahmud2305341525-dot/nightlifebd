#!/bin/sh
set -eu

mkdir -p \
    /var/www/html/storage/app/private/incident_photos \
    /var/www/html/storage/app/public \
    /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/bootstrap/cache

chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

# Worker / Cron / Custom command mode: avoid rebuilding route/view caches on every cron tick
if [ "$#" -gt 0 ]; then
    if [ -n "${APP_KEY:-}" ] && [ ! -f /var/www/html/bootstrap/cache/config.php ]; then
        php /var/www/html/artisan config:cache
    fi
    exec "$@"
fi

# Web mode: warm production caches and bind Nginx dynamically to Render's $PORT (default 10000)
if [ -n "${APP_KEY:-}" ]; then
    php /var/www/html/artisan config:cache
    php /var/www/html/artisan route:cache
    php /var/www/html/artisan view:cache
fi
export PORT="${PORT:-10000}"
envsubst '${PORT}' < /etc/nginx/templates/default.conf.template > /etc/nginx/http.d/default.conf

php /var/www/html/artisan storage:link --force >/dev/null 2>&1 || true

php-fpm -D
FPM_PID=$(pgrep -n php-fpm || true)

nginx -g 'daemon off;' &
NGINX_PID=$!

shutdown_handler() {
    echo "Gracefully shutting down Nginx and PHP-FPM..."
    kill -TERM "$NGINX_PID" 2>/dev/null || true
    if [ -n "$FPM_PID" ]; then
        kill -QUIT "$FPM_PID" 2>/dev/null || true
    fi
    wait "$NGINX_PID" 2>/dev/null || true
    exit 0
}

trap shutdown_handler TERM INT

wait "$NGINX_PID"
