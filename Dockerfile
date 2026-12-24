FROM php:8.6.1-apache-trixie@sha256:2d32fba858407e43fb6693f2c90054dede2f4277c74380910c4482f4091491ac

# Imagen base fijada por versión y digest para que los builds sean reproducibles.
# Dependabot mantiene ambos valores mediante actualizaciones explícitas.

# Activar módulos Apache necesarios para .htaccess y cabeceras
RUN a2enmod rewrite headers setenvif remoteip

# Instalar dependencias del sistema y extensiones PHP
RUN apt-get update && apt-get install -y --no-install-recommends \
        libpng-dev \
        libjpeg-dev \
        libwebp-dev \
        libsqlite3-dev \
        libzip-dev \
        pkg-config \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo_sqlite gd zip exif

# La aplicación y el entrypoint deben abrir siempre la misma base persistente,
# incluso cuando la imagen se ejecuta directamente sin docker-compose.yml.
ENV PODCAST_DB_PATH=/var/www/html/data/podcast.sqlite

# Límites de subida para audios (hasta 128 MiB)
COPY docker/php-uploads.ini $PHP_INI_DIR/conf.d/uploads.ini
COPY docker/php-production.ini $PHP_INI_DIR/conf.d/production.ini

# Configuración del VirtualHost
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf

# Script de arranque
COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

# Código de la aplicación
COPY --chown=www-data:www-data . /var/www/html/

# Pre-crear directorios de datos (serán sobreescritos por los volúmenes)
RUN mkdir -p \
        /var/www/html/audios \
        /var/www/html/images \
        /var/www/html/cache \
        /var/www/html/data \
    && chown -R www-data:www-data \
        /var/www/html/audios \
        /var/www/html/images \
        /var/www/html/cache \
        /var/www/html/data

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD ["php", "/var/www/html/docker/healthcheck.php"]

ENTRYPOINT ["/entrypoint.sh"]
