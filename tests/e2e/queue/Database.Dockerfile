ARG DATABASE_IMAGE=mariadb:12.3@sha256:627879448e584e4483ca080e2278c504e222324a745185b4e313a4e9a5ae3bba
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
