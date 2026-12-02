# Imagem de produção da API (Cloud Run, ou qualquer runtime de container).
#   docker build -t sam-api .
#   docker run -p 8080:8080 --env-file .env sam-api

# --- dependências PHP (só produção) ---
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader --no-scripts

# --- runtime ---
FROM php:8.2-apache-bookworm

RUN apt-get update \
 && apt-get install -y --no-install-recommends libcurl4-openssl-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql opcache \
 && a2enmod rewrite headers remoteip \
 && apt-get purge -y --auto-remove libcurl4-openssl-dev \
 && rm -rf /var/lib/apt/lists/*

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-sam.ini
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
RUN sed -ri 's/^Listen 80$/Listen ${PORT}/' /etc/apache2/ports.conf \
 && echo 'ServerTokens Prod\nServerSignature Off\nTraceEnable Off' > /etc/apache2/conf-enabled/zz-seguranca.conf

WORKDIR /var/www/sam
COPY --from=vendor /app/vendor ./vendor
COPY bootstrap.php routes.php composer.json ./
COPY bin ./bin
COPY database ./database
COPY public ./public
COPY src ./src
RUN mkdir -p storage/app storage/logs \
 && chown -R www-data:www-data storage \
 && chmod -R a-w bootstrap.php routes.php bin database public src vendor

# Cloud Run injeta PORT; logs vão para stderr (Cloud Logging); arquivos no Cloud Storage.
ENV PORT=8080 \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CANAL=stderr \
    STORAGE_DRIVER=gcs \
    TRUSTED_PROXY_HOPS=1

EXPOSE 8080
USER www-data
CMD ["apache2-foreground"]
