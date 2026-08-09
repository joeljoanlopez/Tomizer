# Dependencias primero, en su propia etapa: así un cambio en `src/` no
# invalida la caché de composer, que es lo que más tarda.
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock* ./
# --ignore-platform-reqs: la imagen de composer no trae imagick ni pcntl, pero
# la de runtime sí. Lo que se resuelve aquí son las dependencias PHP, no las
# extensiones.
RUN composer install \
        --no-dev \
        --no-scripts \
        --no-interaction \
        --prefer-dist \
        --optimize-autoloader \
        --ignore-platform-reqs

FROM php:8.3-fpm-alpine AS runtime

# imagick para normalizar portadas, zip para escribir los cbz, pdo_sqlite para
# la cola de jobs y pcntl para que el worker atienda SIGTERM.
# Los delegados de JPEG y WebP van en paquetes aparte del ImageMagick base de
# Alpine (PNG y GIF sí vienen incluidos). Sin ellos Imagick instala y arranca
# sin quejarse, pero falla al decodificar con "no decode delegate for this
# image format" en cuanto llega una portada real -- que son todas.
RUN apk add --no-cache \
        imagemagick imagemagick-libs \
        imagemagick-jpeg imagemagick-webp \
        libzip sqlite-libs \
    && apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS imagemagick-dev libzip-dev pcre-dev sqlite-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_sqlite zip pcntl \
    && printf '\n' | pecl install imagick \
    && docker-php-ext-enable imagick \
    && apk del .build-deps \
    && rm -rf /tmp/pear

WORKDIR /app
COPY --from=vendor /app/vendor ./vendor
COPY src ./src
COPY public ./public
COPY bin ./bin

# Un empaquetado puede durar horas y mueve imágenes grandes; los defaults de
# PHP (30 s, 128 MB) lo matarían a mitad.
RUN { \
        echo 'memory_limit = 192M'; \
        echo 'max_execution_time = 0'; \
        echo 'upload_max_filesize = 64M'; \
        echo 'post_max_size = 64M'; \
        echo 'expose_php = Off'; \
    } > /usr/local/etc/php/conf.d/tomizer.ini

EXPOSE 9000
CMD ["php-fpm"]
