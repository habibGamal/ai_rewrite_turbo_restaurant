# One small PHP image shared by the POS, the website, their queue workers and the installer.
FROM php:8.4-cli-alpine

# Optional: a proxy that re-signs TLS can drop its CA as docker/php/certs/*.crt (git-ignored).
COPY certs/ /usr/local/share/ca-certificates/
RUN cat /usr/local/share/ca-certificates/*.crt >> /etc/ssl/certs/ca-certificates.crt 2>/dev/null || true

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql mysqli bcmath gd intl zip exif pcntl sockets opcache \
    && apk add --no-cache bash git unzip mariadb-client tzdata \
    && cp /usr/share/zoneinfo/Africa/Cairo /etc/localtime && echo "Africa/Cairo" > /etc/timezone \
    && printf "memory_limit=1G\nupload_max_filesize=32M\npost_max_size=32M\ndate.timezone=Africa/Cairo\n" > /usr/local/etc/php/conf.d/e2e.ini

# ext-calendar is required by khaled.alshamaa/ar-php (POS Arabic text helpers).
RUN install-php-extensions calendar

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
# The apps are bind-mounted from the host, and on Docker Desktop (Windows/macOS) every file
# read crosses into the host, which is slow. `artisan serve` is PHP CLI, so turn opcache on for
# CLI and keep compiled files and resolved paths cached; otherwise each request reads all of
# vendor/ again and takes minutes. Files are never re-checked: after changing PHP code, run
# `e2e/stack.sh restart`.
RUN printf "opcache.enable_cli=1\nopcache.memory_consumption=512\nopcache.interned_strings_buffer=32\nopcache.max_accelerated_files=100000\nopcache.validate_timestamps=0\nrealpath_cache_size=16M\nrealpath_cache_ttl=600\n" > /usr/local/etc/php/conf.d/e2e-opcache.ini

COPY entrypoint.sh /usr/local/bin/e2e-entrypoint
RUN chmod +x /usr/local/bin/e2e-entrypoint

ENTRYPOINT ["e2e-entrypoint"]
