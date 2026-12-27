#!/bin/sh
set -eu

MODE="${FRANKENPHP_MODE:-classic}"

case "$MODE" in
    worker)
        CADDYFILE="/app/docker/frankenphp/Caddyfile.worker"
        ;;
    classic)
        CADDYFILE="/app/docker/frankenphp/Caddyfile.classic"
        ;;
    *)
        echo "ERROR: Invalid FRANKENPHP_MODE='${MODE}'. Expected 'classic' or 'worker'." >&2
        exit 1
        ;;
esac

mkdir -p /app/storage/logs /app/storage/app /app/storage/cache /app/storage/framework/cache

# Use exec so PID 1 is FrankenPHP and receives SIGTERM/SIGINT directly for graceful shutdown
exec frankenphp run --config "$CADDYFILE" --adapter caddyfile
