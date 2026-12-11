ARG PHP_VERSION=8.4
ARG PHP_VARIANT=apache
FROM php:${PHP_VERSION}-${PHP_VARIANT}

ARG PHP_EXTENSIONS="intl gd zip opcache bcmath exif calendar xdebug"

COPY --from=mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# Starší PHP image stojí na Debianu po EOL – apt se v tom případě přepne na archive.debian.org
RUN if ! apt-get update >/dev/null 2>&1 && [ -f /etc/apt/sources.list ]; then \
      sed -i 's|deb.debian.org|archive.debian.org|g; /security.debian.org/d; /-updates/d' /etc/apt/sources.list; \
    fi; rm -rf /var/lib/apt/lists/*

RUN install-php-extensions ${PHP_EXTENSIONS} \
 && apt-get update \
 && apt-get install -y --no-install-recommends git unzip msmtp \
 && rm -rf /var/lib/apt/lists/*

COPY php.ini /usr/local/etc/php/conf.d/zz-dev.ini
WORKDIR /var/www/html

# Apache: docroot = ., povolené .htaccess (Nette routing)
ENV APACHE_DOCUMENT_ROOT=/var/www/html
RUN a2enmod rewrite headers \
 && sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && printf '<Directory ${APACHE_DOCUMENT_ROOT}>\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/docroot.conf \
 && a2enconf docroot
