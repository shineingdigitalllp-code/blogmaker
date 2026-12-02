FROM php:8.4-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends apache2-utils libonig-dev python3 python3-venv \
    && docker-php-ext-install mbstring pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

ENV PYTHON_BIN=/opt/blog-maker-python/bin/python
COPY requirements.txt /tmp/blog-maker-requirements.txt
RUN python3 -m venv /opt/blog-maker-python \
    && "$PYTHON_BIN" -m pip install --no-cache-dir -r /tmp/blog-maker-requirements.txt

COPY *.php *.py *.txt /opt/blog-maker/
COPY database/schema.sql database/init.php /opt/blog-maker/database/
COPY assets/ /var/www/html/assets/
COPY manifest.webmanifest /var/www/html/
COPY deploy/blog-maker.conf /etc/apache2/conf-available/blog-maker.conf
COPY --chmod=755 deploy/start.sh /usr/local/bin/start-blog-maker
RUN ln -s /opt/blog-maker/index.php /opt/blog-maker/api.php /var/www/html/ \
    && a2enconf blog-maker

CMD ["start-blog-maker"]
