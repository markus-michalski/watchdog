FROM dunglas/frankenphp:1-php8.4-alpine AS base

WORKDIR /app

ENV TZ=Europe/Berlin

RUN apk add --no-cache tzdata \
    && cp /usr/share/zoneinfo/Europe/Berlin /etc/localtime \
    && echo "Europe/Berlin" > /etc/timezone

RUN install-php-extensions \
    pdo_sqlite \
    pdo_mysql \
    pdo_pgsql \
    sqlite3 \
    intl \
    opcache \
    zip \
    sockets

RUN echo "date.timezone=Europe/Berlin" > /usr/local/etc/php/conf.d/timezone.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Production stage
FROM base AS prod

ENV APP_ENV=prod
ENV FRANKENPHP_CONFIG="worker ./public/index.php"

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction

COPY . .
RUN composer dump-autoload --optimize --no-interaction \
    && composer run-script post-install-cmd --no-interaction \
    && mkdir -p var/tailwind \
    && php bin/console tailwind:build --minify \
    && php bin/console asset-map:compile

RUN mkdir -p var/cache var/log var/data \
    && touch var/data.db \
    && chown -R www-data:www-data var/ public/assets/ /data /config /tmp \
    && chmod -R g+rwX var/ \
    && find var/ -type d -exec chmod g+s {} +

# Stage: assets compiled, dev-deps kept, APP_ENV=dev for profiler/debug toolbar
FROM base AS stage

ENV APP_ENV=dev

COPY composer.json composer.lock ./
RUN composer install --no-scripts --no-autoloader --no-interaction

COPY . .
RUN composer dump-autoload --no-interaction \
    && composer run-script post-install-cmd --no-interaction \
    && mkdir -p var/tailwind \
    && php bin/console tailwind:build --minify \
    && php bin/console asset-map:compile

RUN mkdir -p var/cache var/log var/data \
    && touch var/data.db \
    && chown -R www-data:www-data var/ public/assets/ /data /config /tmp \
    && chmod -R g+rwX var/ \
    && find var/ -type d -exec chmod g+s {} +

# Agent stage — minimal CLI-only image for the watchdog agent
FROM base AS agent

ENV APP_ENV=prod

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction

COPY . .
RUN composer dump-autoload --optimize --no-interaction \
    && composer run-script post-install-cmd --no-interaction

RUN mkdir -p var/cache var/log var/data \
    && php bin/console cache:warmup \
    && chown -R www-data:www-data var/

# The FrankenPHP base image defines a web healthcheck (curl localhost:2019/metrics) that
# only passes while the web server runs. The agent is a CLI loop, so it would always be
# reported "unhealthy". Disabling it here also fixes the agent service in compose files
# outside this repository. See issue #124.
HEALTHCHECK NONE

USER www-data

ENTRYPOINT ["php", "bin/console", "watchdog:agent:run"]

# Development stage (local, code mounted via volume)
FROM base AS dev

ENV APP_ENV=dev

COPY composer.json composer.lock ./
RUN composer install --no-scripts --no-autoloader --no-interaction

COPY . .
RUN composer dump-autoload --no-interaction \
    && composer run-script post-install-cmd --no-interaction

RUN mkdir -p var/cache var/log var/data \
    && touch var/data.db \
    && chown -R www-data:www-data var/ \
    && chmod -R g+rwX var/ \
    && find var/ -type d -exec chmod g+s {} +
