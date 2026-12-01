FROM php:8.2-apache

# System deps for Laravel 12 + SQLite
RUN apt-get update && apt-get install -y --no-install-recommends \
    git unzip libzip-dev libpng-dev libonig-dev libxml2-dev libicu-dev \
    sqlite3 libsqlite3-dev \
 && docker-php-ext-install pdo pdo_sqlite mbstring exif pcntl bcmath gd zip intl \
 && a2enmod rewrite \
 && apt-get clean && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Build context is backend/ (Render Root Directory = backend)
COPY . /var/www/html

RUN composer install --no-dev --optimize-autoloader --no-interaction --no-scripts \
 && chown -R www-data:www-data storage bootstrap/cache database \
 && chmod -R 775 storage bootstrap/cache

# Serve Laravel's public/ directory
RUN sed -i 's|/var/www/html|/var/www/html/public|g' /etc/apache2/sites-available/000-default.conf

COPY entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

EXPOSE 80
ENTRYPOINT ["/entrypoint.sh"]
