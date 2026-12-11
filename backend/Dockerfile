FROM php:8.2-apache

# System deps for Laravel 12 + SQLite
RUN apt-get update && apt-get install -y --no-install-recommends \
    git unzip curl libzip-dev libpng-dev libonig-dev libxml2-dev libicu-dev \
    sqlite3 libsqlite3-dev \
 && docker-php-ext-install pdo pdo_sqlite pdo_mysql mbstring exif pcntl bcmath gd zip intl \
 && a2enmod rewrite \
 && apt-get clean && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Build context is backend/ (Render Root Directory = backend)
COPY . /var/www/html

# Textbook AI database (17,075 pages, Grades 1-12) lives in the repo root
# at textbook_ai/data/textbooks.db — outside this build context. Download
# it into the image at the path TextbookAiController expects
# (base_path('../textbook_ai/data/textbooks.db')). The page images
# (1.75 GB) stay in GitHub; the API redirects image requests to the raw
# files there. To refresh the DB after a repo update, redeploy with the
# build cache cleared (or touch this file).
RUN mkdir -p /var/www/textbook_ai/data /var/www/exam/data \
 && curl -fL -o /var/www/textbook_ai/data/textbooks.db \
      https://media.githubusercontent.com/media/shetesfa/fidellink/main/textbook_ai/data/textbooks.db \
 && curl -fL -o /var/www/exam/data/exams.db \
      https://raw.githubusercontent.com/shetesfa/fidellink/main/exam/data/exams.db \
 && chown -R www-data:www-data /var/www/textbook_ai /var/www/exam

RUN composer require symfony/brevo-mailer:^7.3 symfony/http-client:^7.3 --no-interaction --no-scripts \
 && composer install --no-dev --optimize-autoloader --no-interaction --no-scripts \
 && chown -R www-data:www-data storage bootstrap/cache database \
 && chmod -R 775 storage bootstrap/cache

# The repo commits bootstrap/cache/packages.php + services.php generated on a
# dev PC, listing dev-only providers (Collision, Termwind, Sail). With
# --no-dev those classes don't exist and Laravel fatals on boot, so drop the
# stale cache and rebuild it from the packages actually installed here.
RUN rm -f bootstrap/cache/packages.php bootstrap/cache/services.php \
    bootstrap/cache/config.php bootstrap/cache/routes-v7.php bootstrap/cache/events.php \
 && php artisan package:discover --ansi

# Serve Laravel's public/ directory
RUN sed -i 's|/var/www/html|/var/www/html/public|g' /etc/apache2/sites-available/000-default.conf

COPY entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

EXPOSE 80
ENTRYPOINT ["/entrypoint.sh"]
