#!/bin/sh
set -e

TARGET_PORT="${PORT:-4009}"

if [ "$TARGET_PORT" != "4009" ] && [ -w /etc/apache2/ports.conf ] && [ -w /etc/apache2/sites-available/000-default.conf ]; then
    sed -ri "s/^Listen .*/Listen ${TARGET_PORT}/" /etc/apache2/ports.conf
    sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${TARGET_PORT}>/" /etc/apache2/sites-available/000-default.conf
fi

mkdir -p /app/uploads/covers /app/uploads/ebooks /app/uploads/payment_screenshots /app/uploads/subscription_proofs /app/uploads/author_qrs /app/uploads/shipping_receipts 2>/dev/null || true
chown -R www-data:www-data /app/uploads 2>/dev/null || true
chmod -R 775 /app/uploads 2>/dev/null || true

exec apache2-foreground
