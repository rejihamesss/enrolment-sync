FROM php:8.4-cli

# pdo_pgsql is not in the stock php:8.4-cli image and the project needs it.
# libpq-dev provides pg_config/libpq-fe.h required to build the extension.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*
