#!/bin/sh
set -eu

mkdir -p /app/storage/logs /app/storage/app /app/storage/cache /app/storage/framework/cache

# Use exec so PID 1 is FrankenPHP and receives SIGTERM/SIGINT directly for graceful shutdown
exec frankenphp run --config /app/docker/frankenphp/Caddyfile --adapter caddyfile
