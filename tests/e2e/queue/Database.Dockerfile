ARG DATABASE_IMAGE=mariadb:12.3@sha256:b34e1f2b9d369e43e98f3345357ad009bbbe05ccba97c83f1ee616b6f614d021
FROM ${DATABASE_IMAGE}

COPY cacti.sql /docker-entrypoint-initdb.d/cacti.sql.source
COPY tests/e2e/queue/mysql-init.sh /docker-entrypoint-initdb.d/10-cacti-schema.sh

# The official MySQL and MariaDB entrypoints source non-executable shell
# initializers, which makes their docker_process_sql helper available.
RUN chmod 0644 /docker-entrypoint-initdb.d/10-cacti-schema.sh \
    /docker-entrypoint-initdb.d/cacti.sql.source

# Both official images ship a mysql account that owns the data directory, and
# their entrypoints initialize the database without root when started as it.
USER mysql
