#!/bin/sh
# Prepares Laravel for this container's settings, then runs the container's command
# (Apache for the API, queue:work for the worker, schedule:work for the scheduler).
set -e
cd /var/www/html

if [ -z "$APP_KEY" ]; then
  echo "APP_KEY is not set. Put one in infrastructure/.env (see infrastructure/README.md)." >&2
  exit 1
fi

# Settings come from the container's environment; cache them, and the routes, for speed.
php artisan config:cache
php artisan route:cache
php artisan event:cache

# Only the API container sets RUN_MIGRATIONS; the worker and scheduler start after it is healthy.
if [ "${RUN_MIGRATIONS:-0}" = "1" ]; then
  php artisan migrate --force
  # Keeps the skills table in step with ai-service/data/skills.json. Safe to re-run.
  php artisan db:seed --class=SkillSeeder --force
fi

exec "$@"
