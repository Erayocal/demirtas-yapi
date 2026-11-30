# Demirtaş Yapı Market — framework'süz PHP 8.3 + Apache. Railway veya herhangi bir Docker ortamında çalışır.
FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends libzip-dev libicu-dev libpng-dev unzip git \
    && docker-php-ext-install pdo_mysql zip intl gd \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts
COPY . .
RUN composer dump-autoload --no-dev --optimize \
    && chown -R www-data:www-data /var/www/app

# Belge kökü yalnızca public/: kaynak kod, .env ve vendor web'den erişilemez
RUN sed -ri 's!/var/www/html!/var/www/app/public!g' /etc/apache2/sites-available/000-default.conf /etc/apache2/apache2.conf \
    && printf '<Directory /var/www/app/public>\n    AllowOverride All\n    Require all granted\n</Directory>\nServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/app.conf \
    && a2enconf app \
    && echo 'expose_php = Off' > /usr/local/etc/php/conf.d/app.ini \
    && echo 'date.timezone = Europe/Istanbul' >> /usr/local/etc/php/conf.d/app.ini

ENV APP_ENV=production
# Railway PORT değişkenini verir; Apache o porttan dinler. Her açılışta şema/kullanıcı kurulumu (tekrar çalıştırılabilir).
CMD ["sh", "-c", "sed -i \"s/Listen 80$/Listen ${PORT:-80}/\" /etc/apache2/ports.conf && sed -i \"s/:80>/:${PORT:-80}>/\" /etc/apache2/sites-available/000-default.conf && php bin/console setup && exec apache2-foreground"]
