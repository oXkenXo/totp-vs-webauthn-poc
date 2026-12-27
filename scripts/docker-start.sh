#!/bin/sh
# Starts the Docker image: completes the settings, updates the database, then runs Apache.
set -e

# Render knows its own address, so it does not have to be typed in. Passkeys are bound to it.
export APP_URL="${APP_URL:-$RENDER_EXTERNAL_URL}"
export WEBAUTHN_ID="${WEBAUTHN_ID:-$RENDER_EXTERNAL_HOSTNAME}"

# Render generates the key without the prefix Laravel expects.
case "$APP_KEY" in
    '') echo 'APP_KEY is not set.' >&2; exit 1 ;;
    base64:*) ;;
    *) export APP_KEY="base64:$APP_KEY" ;;
esac

php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan migrate --force

# The commands above ran as root; Apache's workers do not.
chown -R www-data:www-data storage bootstrap/cache

exec apache2-foreground
