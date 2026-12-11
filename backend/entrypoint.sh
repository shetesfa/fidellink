#!/bin/bash
set -e

# Render injects $PORT; make Apache listen on it
PORT=${PORT:-80}
sed -i "s/Listen 80/Listen $PORT/" /etc/apache2/ports.conf
sed -i "s/:80>/:$PORT>/" /etc/apache2/sites-available/000-default.conf

mkdir -p database storage/app/public storage/framework/cache \
  storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
touch database/database.sqlite
chown -R www-data:www-data storage bootstrap/cache database

# Idempotent boot: committed database.sqlite already has all 38 migrations;
# migrate + seed are no-ops on a warm DB and build it on a fresh one.
php artisan package:discover --ansi || true
php artisan migrate:fresh --force
php artisan db:seed --force || true
# Test-deploy helper: verify the seed teacher account (see verify_teacher.php).
# verify_teacher removed: Tesfa wants zero seeded users (2026-12-11)
php artisan storage:link || true

exec apache2-foreground
