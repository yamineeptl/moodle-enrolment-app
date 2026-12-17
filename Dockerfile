FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libicu-dev \
    && docker-php-ext-install pdo_pgsql intl \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

EXPOSE 8080

CMD ["php", "-d", "upload_max_filesize=256M", "-d", "post_max_size=256M", "-d", "memory_limit=128M", "-S", "0.0.0.0:8080", "-t", "public", "public/index.php"]