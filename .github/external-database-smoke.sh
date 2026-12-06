#!/usr/bin/env bash
set -euo pipefail
app_key="base64:$(openssl rand -base64 32)"
for driver in mysql pgsql; do
  port=3306
  [ "$driver" != pgsql ] || port=5432
  volume="zeromsg-ci-$driver"
  docker volume create "$volume"
  cleanup() { docker rm -f zeromsg-external >/dev/null 2>&1 || true; }
  trap cleanup EXIT
  for mode in install existing; do
    docker run -d --name zeromsg-external -p 8081:80 --add-host host.docker.internal:host-gateway \
      -e APP_KEY="$app_key" -e APP_ENV=production -e APP_DEBUG=false -e APP_URL=http://localhost:8081 \
      -e DB_CONNECTION="$driver" -e DB_HOST=host.docker.internal -e DB_PORT="$port" \
      -e DB_DATABASE=zeromsg_ci -e DB_USERNAME=synthetic -e DB_PASSWORD=synthetic-password \
      -e DEPLOYMENT_MODE="$mode" -e ALLOW_DATABASE_INITIALIZATION="$([ "$mode" = install ] && echo true || echo false)" \
      -e REQUIRE_PERSISTENT_STORAGE=true -e DATABASE_INSTALLATION_ID="synthetic-external-$driver" \
      -e RUN_MIGRATIONS=true -e WHATSAPP_TEMPLATE_SYNC_ENABLED=false -e DATABASE_BACKUP_ENABLED=false \
      -v "$volume":/var/www/html/storage zeromsg:caprover
    healthy=false
    for attempt in $(seq 1 60); do
      if curl --fail --silent http://localhost:8081/up >/dev/null; then healthy=true; break; fi
      if [ "$(docker inspect -f '{{.State.Running}}' zeromsg-external)" != true ]; then break; fi
      sleep 2
    done
    if [ "$healthy" != true ]; then docker logs zeromsg-external; exit 1; fi
    docker exec zeromsg-external test ! -e storage/app/database.sqlite
    docker exec -u www-data zeromsg-external php artisan zeromsg:deployment diagnose
    docker stop zeromsg-external
    docker rm zeromsg-external
  done
  docker volume rm "$volume"
done
