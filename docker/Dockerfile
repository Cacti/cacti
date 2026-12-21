FROM php:8.5-fpm-trixie@sha256:d553ecd923f2c205b416b0823015d9dc1553ac6f45cc9eda534eccb5fa7fd1d9

# rrdtool 1.7.x from Debian meets Cacti's minimum requirement. 1.9+ (source
# build) enables graph tooltip output via graphv — not worth the image size
# trade-off for a dev environment.

RUN apt-get update && apt-get install -y --no-install-recommends \
        apache2 \
        cron \
        default-mysql-client \
        fping \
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

# Request a page: Apache and php-fpm can both be running while every page fails.
# Cacti answers 200 with a FATAL message when it cannot reach its database, and
# a 401 is a working page behind HTTP basic authentication. cron runs the
# poller, and nothing else notices when it exits.
HEALTHCHECK --interval=30s --timeout=10s --start-period=90s --retries=3 \
    CMD pgrep -x cron > /dev/null || exit 1; \
        case "$(curl -s --max-time 8 -w '%{http_code}' http://127.0.0.1/cacti/index.php || echo 000)" in \
            *'FATAL: '*) exit 1 ;; \
            *2??|*3??|*401) exit 0 ;; \
            *) exit 1 ;; \
        esac

EXPOSE 80

# The php-fpm base image sets SIGQUIT, which Apache does not handle. SIGWINCH
# is its graceful stop.
STOPSIGNAL SIGWINCH

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
