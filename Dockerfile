FROM php:8.3-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

COPY . .

RUN useradd --system --uid 10001 app && chown -R app:app /app
USER app

EXPOSE 8080

CMD ["sh", "-c", "php bin/console migrate && php bin/console serve --port=8080"]
