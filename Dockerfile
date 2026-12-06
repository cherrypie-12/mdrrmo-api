FROM php:8.3-apache

# Install PostgreSQL dependencies and PHP PDO driver
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

# Apache document root
ENV APACHE_DOCUMENT_ROOT=/var/www/html

# Fix Apache ServerName warning
RUN echo "ServerName localhost" \
    > /etc/apache2/conf-available/servername.conf \
    && a2enconf servername

# Copy public API files
COPY public/ /var/www/html/

# Copy database connection helper
COPY src/ /var/www/src/

# Verify database connection helper
RUN test -f /var/www/src/db_connection.php \
    && php -l /var/www/src/db_connection.php

# Set ownership and permissions
RUN chown -R www-data:www-data /var/www/html /var/www/src \
    && chmod 755 /var/www/src \
    && chmod 644 /var/www/src/db_connection.php

# Configure Apache to use Render's assigned port
RUN printf '%s\n' \
    '#!/bin/sh' \
    'set -eu' \
    'PORT="${PORT:-10000}"' \
    'sed -ri "s/^Listen 80$/Listen ${PORT}/" /etc/apache2/ports.conf' \
    'sed -ri "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf' \
    'exec apache2-foreground' \
    > /usr/local/bin/render-entrypoint \
    && chmod +x /usr/local/bin/render-entrypoint

# Expose default Render port
EXPOSE 10000

# Start Apache
CMD ["/usr/local/bin/render-entrypoint"]
