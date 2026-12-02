# Finote on Render (or any Docker host): PHP 8.3 + Apache.
FROM php:8.3-apache

# Database drivers: PostgreSQL (Supabase) and MySQL.
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev \
 && docker-php-ext-install pdo_pgsql pdo_mysql \
 && rm -rf /var/lib/apt/lists/*

# Production PHP settings, Apache modules and Finote's Apache rules.
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && a2enmod rewrite headers
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-finote.ini"
COPY docker/apache.conf /etc/apache2/conf-enabled/finote.conf
COPY docker/start.sh /usr/local/bin/finote-start
RUN sed -i 's/\r$//' /usr/local/bin/finote-start && chmod +x /usr/local/bin/finote-start

# The app itself (see .dockerignore for what stays out).
COPY . /var/www/html/
RUN mkdir -p /var/www/html/storage && chown -R www-data:www-data /var/www/html/storage

# PHP errors go to the container log (Render -> Logs).
ENV FINOTE_LOG=/dev/stderr
EXPOSE 10000
CMD ["finote-start"]
