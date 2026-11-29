# PHP-FPM runtime for the disposable browser fixture.
FROM php:8.1-fpm-alpine@sha256:a84e0422af72d9a60a8f73756b622bcd37c5a8f85609e43e0a6e16c0a1a7820e AS fixture

LABEL org.opencontainers.image.title="cacti-e2e-php" \
      org.opencontainers.image.source="https://github.com/Cacti/cacti" \
      org.opencontainers.image.description="PHP-FPM runtime for Cacti Playwright E2E stack (CSP nonce pilot)"

# Build-time packages for the ext compile, then runtime packages. Split into
# two groups so the build-deps can be dropped in a single --virtual cleanup.
# `git` is kept in the runtime layer because the plugin clone step below needs
# it; alternative would be to clone in a builder stage, but a single image
# stays simpler for CI debugging.
RUN set -eux; \
    apk add --no-cache \
        bash \
        git \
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
ARG PLUGIN_THOLD_REF=develop
ARG PLUGIN_MONITOR_REPO=https://github.com/Cacti/plugin_monitor.git
ARG PLUGIN_MONITOR_REF=develop

RUN set -eux; \
    mkdir -p /opt/cacti-plugins; \
    git clone --depth=1 --branch "${PLUGIN_THOLD_REF}" \
        "${PLUGIN_THOLD_REPO}" /opt/cacti-plugins/thold; \
    git clone --depth=1 --branch "${PLUGIN_MONITOR_REF}" \
        "${PLUGIN_MONITOR_REPO}" /opt/cacti-plugins/monitor; \
    rm -rf /opt/cacti-plugins/thold/.git /opt/cacti-plugins/monitor/.git

COPY tests/e2e/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

WORKDIR /var/www/html/cacti
COPY --chown=www-data:www-data . .
# Keep local plugin sources when supplied, otherwise use the fixture revisions.
RUN install -d -o www-data -g www-data log rra cache/boost cache/mibcache cache/realtime cache/spikekill \
    && for plugin in thold monitor; do \
        if [ ! -d "plugins/$plugin" ]; then cp -a "/opt/cacti-plugins/$plugin" plugins/; fi; \
    done \
    && php -r 'require "include/vendor/autoload.php";'

FROM nginx:alpine AS web
COPY --from=fixture /var/www/html/cacti /var/www/html/cacti
COPY tests/e2e/nginx.conf /etc/nginx/conf.d/default.conf

FROM fixture AS php
USER www-data
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm", "-F"]
