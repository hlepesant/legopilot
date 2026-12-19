FROM php:8.4-cli

# pdo_pgsql for PostgreSQL, intl for Symfony/API Platform string handling,
# amqp to publish messages to RabbitMQ.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libpq-dev librabbitmq-dev libzip-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql intl opcache zip \
    && pecl install amqp \
    && docker-php-ext-enable amqp \
    && rm -rf /var/lib/apt/lists/*

# RUN curl -s -L -o lego_v5.9.0_linux_amd64.tar.gz https://github.com/go-acme/lego/releases/download/v5.9.0/lego_v5.9.0_linux_amd64.tar.gz \
#     &&  tar xvfz lego_v5.9.0_linux_amd64.tar.gz -C /usr/local/bin/ lego

# Composer is available in the container for maintenance commands
# (composer install, composer require, ...).
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

EXPOSE 8000

# Development server; the front controller handles every route.
CMD ["php", "-S", "0.0.0.0:8000", "-t", "public", "public/index.php"]
