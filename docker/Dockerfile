FROM php:8.5-fpm-trixie@sha256:d553ecd923f2c205b416b0823015d9dc1553ac6f45cc9eda534eccb5fa7fd1d9

# rrdtool 1.7.x from Debian meets Cacti's minimum requirement. 1.9+ (source
# build) enables graph tooltip output via graphv — not worth the image size
# trade-off for a dev environment.

RUN apt-get update && apt-get install -y --no-install-recommends \
        apache2 \
        cron \
        default-mysql-client \
        libfreetype6-dev \
        libgmp-dev \
        libicu-dev \
        libjpeg62-turbo-dev \
        libldap2-dev \
        libonig-dev \
        libpng-dev \
        librrd-dev \
        libsnmp-dev \
        libxml2-dev \
        rrdtool \
        snmp \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    # OPcache is compiled into PHP 8.5+, so it is not built here.
    && docker-php-ext-install -j$(nproc) \
        gd gmp intl ldap mbstring \
        pdo pdo_mysql mysqli \
        snmp pcntl posix sockets xml \
    && pecl install apcu && docker-php-ext-enable apcu \
    && apt-get clean && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite headers proxy proxy_fcgi setenvif \
    && a2dismod mpm_prefork \
    && a2enmod mpm_event

COPY apache.conf /etc/apache2/sites-available/cacti.conf
# Static PHP settings (runtime-tunable values are set in entrypoint.sh)
RUN a2dissite 000-default && a2ensite cacti \
    && { \
        echo 'opcache.enable = 1'; \
        echo 'opcache.memory_consumption = 128'; \
        echo 'opcache.interned_strings_buffer = 16'; \
        echo 'opcache.max_accelerated_files = 10000'; \
        echo 'opcache.revalidate_freq = 2'; \
        echo 'opcache.fast_shutdown = 1'; \
        echo 'apc.enabled = 1'; \
        echo 'apc.shm_size = 128M'; \
        echo 'expose_php = Off'; \
    } > /usr/local/etc/php/conf.d/cacti-opcache.ini \
    && { \
        echo '[global]'; \
        echo 'error_log = /proc/self/fd/2'; \
        echo '[www]'; \
        echo 'user = www-data'; \
        echo 'group = www-data'; \
        echo 'listen = 127.0.0.1:9000'; \
        echo 'pm = dynamic'; \
        echo 'pm.max_children = 10'; \
        echo 'pm.start_servers = 2'; \
        echo 'pm.min_spare_servers = 1'; \
        echo 'pm.max_spare_servers = 5'; \
        echo 'access.log = /proc/self/fd/2'; \
        echo 'catch_workers_output = yes'; \
        echo 'decorate_workers_output = no'; \
    } > /usr/local/etc/php-fpm.d/zz-docker.conf \
    && install -d -m 0755 /var/www/html/cacti/cache \
             /var/www/html/cacti/rra \
             /var/www/html/cacti/log \
    && chown -R www-data:www-data /var/www/html/cacti

COPY entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# App code comes from the docker-compose bind mount, not from this image.
WORKDIR /var/www/html/cacti

HEALTHCHECK --interval=30s --timeout=10s --start-period=90s --retries=3 \
    CMD pgrep -x apache2 > /dev/null && pgrep -x php-fpm > /dev/null

EXPOSE 80

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
