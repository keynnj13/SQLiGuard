# syntax=docker/dockerfile:1

# SQLiGuard container image for a Render Docker Web Service.
#
# - PHP 8.5: composer.json allows ^8.3, but the locked Symfony 8 components
#   require PHP >= 8.4.1, and the project is developed and tested on PHP 8.5.
# - No .env, credentials or APP_KEY are baked in. Every secret is supplied at
#   runtime through Render environment variables.
# - No migrations, seeding or database access happen during the build.

ARG PHP_VERSION=8.5
# Node 24.11.1 bundles npm 11.6.2, the version package-lock.json was written
# with. Newer npm releases reject this lock file (the optional dev tool
# @laravel/multiplex lists react, which the lock does not contain). Node is
# used only in the asset build stage and is not part of the final image.
ARG NODE_VERSION=24.11.1

###############################################################################
# Stage 1: PHP + Apache base shared by the Composer stage and the final image.
###############################################################################
FROM php:${PHP_VERSION}-apache AS base

# Extensions: the official image already provides ctype, dom, fileinfo, filter,
# hash, iconv, json, libxml, mbstring, openssl, pcre, session, tokenizer and xml
# (everything composer.lock requires). pdo_pgsql is added for the `pgsql` and
# `lab` PostgreSQL connections. OPcache is built into PHP 8.5.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq5 libpq-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql \
    && apt-get purge -y --auto-remove libpq-dev \
    && rm -rf /var/lib/apt/lists/*

# Production php.ini with OPcache tuned for an immutable image.
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && { \
        echo 'opcache.enable=1'; \
        echo 'opcache.memory_consumption=128'; \
        echo 'opcache.interned_strings_buffer=16'; \
        echo 'opcache.max_accelerated_files=20000'; \
        echo 'opcache.validate_timestamps=0'; \
        echo 'expose_php=Off'; \
    } > "$PHP_INI_DIR/conf.d/zz-sqliguard.ini"

# Apache: serve Laravel from /public, allow its .htaccess rewrites, and listen
# on the port Render assigns through $PORT (Apache expands ${PORT} at startup).
# Render terminates TLS, so the vhost ServerName carries https and port 443:
# redirects Apache builds itself (the trailing-slash rule in public/.htaccess)
# then use https://<request host>/ instead of http://<host>:$PORT/. Laravel's
# own URLs follow X-Forwarded-Proto instead (bootstrap/app.php).
ENV PORT=8080
RUN a2enmod rewrite \
    && sed -ri 's/^Listen 80$/Listen ${PORT}/' /etc/apache2/ports.conf \
    && { \
        echo '<VirtualHost *:${PORT}>'; \
        echo '    ServerName https://localhost:443'; \
        echo '    UseCanonicalName Off'; \
        echo '    DocumentRoot /var/www/html/public'; \
        echo '    <Directory /var/www/html/public>'; \
        echo '        Options -Indexes +FollowSymLinks'; \
        echo '        AllowOverride All'; \
        echo '        Require all granted'; \
        echo '    </Directory>'; \
        echo '    ErrorLog /proc/self/fd/2'; \
        echo '    CustomLog /proc/self/fd/1 combined'; \
        echo '</VirtualHost>'; \
    } > /etc/apache2/sites-available/000-default.conf \
    && echo 'ServerName localhost' > /etc/apache2/conf-available/servername.conf \
    && echo 'ServerTokens Prod' >> /etc/apache2/conf-available/servername.conf \
    && echo 'ServerSignature Off' >> /etc/apache2/conf-available/servername.conf \
    && a2enconf servername

WORKDIR /var/www/html

###############################################################################
# Stage 2: Composer dependencies from the existing composer.lock (no dev).
###############################################################################
FROM base AS vendor

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1

# Install from the lock file first so this layer is cached between code changes.
COPY composer.json composer.lock ./
RUN composer install \
        --no-dev \
        --no-interaction \
        --no-progress \
        --prefer-dist \
        --no-scripts \
        --no-autoloader

# Add the application and build the optimized autoloader. This runs the
# post-autoload-dump scripts (package:discover), which need no .env or database.
COPY . .
RUN mkdir -p bootstrap/cache \
    && composer dump-autoload --no-dev --optimize --no-interaction

###############################################################################
# Stage 3: Frontend assets with the existing `npm run build` (Vite).
###############################################################################
FROM node:${NODE_VERSION}-bookworm-slim AS assets

WORKDIR /app

# npm ci installs exactly what package-lock.json pins; .npmrc keeps
# ignore-scripts=true, as in local development.
COPY package.json package-lock.json .npmrc ./
RUN npm ci --no-audit --no-fund

COPY vite.config.js ./
COPY resources ./resources
COPY public ./public
RUN npm run build

###############################################################################
# Stage 4: Final runtime image (no Composer, Node or build tools).
###############################################################################
FROM base AS app

# Safe, non-secret defaults. Render environment variables override them.
# APP_ENV=production keeps Vulnerable Mode refused: VulnerableMode::isAvailable()
# requires APP_ENV=local. APP_NAME and DB_CONNECTION mirror .env.example, since
# no .env is shipped (without DB_CONNECTION, Laravel would fall back to SQLite
# instead of the project's default `pgsql` connection). TRUSTED_PROXIES=*
# trusts X-Forwarded-Proto (the only forwarded header trusted, see
# bootstrap/app.php) from Render's TLS-terminating proxy, whose addresses are
# not fixed, so URLs use https. Logs go to stderr because the container
# filesystem is ephemeral and Render collects stdout/stderr.
ENV APP_NAME=SQLiGuard \
    APP_ENV=production \
    APP_DEBUG=false \
    DB_CONNECTION=pgsql \
    TRUSTED_PROXIES=* \
    LOG_CHANNEL=stderr

COPY --from=vendor --chown=www-data:www-data /var/www/html /var/www/html
COPY --from=assets --chown=www-data:www-data /app/public/build /var/www/html/public/build

# Laravel needs to write to storage/ and bootstrap/cache/ only.
RUN mkdir -p \
        storage/app/private \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/testing \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && find storage bootstrap/cache -type d -exec chmod 775 {} + \
    && find storage bootstrap/cache -type f -exec chmod 664 {} +

EXPOSE 8080

# Cache configuration, routes, events and views at startup (not at build time),
# so they are built from the runtime environment variables. Migrations are
# never run here.
CMD ["sh", "-c", "php artisan optimize && chown -R www-data:www-data storage bootstrap/cache && exec apache2-foreground"]
