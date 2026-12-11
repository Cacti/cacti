# PHP-FPM runtime for the disposable browser fixture.
FROM php:8.2.34-fpm-alpine3.24@sha256:67d419a46a0f68727fa387817eabb448db7ffc48ac8b6146adaa2009974324f4 AS fixture

LABEL org.opencontainers.image.title="cacti-e2e-php" \
      org.opencontainers.image.source="https://github.com/Cacti/cacti" \
      org.opencontainers.image.description="PHP-FPM runtime for Cacti Playwright E2E stack (CSP nonce pilot)"

# Build-time packages for the ext compile, then runtime packages. Split into
# two groups so the build-deps can be dropped in a single --virtual cleanup.
RUN set -eux; \
    apk add --no-cache \
        bash \
        mariadb-client \
        fcgi \
        libpng \
        libxml2 \
        icu-libs \
        gmp \
        libldap \
        net-snmp-libs \
        freetype \
        libjpeg-turbo \
        oniguruma; \
    apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        libpng-dev \
        libxml2-dev \
        icu-dev \
        gmp-dev \
        openldap-dev \
        net-snmp-dev \
        freetype-dev \
        libjpeg-turbo-dev \
        oniguruma-dev \
        linux-headers; \
    docker-php-ext-configure gd --with-freetype --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" \
        pdo_mysql \
        mysqli \
        mbstring \
        xml \
        gd \
        intl \
        gmp \
        ldap \
        snmp \
        sockets; \
    apk del --no-network .build-deps; \
    rm -rf /var/cache/apk/*

ARG PLUGIN_THOLD_REPO=https://github.com/Cacti/plugin_thold.git
ARG PLUGIN_THOLD_REF=6bbfb58492b1e8ce2aeee4690659e54ceb4d1226
ARG PLUGIN_MONITOR_REPO=https://github.com/Cacti/plugin_monitor.git
ARG PLUGIN_MONITOR_REF=353766eba575e6952470375550607e14b5a57a23

COPY tests/e2e/checkout-plugin.sh /usr/local/lib/cacti-checkout-plugin.sh
RUN set -eux; \
    apk add --no-cache --virtual .plugin-fetch git; \
    mkdir -p /opt/cacti-plugins; \
    sh /usr/local/lib/cacti-checkout-plugin.sh "${PLUGIN_THOLD_REPO}" "${PLUGIN_THOLD_REF}" /opt/cacti-plugins/thold; \
    sh /usr/local/lib/cacti-checkout-plugin.sh "${PLUGIN_MONITOR_REPO}" "${PLUGIN_MONITOR_REF}" /opt/cacti-plugins/monitor; \
    apk del --no-network .plugin-fetch

COPY tests/e2e/entrypoint.sh /usr/local/bin/entrypoint.sh
COPY tests/e2e/docker/write-config.php /usr/local/lib/cacti-write-config.php
RUN chmod +x /usr/local/bin/entrypoint.sh
RUN printf '%s\n' '[www]' 'ping.path = /ping' > /usr/local/etc/php-fpm.d/zz-cacti-health.conf

HEALTHCHECK --interval=10s --timeout=5s --start-period=20s --retries=3 \
    CMD SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET \
        cgi-fcgi -bind -connect 127.0.0.1:9000 | grep -q '^pong$'

WORKDIR /var/www/html/cacti
COPY --chown=www-data:www-data . .
# Keep local plugin sources when supplied, otherwise use the fixture revisions.
RUN install -d -o www-data -g www-data log rra cache/boost cache/mibcache cache/realtime cache/spikekill \
    && for plugin in thold monitor; do \
        if [ ! -d "plugins/$plugin" ]; then cp -a "/opt/cacti-plugins/$plugin" plugins/; fi; \
    done \
    && php -r 'require "include/vendor/autoload.php";'

FROM nginx:alpine@sha256:0e5caf3555a79db2f1624c61fb1e585c4298a26384fea83f3e5108e451c1eb2c AS web
COPY --from=fixture /var/www/html/cacti /var/www/html/cacti
COPY tests/e2e/nginx.conf /etc/nginx/conf.d/default.conf

FROM fixture AS php
USER www-data
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm", "-F"]
