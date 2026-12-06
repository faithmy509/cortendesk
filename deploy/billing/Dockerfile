FROM php:8.3-cli-alpine

RUN apk add --no-cache ca-certificates curl

WORKDIR /app
COPY config.php /app/config.php
COPY src /app/src
COPY public /app/public
RUN mkdir -p /app/data && chmod 777 /app/data

EXPOSE 8080
CMD ["php", "-S", "0.0.0.0:8080", "-t", "/app/public", "/app/public/index.php"]
