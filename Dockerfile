FROM php:8.3-apache-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libcurl4-openssl-dev libfreetype6-dev libicu-dev libjpeg62-turbo-dev \
        libonig-dev libpng-dev libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" curl gd intl mbstring pdo_mysql zip \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/development.ini
COPY . /var/www/html/

RUN mkdir -p /var/www/html/tmp/events /var/www/html/uploads /var/www/html/users \
        /var/www/html/assets/uploads /var/www/html/logs /var/www/html/sitemap_cache \
    && chown -R www-data:www-data /var/www/html/tmp /var/www/html/uploads /var/www/html/users \
        /var/www/html/assets/uploads /var/www/html/logs /var/www/html/sitemap_cache
