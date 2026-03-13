FROM php:8.3-cli-alpine

RUN apk add --no-cache $PHPIZE_DEPS unzip \
    && pecl install pcov \
    && docker-php-ext-enable pcov \
    && apk del $PHPIZE_DEPS

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ARG UID=1000
ARG GID=1000

RUN addgroup -g ${GID} appuser \
    && adduser -u ${UID} -G appuser -D appuser \
    && mkdir -p /home/appuser/.composer \
    && chown -R appuser:appuser /home/appuser

USER appuser

WORKDIR /app
