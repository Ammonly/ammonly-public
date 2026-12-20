# ==============================================================================
# Multi-Target Production Dockerfile for Ammonly Ecosystem
# For full copyright and license information, please see the LICENSE.md file.
# ==============================================================================

# ------------------------------------------------------------------------------
# 1. Base PHP 8.6-FPM Runtime Environment (OPcache built-in to Zend Engine 4.6)
# ------------------------------------------------------------------------------
FROM php:8.6.0-fpm-alpine AS base

ARG APCU_COMMIT=5f76aa6322da038885e4eeb2b59f9708a4266206
ARG APCU_SHA256=e822ea0fc52a9b68b7e0a84b3c984ce00ed9c7db6cbd54fc077299e3f0afb370

RUN php -r 'if (PHP_VERSION_ID < 80600) { \
        fwrite(STDERR, "FATAL: PHP >= 8.6.0 required. Build with --pull.\n"); \
        exit(1); \
    }' \
    && apk upgrade --no-cache \
    && apk add --no-cache \
    tzdata \
    fcgi \
    tar \
    openssl \
    icu-data-full \
    icu-libs \
    libzip \
    libpng \
    libjpeg-turbo \
    freetype \
    oniguruma \
    && apk add --no-cache --virtual .build-deps \
    $PHPIZE_DEPS \
    icu-dev \
    libzip-dev \
    libpng-dev \
    libjpeg-turbo-dev \
    freetype-dev \
    oniguruma-dev \
    linux-headers \
    && docker-php-source extract \
    && mkdir -p /usr/src/php/ext/apcu \
    && curl -fsSL "https://github.com/krakjoe/apcu/archive/${APCU_COMMIT}.tar.gz" -o /tmp/apcu.tar.gz \
    && echo "${APCU_SHA256}  /tmp/apcu.tar.gz" | sha256sum -c - \
    && tar -xzf /tmp/apcu.tar.gz -C /usr/src/php/ext/apcu --strip-components=1 \
    && rm -f /tmp/apcu.tar.gz \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        pdo_mysql \
        intl \
        zip \
        mbstring \
        bcmath \
        gd \
        apcu \
    && docker-php-source delete \
    && apk del .build-deps \
    && rm -rf /tmp/pear /var/cache/apk/*

ENV TZ=Europe/Warsaw \
    PHP_CLI_MEMORY_LIMIT=512M \
    PHP_OPCACHE_MEMORY=256 \
    PHP_JIT_BUFFER=24M \
    PHP_APCU_SHM=64M \
    FPM_PM_MODE=dynamic \
    FPM_MAX_CHILDREN=30 \
    FPM_START_SERVERS=2 \
    FPM_MIN_SPARE_SERVERS=1 \
    FPM_MAX_SPARE_SERVERS=6 \
    FPM_MAX_REQUESTS=1500 \
    FPM_IDLE_TIMEOUT=20s \
    FPM_MEMORY_LIMIT=192M

COPY config/docker/php-prod.ini /usr/local/etc/php/conf.d/99-ammonly-prod.ini
COPY config/docker/php-fpm.ini /usr/local/etc/php/php-fpm.ini
COPY config/docker/zz-ammonly-fpm.conf /usr/local/etc/php-fpm.d/zz-ammonly-fpm.conf

WORKDIR /var/www/html

# ------------------------------------------------------------------------------
# 2. Composer Dependency Builder (runs on PHP 8.6 `base` runtime)
# ------------------------------------------------------------------------------
FROM base AS vendor-builder

COPY --from=composer:2.11.3 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --no-autoloader \
    --ignore-platform-req=php+ \
    --no-interaction \
    --prefer-dist
COPY src ./src
RUN composer dump-autoload --no-dev --optimize --no-interaction

# ------------------------------------------------------------------------------
# 3. Core Base Layer (Shared Kernel + Cross-Tier Modules)
# ------------------------------------------------------------------------------
FROM base AS core-base

COPY --from=vendor-builder /app/vendor /var/www/html/vendor
RUN mkdir -p /var/www/html/storage/cluster /var/www/html/storage/runtime /var/www/html/storage/logs \
    /var/www/html/storage/updates /var/www/html/storage/maintenance-lock \
    /var/www/html/config/settings /var/www/html/extensions/custom /var/www/html/extensions/release \
    && chown -R www-data:www-data /var/www/html/storage \
    && chmod 0750 /var/www/html/storage/updates /var/www/html/storage/maintenance-lock

COPY LICENSE /var/www/html/LICENSE
COPY licenses /var/www/html/licenses
COPY bin /var/www/html/bin
COPY config /var/www/html/config
RUN find /var/www/html/config/settings -maxdepth 1 -type f -name '*.php' \
        ! -name 'index.php' ! -name '*.example.php' -delete \
    && chown -R root:www-data /var/www/html/config/settings \
    && chmod 0750 /var/www/html/config/settings \
    && find /var/www/html/config/settings -maxdepth 1 -type f -exec chmod 0640 {} +
COPY profiles /var/www/html/profiles
COPY resources /var/www/html/resources
COPY public /var/www/html/public
COPY src /var/www/html/src

USER www-data
EXPOSE 9000
HEALTHCHECK --interval=15s --timeout=3s --start-period=10s --retries=3 \
    CMD SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET cgi-fcgi -bind -connect 127.0.0.1:9000 || exit 1
CMD ["php-fpm"]

# ------------------------------------------------------------------------------
# 4. Target: Generic Workload Tier (Parameterized via AMMONLY_APP_PROFILE)
# ------------------------------------------------------------------------------
FROM core-base AS workload-tier
ARG AMMONLY_APP_PROFILE=crm
USER root
RUN mkdir -p /var/www/html/extensions \
    && printf '%s' "${AMMONLY_APP_PROFILE}" | grep -Eq '^[a-z][a-z0-9_-]{0,31}$' \
    && if [ -d "/var/www/html/profiles/${AMMONLY_APP_PROFILE}/public" ]; then \
        cp -R "/var/www/html/profiles/${AMMONLY_APP_PROFILE}/public/." /var/www/html/public/; \
    fi \
    && for tier_pub in /var/www/html/extensions/*/tiers/"${AMMONLY_APP_PROFILE}"/public; do \
        if [ -d "${tier_pub}" ]; then cp -R "${tier_pub}/." /var/www/html/public/; fi; \
    done
