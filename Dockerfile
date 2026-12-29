# WMS MultiStock Manager - imagen PHP + Apache
FROM php:8.2-apache

# UID/GID del usuario del host para que el bind-mount sea escribible
# (coincide con el usuario local por defecto, ajustable con --build-arg)
ARG UID=1000
ARG GID=1000

RUN apt-get update && apt-get install -y --no-install-recommends \
        libzip-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libonig-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql gd zip mbstring \
    && rm -rf /var/lib/apt/lists/*

# Apache: reescritura, headers, expiración y PHP como módulo
RUN a2enmod rewrite headers expires

# Hacer que www-data coincida con el usuario del host (evita problemas de permisos)
RUN groupmod -o -g "${GID}" www-data \
    && usermod -o -u "${UID}" -g "${GID}" www-data

# Configuración de PHP y de Apache
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-wms.ini
COPY docker/apache.conf /etc/apache2/conf-enabled/zz-wms.conf

WORKDIR /var/www/html

EXPOSE 80
