# ActivityPub bot — Alpine + Apache + PHP 8.4 + SQLite
#
# Build:
#   docker build -t mastodon-bot .
#
# Run (DOMAIN_NAME is the public hostname the instance federates under):
#   docker run -d --name mastodon-bot -p 8080:80 \
#     -e DOMAIN_NAME=bots.example.com \
#     -v mastodon-bot-data:/var/www/html/data \
#     -v mastodon-bot-uploads:/var/www/html/uploads \
#     mastodon-bot
#
# The domain must match the hostname remote servers reach, because it is baked
# into actor URIs, activity ids, and HTTP signature key ids.

FROM alpine:3.21

ARG PHP=php84

# Apache, PHP 8.4 and only the extensions the application actually uses:
#   pdo_sqlite  — the database
#   openssl     — RSA keypairs and HTTP signature signing/verification
#   curl        — federation delivery, actor fetching, WebFinger
#   mbstring    — multibyte-safe content truncation
#   fileinfo    — MIME sniffing for uploads (finfo)
#   session     — admin authentication
#   opcache     — bytecode cache
RUN apk add --no-cache \
        apache2 \
        apache2-utils \
        sqlite \
        sqlite-libs \
        tzdata \
        ca-certificates \
        ${PHP} \
        ${PHP}-apache2 \
        ${PHP}-pdo \
        ${PHP}-pdo_sqlite \
        ${PHP}-sqlite3 \
        ${PHP}-openssl \
        ${PHP}-curl \
        ${PHP}-mbstring \
        ${PHP}-fileinfo \
        ${PHP}-session \
        ${PHP}-json \
        ${PHP}-opcache \
        ${PHP}-ctype \
        ${PHP}-dom \
        ${PHP}-simplexml \
    && ln -sf /usr/bin/php84 /usr/bin/php

# Apache configuration: mod_rewrite plus AllowOverride so the shipped .htaccess
# files (routing and the lib/ data/ denials) are honoured.
COPY docker/apache-vhost.conf /etc/apache2/conf.d/mastodon-bot.conf
COPY docker/php-overrides.ini /etc/php84/conf.d/99-mastodon-bot.ini
COPY docker/entrypoint.sh     /usr/local/bin/entrypoint.sh

RUN set -eux; \
    # Enable the modules the app needs and drop Alpine's default vhost.
    sed -i \
        -e 's|^#\(LoadModule rewrite_module\)|\1|' \
        -e 's|^#\(LoadModule headers_module\)|\1|' \
        -e 's|^#\(LoadModule expires_module\)|\1|' \
        -e 's|^\(LoadModule mpm_prefork_module\)|\1|' \
        /etc/apache2/httpd.conf; \
    # Alpine ships a <Directory /var/www/localhost/htdocs> block and its own
    # DocumentRoot; our vhost supersedes both.
    sed -i -e 's|^DocumentRoot|#DocumentRoot|' /etc/apache2/httpd.conf; \
    # Never advertise the server version.
    printf 'ServerTokens Prod\nServerSignature Off\nTraceEnable Off\n' \
        >> /etc/apache2/httpd.conf; \
    chmod +x /usr/local/bin/entrypoint.sh; \
    rm -f /etc/apache2/conf.d/default.conf /etc/apache2/conf.d/userdir.conf; \
    mkdir -p /run/apache2

WORKDIR /var/www/html

# Application code. Development-only paths are excluded via .dockerignore.
COPY --chown=apache:apache . /var/www/html

# data/ and uploads/ are written at runtime; everything else stays read-only to
# the web user. Both are declared as volumes so they survive image rebuilds.
RUN set -eux; \
    mkdir -p data uploads/media uploads/avatars uploads/headers; \
    chown -R apache:apache data uploads; \
    chmod -R 750 data; \
    chmod -R 755 uploads

VOLUME ["/var/www/html/data", "/var/www/html/uploads"]

EXPOSE 80

# DOMAIN_NAME is the only setting required for a working instance.
ENV DOMAIN_NAME="" \
    DISPLAY_TIMEZONE="UTC" \
    PHP_MEMORY_LIMIT="128M" \
    PHP_UPLOAD_MAX_FILESIZE="40M" \
    QUEUE_INTERVAL="5"

# /health fails when the database is unavailable or deliveries have stalled.
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD wget -qO- http://127.0.0.1/health >/dev/null 2>&1 || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["httpd", "-D", "FOREGROUND"]
