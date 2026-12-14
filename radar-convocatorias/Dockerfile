# Radar de Convocatorias · imagen para VPS
FROM php:8.3-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends poppler-utils libpng-dev libjpeg-dev libwebp-dev cron \
 && docker-php-ext-configure gd --with-jpeg --with-webp \
 && docker-php-ext-install gd \
 && rm -rf /var/lib/apt/lists/* \
 && a2enmod rewrite headers

# La raíz web es public/
ENV APACHE_DOCUMENT_ROOT=/var/www/radar/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf \
 && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf \
 && { echo 'upload_max_filesize=10M'; echo 'post_max_size=12M'; echo 'max_execution_time=300'; echo 'expose_php=Off'; } > /usr/local/etc/php/conf.d/radar.ini

WORKDIR /var/www/radar
COPY . /var/www/radar
RUN mkdir -p data public/uploads && chown -R www-data:www-data data public/uploads

# Cron de recordatorios cada hora (lee el .env montado)
RUN echo '0 * * * * www-data /usr/local/bin/php /var/www/radar/cron/recordatorios.php >> /var/www/radar/data/cron.log 2>&1' > /etc/cron.d/radar \
 && chmod 0644 /etc/cron.d/radar

CMD ["bash", "-c", "service cron start && apache2-foreground"]
