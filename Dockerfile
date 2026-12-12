FROM php:8.3-apache

ENV PORT=8080

RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev libonig-dev \
    && docker-php-ext-install curl mbstring pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

RUN sed -ri 's/^Listen 80$/Listen ${PORT}/' /etc/apache2/ports.conf \
    && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/' /etc/apache2/sites-available/000-default.conf \
    && printf '%s\n' 'DirectoryIndex demo/index.html index.php index.html' \
        > /etc/apache2/conf-available/smartfaq-index.conf \
    && a2enconf smartfaq-index

WORKDIR /var/www/html

COPY admin/ ./admin/
COPY api/ ./api/
COPY demo/ ./demo/
COPY includes/ ./includes/
COPY widget/ ./widget/

EXPOSE 8080

CMD ["apache2-foreground"]
