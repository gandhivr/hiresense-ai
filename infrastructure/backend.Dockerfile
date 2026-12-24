# syntax=docker/dockerfile:1
# Laravel API. The queue worker and the scheduler run this same image with another command
# (docker-compose.yml). Build context: the repository root.

FROM composer:2 AS composer

# PHP 8.4 here, not the 8.2 that XAMPP has: 8.2 stops getting security fixes at the end of 2026.
# CI runs the test suite on both (.github/workflows/ci.yml).
FROM php:8.4-apache-bookworm

RUN apt-get update \
 && apt-get install -y --no-install-recommends libicu-dev libzip-dev unzip \
 && docker-php-ext-install -j"$(nproc)" intl opcache pcntl pdo_mysql zip \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/bin/composer

# PHP: production defaults, plus this app's limits (resume uploads are at most 5 MB).
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY infrastructure/backend/php.ini "$PHP_INI_DIR/conf.d/zz-hiresense.ini"

# Apache: serve public/ only, send every other path to Laravel, and don't advertise versions.
COPY infrastructure/backend/apache.conf /etc/apache2/sites-available/000-default.conf
RUN a2enmod rewrite \
 && sed -ri 's/^ServerTokens .*/ServerTokens Prod/; s/^ServerSignature .*/ServerSignature Off/' /etc/apache2/conf-available/security.conf

WORKDIR /var/www/html

# Dependencies first, so editing the app doesn't reinstall them.
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY backend/ ./
# The skill list is shared with the AI service; Laravel loads it into the skills table.
COPY ai-service/data/skills.json /opt/hiresense/skills.json
ENV SKILLS_TAXONOMY_PATH=/opt/hiresense/skills.json

RUN composer dump-autoload --optimize --no-dev \
 && php artisan package:discover \
 && mkdir -p storage/app/private storage/app/public storage/framework/cache/data \
      storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache

COPY infrastructure/backend/entrypoint.sh /usr/local/bin/hiresense-entrypoint
# Strip Windows line endings in case git checked the script out with them.
RUN sed -i 's/\r$//' /usr/local/bin/hiresense-entrypoint && chmod +x /usr/local/bin/hiresense-entrypoint

ENTRYPOINT ["hiresense-entrypoint"]
CMD ["apache2-foreground"]
