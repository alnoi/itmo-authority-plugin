FROM php:7.4.24-apache

RUN apt-get update && apt-get install -y \
    libicu-dev \
    libzip-dev \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libxml2-dev \
    libonig-dev \
    unzip \
    git \
    wget \
    default-mysql-client \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install \
        intl \
        mysqli \
        pdo_mysql \
        mbstring \
        xml \
        gd \
        zip \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

RUN { \
    echo 'display_errors = Off'; \
    echo 'log_errors = On'; \
    echo 'error_reporting = E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED & ~E_STRICT'; \
} > /usr/local/etc/php/conf.d/mediawiki-legacy.ini

WORKDIR /tmp

RUN wget https://releases.wikimedia.org/mediawiki/1.30/mediawiki-1.30.0.tar.gz \
    && tar -xzf mediawiki-1.30.0.tar.gz \
    && rm -rf /var/www/html/* \
    && cp -R mediawiki-1.30.0/* /var/www/html/ \
    && chown -R www-data:www-data /var/www/html \
    && rm -rf /tmp/mediawiki-1.30.0 /tmp/mediawiki-1.30.0.tar.gz

RUN sed -i '297s/continue;/break;/' /var/www/html/includes/json/FormatJson.php \
    && sed -i '771s/continue;/break;/' /var/www/html/languages/LanguageConverter.php

WORKDIR /var/www/html