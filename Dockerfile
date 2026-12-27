FROM php:8.2-apache

ENV PORT=4009

# Install system dependencies and required PHP extensions (pdo_mysql, gd)
RUN apt-get update && apt-get install -y --no-install-recommends \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libwebp-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql gd \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Configure PHP runtime limits and writable session directory
RUN { \
        echo 'upload_max_filesize=32M'; \
        echo 'post_max_size=36M'; \
        echo 'memory_limit=256M'; \
        echo 'max_execution_time=60'; \
        echo 'session.save_path=/tmp'; \
        echo 'display_errors=Off'; \
        echo 'log_errors=On'; \
    } > /usr/local/etc/php/conf.d/booknest.ini

# Use /app as Apache DocumentRoot so runtime cwd ("/app") always exists
WORKDIR /app

RUN sed -ri -e 's!/var/www/html!/app!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && sed -ri -e 's/^Listen 80$/Listen 4009/' /etc/apache2/ports.conf \
    && sed -ri -e 's/<VirtualHost \*:80>/<VirtualHost *:4009>/' /etc/apache2/sites-available/000-default.conf \
    && { \
        echo 'ServerName localhost'; \
        echo '<Directory /app>'; \
        echo '    Options -Indexes +FollowSymLinks'; \
        echo '    AllowOverride All'; \
        echo '    Require all granted'; \
        echo '</Directory>'; \
    } > /etc/apache2/conf-available/booknest.conf \
    && a2enconf booknest

COPY . /app/
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh

RUN sed -i 's/\r$//' /usr/local/bin/docker-entrypoint.sh \
    && chmod +x /usr/local/bin/docker-entrypoint.sh \
    && mkdir -p /app/uploads/covers /app/uploads/ebooks /app/uploads/payment_screenshots /app/uploads/subscription_proofs /app/uploads/author_qrs /app/uploads/shipping_receipts \
    && chown -R www-data:www-data /app/uploads \
    && chmod -R 775 /app/uploads

EXPOSE 4009

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
