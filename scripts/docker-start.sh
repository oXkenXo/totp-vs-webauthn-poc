#!/bin/sh
# Starts the Docker image: completes the settings, updates the database, then runs Apache.
set -e

# The host knows the site's address, so it does not have to be typed in. Passkeys are bound to it.
domain="${WEBAUTHN_ID:-${VERCEL_PROJECT_PRODUCTION_URL:-${RAILWAY_PUBLIC_DOMAIN:-$RENDER_EXTERNAL_HOSTNAME}}}"

if [ -z "$domain" ]; then
    echo 'The site has no address yet: generate a domain at the host or set WEBAUTHN_ID, then deploy again.' >&2
    exit 1
fi

export WEBAUTHN_ID="$domain"
export APP_URL="${APP_URL:-https://$domain}"

# The header in which the host's edge puts the visitor's address, replacing whatever the visitor sent.
if [ -n "$VERCEL$RAILWAY_PUBLIC_DOMAIN" ]; then
    export CLIENT_IP_HEADER=X-Real-IP
else
    export CLIENT_IP_HEADER=CF-Connecting-IP
fi

# Render generates the key without the prefix Laravel expects.
case "$APP_KEY" in
    '') echo 'APP_KEY is not set.' >&2; exit 1 ;;
    base64:*) ;;
    *) export APP_KEY="base64:$APP_KEY" ;;
esac

# Email works once the host supplies the sender's MAIL_USERNAME and MAIL_PASSWORD.
if [ -n "$MAIL_USERNAME" ] && [ -n "$MAIL_PASSWORD" ]; then
    export MAIL_MAILER="${MAIL_MAILER:-smtp}"
fi

php artisan config:cache
php artisan migrate --force

exec apache2-foreground
