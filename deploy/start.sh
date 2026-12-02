#!/bin/sh
set -eu

: "${DB_HOST:?Set DB_HOST to the database private hostname}"
: "${DB_NAME:?Set DB_NAME to the database name}"
: "${DB_USER:?Set DB_USER to the database username}"
: "${DB_PASS:?Set DB_PASS to the database password}"
: "${BLOG_MAKER_PASSWORD:?Set BLOG_MAKER_PASSWORD to a strong password}"

if [ -z "${APP_ORIGIN:-}" ] && [ -n "${RAILWAY_PUBLIC_DOMAIN:-}" ]; then
    export APP_ORIGIN="https://$RAILWAY_PUBLIC_DOMAIN"
fi
if ! printf '%s' "${APP_ORIGIN:-}" | grep -Eq '^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?$'; then
    echo 'Set APP_ORIGIN to the public HTTPS address without a trailing slash.' >&2
    exit 1
fi

if [ "${#BLOG_MAKER_PASSWORD}" -lt 16 ] || [ "${#BLOG_MAKER_PASSWORD}" -gt 72 ] || \
    [ "$(printf '%s' "$BLOG_MAKER_PASSWORD" | wc -c)" -gt 72 ]; then
    echo 'BLOG_MAKER_PASSWORD must have at least 16 characters and at most 72 bytes.' >&2
    exit 1
fi
umask 027
printf '%s\n' "$BLOG_MAKER_PASSWORD" | htpasswd -Bci /etc/apache2/blog-maker.htpasswd blogmaker
chgrp www-data /etc/apache2/blog-maker.htpasswd
chmod 640 /etc/apache2/blog-maker.htpasswd
unset BLOG_MAKER_PASSWORD

port=${PORT:-80}
case "$port" in
    *[!0-9]*|'') echo 'PORT must be numeric.' >&2; exit 1 ;;
esac
sed -i "s/^Listen 80$/Listen $port/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:80>/<VirtualHost *:$port>/" /etc/apache2/sites-available/000-default.conf

php /opt/blog-maker/database/init.php
exec apache2-foreground
