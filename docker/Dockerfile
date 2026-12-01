FROM composer:2@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 AS composer-bin
FROM php:8.4-fpm-bookworm@sha256:54ce0ded7582385bf6b522aff920d2eff5ec60da9476d8c52ce6aa69c9c5c7cb
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev git unzip && docker-php-ext-install pdo_pgsql && rm -rf /var/lib/apt/lists/*
COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --prefer-dist --no-interaction --no-progress --no-scripts
COPY docker/runtime.ini /usr/local/etc/php/conf.d/daily-pass.ini
COPY shared/ shared/
COPY service/ service/
COPY platform-mock/ platform-mock/
COPY public/ public/
COPY bin/ bin/
COPY migrations.php migrations-db.php ./
RUN composer dump-autoload --optimize --no-interaction
