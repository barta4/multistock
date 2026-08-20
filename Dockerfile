# Usar una imagen oficial de PHP con Apache
FROM php:8.1-apache

# --- 1. INSTALACIÓN DE DEPENDENCIAS ---

# Instalar librerías del sistema necesarias para las extensiones de PHP
# y otras utilidades como git, zip.
RUN apt-get update && apt-get install -y \
    libfreetype6-dev \
    libjpeg62-turbo-dev \
    libpng-dev \
    libzip-dev \
    zip \
    unzip \
    git \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) gd pdo pdo_mysql zip

# --- 2. CONFIGURACIÓN DE APACHE ---

# Habilitar mod_rewrite de Apache para URLs amigables
RUN a2enmod rewrite

# Copiar el archivo de configuración del virtual host personalizado.
# Esto hace que el DocumentRoot apunte a /var/www/html/public
COPY docker/000-default.conf /etc/apache2/sites-available/000-default.conf

# --- 3. CONFIGURACIÓN DE LA APLICACIÓN ---

# Establecer el directorio de trabajo
WORKDIR /var/www/html

# Copiar todos los archivos de la aplicación al directorio de trabajo
COPY . .

# --- 4. PERMISOS ---

# Dar permisos de escritura al servidor web sobre los directorios que lo necesiten.
# Por ejemplo, para el archivo de log de remitos.
RUN chown -R www-data:www-data /var/www/html/remitos /var/www/html/api/cache