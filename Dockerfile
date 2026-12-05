FROM php:8.3-apache

# Dependências do sistema e extensões PHP para PostgreSQL e mbstring
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libpq-dev \
        libonig-dev \
    && docker-php-ext-install -j"$(nproc)" pdo pdo_pgsql pgsql mbstring \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

# Configura o Apache para servir a pasta login/ como raiz
ENV APACHE_DOCUMENT_ROOT=/var/www/html/login
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

# Ajustes de PHP (fuso horário e limites de upload)
RUN { \
        echo "date.timezone = America/Sao_Paulo"; \
        echo "upload_max_filesize = 20M"; \
        echo "post_max_size = 25M"; \
        echo "memory_limit = 256M"; \
    } > /usr/local/etc/php/conf.d/custom.ini

WORKDIR /var/www/html

COPY login/ /var/www/html/login/

# Garante permissão de escrita para uploads
RUN mkdir -p /var/www/html/login/uploads \
    && chown -R www-data:www-data /var/www/html/login/uploads

EXPOSE 80
