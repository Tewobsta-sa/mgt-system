#!/usr/bin/env bash
set -e
cd /var/www/html

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"

echo "Waiting for database at ${DB_HOST}:${DB_PORT}..."
tries=0
until php -r 'try { new PDO("mysql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT"), getenv("DB_USERNAME"), getenv("DB_PASSWORD")); } catch (Throwable $e) { exit(1); }'; do
    tries=$((tries + 1))
    if [ "$tries" -gt 60 ]; then
        echo "Database not reachable after 120s, giving up."
        exit 1
    fi
    sleep 2
done
echo "Database is up."

php artisan package:discover --ansi || true

# Full app initialization only for the web server container.
# Workers (queue:work, etc.) reuse the same image and skip this.
if [ "$1" = "apache2-foreground" ]; then
    if [ -z "${APP_KEY:-}" ]; then
        [ -f .env ] || cp .env.example .env
        php artisan key:generate --force --ansi
    fi
    php artisan migrate --force --ansi
    php artisan storage:link 2>/dev/null || true
    php artisan config:cache --ansi
    php artisan route:cache --ansi
    php artisan view:cache --ansi
    chown -R www-data:www-data storage bootstrap/cache
fi

exec "$@"
