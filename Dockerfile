# Apache + PHP 8.3 running the example API (examples/apache) on top of this package.
# Also a reference for the server setup: PHP 8.2+, FFI with ffi.enable=true, GD (JPEG/WebP), EXIF.
#
#   docker build -t anpr-php .
#   docker run --rm -p 8080:80 anpr-php
#   curl -F "image=@tests/images/car_2.jpg" http://localhost:8080/api.php
FROM php:8.3-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends libffi-dev libjpeg62-turbo-dev libpng-dev libwebp-dev unzip \
 && docker-php-ext-configure gd --with-jpeg --with-webp \
 && docker-php-ext-install -j"$(nproc)" ffi gd exif \
 && rm -rf /var/lib/apt/lists/* \
 && a2enmod rewrite \
 && sed -ri 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
 && printf 'ffi.enable=true\nupload_max_filesize=15M\npost_max_size=16M\nmemory_limit=512M\n' > /usr/local/etc/php/conf.d/anpr.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# The package itself; the app installs it from this local copy (on a real server: from Packagist)
COPY . /opt/anpr
WORKDIR /var/www/html
COPY examples/apache/ ./
RUN composer config repositories.anpr '{"type": "path", "url": "/opt/anpr", "options": {"symlink": false}}' \
 && composer require --no-update 'cartrade/anpr:*@dev' \
 && composer install --no-dev --no-interaction --optimize-autoloader \
 && vendor/bin/anpr check
