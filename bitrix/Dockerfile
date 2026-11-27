FROM php:8.4-apache
RUN apt-get update && apt-get install -y --no-install-recommends libicu-dev libonig-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev curl \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j4 mysqli mbstring intl zip gd \
    && rm -rf /var/lib/apt/lists/*
RUN a2enmod rewrite \
    && printf '<Directory /var/www/html>\nAllowOverride All\nRequire all granted\n</Directory>\n' > /etc/apache2/conf-available/eventhub.conf \
    && a2enconf eventhub \
    && printf 'short_open_tag=On\nmemory_limit=512M\nmax_execution_time=300\nmax_input_vars=5000\ndate.timezone=Europe/Moscow\nopcache.revalidate_freq=0\ndisplay_errors=Off\n' > /usr/local/etc/php/conf.d/bitrix.ini