USER www-data
ENV AMMONLY_APP_PROFILE=${AMMONLY_APP_PROFILE}

# ------------------------------------------------------------------------------
# 5. Target: Panel Tier (Global Control Plane)
# ------------------------------------------------------------------------------
FROM core-base AS panel
ENV AMMONLY_APP_PROFILE=panel

# ------------------------------------------------------------------------------
# 6. Target: Helpdesk Tier (Customer Service & Ticket Handling)
# ------------------------------------------------------------------------------
FROM core-base AS helpdesk
ENV AMMONLY_APP_PROFILE=helpdesk

# ------------------------------------------------------------------------------
# 7. Target: CRM Tier (SaaS CRM Business Operations)
# ------------------------------------------------------------------------------
FROM core-base AS crm
ENV AMMONLY_APP_PROFILE=crm

# ------------------------------------------------------------------------------
# 8. Target: Shop Tier (Storefront & eCommerce)
# ------------------------------------------------------------------------------
FROM core-base AS shop
ENV AMMONLY_APP_PROFILE=shop

# ------------------------------------------------------------------------------
# 9. Target: Installer Bootstrap CLI (Panel Runtime + Docker CLI & Compose v2)
# ------------------------------------------------------------------------------
FROM panel AS installer
USER root
RUN apk add --no-cache docker-cli docker-cli-compose openssh-client sshpass
CMD ["php", "/var/www/html/bin/install", "--help"]
