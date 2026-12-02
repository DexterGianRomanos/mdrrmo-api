FROM php:8.3-apache

RUN apt-get update && apt-get install -y \
    libpq-dev && docker-php-ext-install pdo_pgsql

RUN a2enmod rewrite

COPY public/ /var/www/html/
COPY src/ /var/www/src/

RUN mkdir -p /var/www/html/uploads && chown -R www-data:www-data /var/www

EXPOSE 80
CMD ["sh", "-c", "PORT=${PORT:-80}; sed -i \"s/80/${PORT}/g\" /etc/apache2/ports.conf /etc/apache2/sites-available/000-default.conf && apache2-foreground"]
