# Image for hosting providers that run Docker, e.g. Vercel or Render. See "Pengaturan untuk hosting" in README.md.

FROM node:22-slim AS assets
WORKDIR /app
COPY package.json package-lock.json .npmrc ./
COPY scripts scripts
RUN npm ci
# The MediaPipe runtime and face model; stop here if the download failed, instead of relying on Google's CDN.
RUN npm run assets:periocular && test -s public/models/face_landmarker.task \
    && node scripts/compress-mediapipe.mjs
COPY vite.config.js ./
COPY resources resources
RUN npm run build

FROM php:8.3-apache
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev unzip \
    && docker-php-ext-install opcache pdo_mysql pdo_pgsql \
    && rm -rf /var/lib/apt/lists/* \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && a2enmod headers rewrite
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1

WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction
COPY . .
COPY --from=assets /app/public/build public/build
COPY --from=assets /app/public/vendor/mediapipe public/vendor/mediapipe
COPY --from=assets /app/public/models/face_landmarker.task public/models/
RUN composer dump-autoload --no-dev --optimize --no-interaction \
    && php artisan route:cache \
    && php artisan view:cache \
    && chown -R www-data:www-data storage bootstrap/cache
COPY scripts/docker-apache.conf /etc/apache2/sites-available/000-default.conf
RUN echo 'Listen ${PORT}' > /etc/apache2/ports.conf

# Settings every host needs; the host itself only has to supply APP_KEY and DB_URL.
ENV APP_NAME="iGracias Auth POC" APP_ENV=production APP_DEBUG=false DB_CONNECTION=pgsql \
    LOG_CHANNEL=stderr PORT=80 SESSION_SECURE_COOKIE=true TRUSTED_PROXIES=* \
    MAIL_HOST=smtp.gmail.com MAIL_PORT=587 MAIL_FROM_NAME=PerioStecu

EXPOSE 80
CMD ["sh", "scripts/docker-start.sh"]
