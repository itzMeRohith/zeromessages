#!/usr/bin/env bash
# Isolated synthetic volumes only. This script never addresses a production host.
set -euo pipefail
image=zeromsg:caprover
volume=zeromsg-ci-storage
app_key="base64:$(openssl rand -base64 32)"
common=(-e APP_KEY="$app_key" -e APP_ENV=production -e APP_DEBUG=false -e APP_URL=http://localhost:8080
  -e DB_CONNECTION=sqlite -e RUN_MIGRATIONS=true -e REQUIRE_PERSISTENT_STORAGE=true
  -e DATABASE_INSTALLATION_ID=synthetic-ci-installation -e WHATSAPP_TEMPLATE_SYNC_ENABLED=false -e DATABASE_BACKUP_ENABLED=false)
temporary=$(mktemp -d)
cleanup() {
  docker rm -f zeromsg zeromsg-failure >/dev/null 2>&1 || true
  docker volume rm "$volume" zeromsg-ci-empty zeromsg-ci-bad >/dev/null 2>&1 || true
  rm -rf -- "$temporary"
}
trap cleanup EXIT
docker volume create "$volume"
docker volume create zeromsg-ci-empty
docker volume create zeromsg-ci-bad
wait_healthy() {
  for attempt in $(seq 1 60); do
    if curl --fail --silent http://localhost:8080/up >/dev/null; then return 0; fi
    if [ "$(docker inspect -f '{{.State.Running}}' zeromsg)" != true ]; then break; fi
    sleep 2
  done
  docker logs zeromsg
  return 1
}
start_app() {
  local mode=$1
  docker run -d --name zeromsg -p 8080:80 "${common[@]}" -e DEPLOYMENT_MODE="$mode" \
    -e ALLOW_DATABASE_INITIALIZATION="$([ "$mode" = install ] && echo true || echo false)" \
    -v "$volume":/var/www/html/storage "$image"
  wait_healthy
}
verify() {
  docker cp tests/Fixtures/persistence.php zeromsg:/tmp/persistence.php
  docker exec -u www-data zeromsg php /tmp/persistence.php "${1:-verify}"
}
expect_stopped() {
  for attempt in $(seq 1 30); do
    if [ "$(docker inspect -f '{{.State.Running}}' zeromsg-failure)" != true ]; then
      test "$(docker inspect -f '{{.State.ExitCode}}' zeromsg-failure)" != 0
      docker logs zeromsg-failure
      docker rm zeromsg-failure
      return 0
    fi
    sleep 1
  done
  docker logs zeromsg-failure
  echo 'Unsafe startup unexpectedly remained running' >&2
  return 1
}
failure() {
  docker create --name zeromsg-failure "${common[@]}" -e DEPLOYMENT_MODE=existing "$@" "$image"
  docker start zeromsg-failure
  expect_stopped
}
# Missing mounts, missing database, absent key and conflicting paths must never initialize data.
failure
failure -v zeromsg-ci-empty:/var/www/html/storage
failure -e APP_KEY= -v zeromsg-ci-empty:/var/www/html/storage
failure -e DB_DATABASE=/var/www/html/database/database.sqlite -v zeromsg-ci-empty:/var/www/html/storage
for content in empty corrupt; do
  docker run --rm -v zeromsg-ci-bad:/var/www/html/storage --entrypoint sh "$image" -c \
    "mkdir -p storage/app; printf '%s' '$([ "$content" = corrupt ] && echo not-a-database || true)' > storage/app/database.sqlite"
  failure -v zeromsg-ci-bad:/var/www/html/storage
done
start_app install
verify create
docker exec zeromsg sh -c 'ps aux | grep "[a]rtisan queue:work"; ps aux | grep "[a]rtisan schedule:work"'
docker exec zeromsg test -s public/build/manifest.json
backup_file=$(docker exec -u www-data zeromsg php artisan zeromsg:backup | tail -n 1 | jq -r .file)
docker stop zeromsg
docker rm zeromsg
start_app existing
verify
docker restart zeromsg
wait_healthy
verify
for replacement in 1 2; do
  docker stop zeromsg
  docker rm zeromsg
  start_app existing
  verify
done
docker stop zeromsg
docker rm zeromsg
failure -e DATABASE_INSTALLATION_ID=wrong-installation -v "$volume":/var/www/html/storage
failure -v "$volume":/var/www/html/storage:ro
# Validate permissions as the application user without root's startup repair.
docker run --rm --entrypoint sh -v "$volume":/var/www/html/storage "$image" -c 'chown root:root storage/app; chmod 500 storage/app'
if docker run --rm --user 33:33 --entrypoint php "${common[@]}" -v "$volume":/var/www/html/storage "$image" artisan zeromsg:deployment check; then
  echo 'Read-only database directory unexpectedly passed' >&2
  exit 1
fi
docker run --rm --entrypoint sh -v "$volume":/var/www/html/storage "$image" -c 'chown 33:33 storage/app; chmod 700 storage/app'
# Force a reviewed forward migration failure and a pre-migration backup failure.
cat > "$temporary/9999_01_01_000000_ci_failure.php" <<'PHP'
<?php
return new class extends Illuminate\Database\Migrations\Migration {
    public function up(): void { throw new RuntimeException('Synthetic migration failure'); }
    public function down(): void {}
};
PHP
python3 - "$temporary" <<'PY'
import pathlib,json,hashlib,sys
root=pathlib.Path(sys.argv[1])
manifest=json.loads(pathlib.Path('database/reviewed-migrations.json').read_text())
p=root/'9999_01_01_000000_ci_failure.php'
manifest[p.stem]=hashlib.sha256(p.read_bytes()).hexdigest()
(root/'reviewed-migrations.json').write_text(json.dumps(manifest))
PY
for scenario in migration backup; do
  options=()
  if [ "$scenario" = backup ]; then options=(-e DATABASE_BACKUP_PATH=/var/www/html/storage/app/database.sqlite/blocked); fi
  docker create --name zeromsg-failure "${common[@]}" -e DEPLOYMENT_MODE=existing "${options[@]}" -v "$volume":/var/www/html/storage "$image"
  docker cp "$temporary/9999_01_01_000000_ci_failure.php" zeromsg-failure:/var/www/html/database/migrations/
  docker cp "$temporary/reviewed-migrations.json" zeromsg-failure:/var/www/html/database/reviewed-migrations.json
  docker start zeromsg-failure
  expect_stopped
done
# Restore is explicit, offline, identity checked and uses an administrator-selected snapshot.
docker run --rm --user 33:33 --entrypoint php "${common[@]}" -v "$volume":/var/www/html/storage "$image" \
  database/restore.php --backup="$backup_file" --storage=/var/www/html/storage \
  --installation-id=synthetic-ci-installation --confirm-replace=synthetic-ci-installation --writers-stopped
start_app existing
verify
docker exec -u www-data zeromsg php artisan zeromsg:deployment diagnose

