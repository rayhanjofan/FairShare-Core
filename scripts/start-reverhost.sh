#!/bin/sh
set -eu

PORT="${PORT:-3000}"
case "$PORT" in
    ''|*[!0-9]*)
        echo "Invalid PORT value: ${PORT}" >&2
        exit 1
        ;;
esac

if [ "$PORT" -lt 1 ] || [ "$PORT" -gt 65535 ]; then
    echo "PORT out of range: ${PORT}" >&2
    exit 1
fi

export PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-2}"
exec php -S "0.0.0.0:${PORT}" -t /var/www/html /var/www/html/router.php
