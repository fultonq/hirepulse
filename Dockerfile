# syntax=docker/dockerfile:1.7
#
# Two runtime images from one Dockerfile:
#   --target app  PHP-FPM application (API, migrations, CLI tools)
#   --target web  nginx serving the static UI and proxying /api, /healthz, /readyz to app
# Both run as non-root and are designed for read-only root filesystems.
# For reproducible builds, pin the base images by digest (image@sha256:...) in CI.

ARG PHP_IMAGE=php:8.4-fpm-alpine
# nginx mainline (recommended by nginx for general use; receives security fixes first).
ARG NGINX_IMAGE=nginxinc/nginx-unprivileged:1.31-alpine

FROM ${PHP_IMAGE} AS app
RUN set -eux; \
    apk upgrade --no-cache; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql opcache; \
    rm -rf /tmp/* /usr/src/php*; \
    php -m | grep -qi pdo_mysql; \
    php -r 'exit(defined("PASSWORD_ARGON2ID") ? 0 : 1);'
COPY docker/php/php.ini "$PHP_INI_DIR/conf.d/zz-hirepulse.ini"
COPY docker/php/www.conf /usr/local/etc/php-fpm.d/zz-hirepulse.conf
WORKDIR /var/www/html
# Application code is owned by root and read-only to the runtime user.
COPY app ./app
COPY database ./database
COPY scripts ./scripts
COPY public/index.php ./public/index.php
USER www-data
EXPOSE 9000
STOPSIGNAL SIGQUIT
CMD ["php-fpm", "--nodaemonize"]

FROM ${NGINX_IMAGE} AS web
# Apply Alpine security fixes newer than the base image (it ships as non-root uid 101).
USER root
RUN apk upgrade --no-cache
USER 101
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY docker/nginx/security-headers.conf /etc/nginx/snippets/security-headers.conf
COPY public/index.html /usr/share/nginx/html/index.html
COPY public/assets /usr/share/nginx/html/assets
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD wget -q -O /dev/null http://127.0.0.1:8080/healthz || exit 1
