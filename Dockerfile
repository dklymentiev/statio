FROM php:8.3-fpm-alpine

# bcmath is for maxmind-db/reader's pure-PHP decoder (no C extension is
# installed for it); curl is so scripts/geo-update-db.sh can also be run from
# inside the container, not only from the host.
RUN apk add --no-cache \
    nginx \
    supervisor \
    postgresql-dev \
    git \
    unzip \
    wget \
    curl \
 && docker-php-ext-install pdo pdo_pgsql opcache bcmath \
 && rm -rf /var/cache/apk/*

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Install PHP deps (cached layer)
COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --optimize-autoloader

# Copy source
COPY . /app
# The app runs as www-data, whatever the rights of the files were where the image is built.
RUN chmod -R a+rX /app

# Nginx + supervisord config
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/supervisord.conf /etc/supervisor/conf.d/statio.conf

# Errors go to the log, and the version of PHP is nobody's business.
RUN printf 'expose_php = 0\ndisplay_errors = 0\nlog_errors = 1\n' > /usr/local/etc/php/conf.d/statio.ini

# Only nginx in this container talks to PHP; the image of php listens to the whole network.
RUN printf '[www]\nlisten = 127.0.0.1:9000\n' > /usr/local/etc/php-fpm.d/zzz-statio.conf

# Writable dirs
RUN mkdir -p /app/data /app/logs \
 && chown -R www-data:www-data /app/data /app/logs /var/lib/nginx \
 # nginx keeps a large answer or request there on its way; when it cannot, the answer is cut in the middle.
 && su -s /bin/sh www-data -c "test -w /var/lib/nginx/tmp"

# Entrypoint: runs migrations + ensures partitions before starting services
COPY docker/entrypoint.sh /app/docker/entrypoint.sh
RUN chmod +x /app/docker/entrypoint.sh

EXPOSE 8080

# Docker / compose / k8s uses this to decide whether the container is ready
# to receive traffic. /healthz hits the DB so a wedged pg shows as unhealthy.
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD wget -qO- http://127.0.0.1:8080/healthz >/dev/null || exit 1

ENTRYPOINT ["/app/docker/entrypoint.sh"]
