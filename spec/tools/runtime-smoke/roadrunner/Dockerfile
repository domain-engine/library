ARG RR_IMAGE=ghcr.io/roadrunner-server/roadrunner:2024.3
FROM ${RR_IMAGE} AS roadrunner
FROM composer:2 AS composer
FROM php:8.3-cli
COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends unzip && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install sockets
WORKDIR /roadrunner
RUN composer require --no-interaction --no-progress spiral/roadrunner-http:^3.5 nyholm/psr7:^1.8
CMD ["rr", "serve", "-c", "/smoke/roadrunner/.rr.yaml", "-w", "/smoke/roadrunner"]
