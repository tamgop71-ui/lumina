FROM php:8.2-cli

RUN docker-php-ext-install -j$(nproc) opcache

RUN { \
    echo 'opcache.enable=1'; \
    echo 'opcache.enable_cli=1'; \
    echo 'opcache.memory_consumption=32'; \
    echo 'opcache.validate_timestamps=0'; \
    echo 'max_execution_time=30'; \
    echo 'default_socket_timeout=8'; \
    echo 'memory_limit=192M'; \
} > /usr/local/etc/php/conf.d/bot-stable.ini

ENV PHP_CLI_SERVER_WORKERS=2

WORKDIR /app
COPY . /app
RUN chmod +x /app/start.sh && mkdir -p /app/data/plugins /app/data/deploy

EXPOSE 8080

CMD ["/app/start.sh"]
