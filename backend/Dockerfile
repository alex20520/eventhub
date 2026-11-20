FROM php:8.5-cli
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev libicu-dev unzip git \
    && docker-php-ext-install pdo_pgsql intl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
ENV COMPOSER_ALLOW_SUPERUSER=1
CMD ["php", "-S", "0.0.0.0:8000", "-t", "public"]
