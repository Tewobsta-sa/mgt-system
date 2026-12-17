FROM php:8.3-apache

RUN set -eux; \
    for attempt in 1 2 3 4 5; do \
        apt-get update -o Acquire::Retries=5 \
        && apt-get install -y --no-install-recommends -o Acquire::Retries=5 \
            libpng-dev \
            libjpeg62-turbo-dev \
            libfreetype6-dev \
            libzip-dev \
            libonig-dev \
        && break; \
        echo "apt attempt $attempt failed, retrying in 15s..."; \
        sleep 15; \
        if [ "$attempt" = "5" ]; then exit 1; fi; \
    done; \
    docker-php-ext-configure gd --with-freetype --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" \
        pdo_mysql \
        mbstring \
        zip \
        gd \
        bcmath \
        opcache \
        pcntl; \
    a2enmod rewrite headers; \
    rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf

WORKDIR /var/www/html

# Install dependencies first for better layer caching.
# Retried: composer caches each successful download, so flaky networks
# make progress on every attempt.
ENV COMPOSER_HTTP_STALL_TIMEOUT=180
COPY composer.json composer.lock ./
RUN for attempt in 1 2 3 4 5; do \
        composer install --no-dev --no-scripts --no-autoloader --prefer-dist && break; \
        echo "composer attempt $attempt failed, retrying in 20s..."; \
        sleep 20; \
        if [ "$attempt" = "5" ]; then exit 1; fi; \
    done

COPY . .
RUN composer dump-autoload --optimize --no-scripts \
    && chown -R www-data:www-data storage bootstrap/cache

COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint
RUN chmod +x /usr/local/bin/app-entrypoint

EXPOSE 80
ENTRYPOINT ["app-entrypoint"]
CMD ["apache2-foreground"]
