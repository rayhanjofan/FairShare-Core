FROM php:8.2-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql opcache \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

RUN { \
        echo 'expose_php=Off'; \
        echo 'session.use_strict_mode=1'; \
        echo 'session.cookie_httponly=1'; \
        echo 'session.cookie_samesite=Lax'; \
    } > /usr/local/etc/php/conf.d/fairshare-security.ini \
    && { \
        echo 'opcache.enable=1'; \
        echo 'opcache.memory_consumption=128'; \
        echo 'opcache.interned_strings_buffer=8'; \
        echo 'opcache.max_accelerated_files=4000'; \
        echo 'opcache.validate_timestamps=0'; \
    } > /usr/local/etc/php/conf.d/fairshare-opcache.ini

RUN printf '%s\n' \
    '<Directory /var/www/html>' \
    '    Options -Indexes +FollowSymLinks' \
    '    AllowOverride All' \
    '    Require all granted' \
    '</Directory>' \
    'ServerName localhost' \
    > /etc/apache2/conf-available/fairshare.conf \
    && a2enconf fairshare

WORKDIR /var/www/html
COPY . /var/www/html
COPY scripts/start-render.sh /usr/local/bin/start-render.sh

RUN sed -i 's/\r$//' /usr/local/bin/start-render.sh \
    && chmod +x /usr/local/bin/start-render.sh \
    && mkdir -p /var/www/html/storage/logs /var/www/html/data \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/data

EXPOSE 10000
CMD ["/usr/local/bin/start-render.sh"]
