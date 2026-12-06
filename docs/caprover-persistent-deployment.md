# ZeroMsg: persistent CapRover deployment and recovery

## Architecture and root cause

The current deployment uses a single DigitalOcean node, one Swarm service named `whatappcrm`, PHP/Apache, Supervisor queue workers and `schedule:work`. SQLite and all application files must live in the bind-mounted `/var/www/html/storage`, backed by `/srv/zeromsg/storage` on the host. The database is `/srv/zeromsg/storage/app/database.sqlite` on the host and `/var/www/html/storage/app/database.sqlite` in the container. Do not add a `srv-captain--` prefix to this installation's service name.

The former entrypoint used `touch` on a missing database, then optionally migrated it. `touch` does not truncate an existing file, but a missing or incorrect mount therefore became a healthy-looking empty installation. The Laravel SQLite fallback also used a different location. No repository configuration can guarantee the host mount exists, and the running image may differ from this checkout. Inspect the actual service and deployed image before making changes.

A changed APP_KEY is another apparent data-loss cause: existing ciphertext becomes unreadable. Former developer Composer setup scripts could regenerate it. Developer install/demo scripts now refuse production; demo seeding also refuses production. No forward migration in the reviewed manifest deletes application rows. Migration `down()` methods can drop tables; they are not a production recovery mechanism.

The new entrypoint clears image-local configuration/readiness, verifies the mount, safely prepares runtime directories, and runs validation, consistent backups, reviewed forward migrations and readiness as `www-data` before starting Supervisor. Failures stop startup. Nothing restores backups automatically. Existing data is never initialized or seeded on restart.

## Required persistent storage and Swarm override

**Stop all writers and populate/restore the host storage directory before saving a new CapRover mount configuration.** Saving app settings can redeploy immediately. Keep instance count **1**. Do not run another application container, scheduler or worker against this SQLite database during an update. Pin this persistent application to its current node in CapRover.

In CapRover App Configs, keep this Service Update Override across all deployments:

```yaml
TaskTemplate:
  ContainerSpec:
    Mounts:
      - Type: bind
        Source: /srv/zeromsg/storage
        Target: /var/www/html/storage
        ReadOnly: false

UpdateConfig:
  Parallelism: 1
  Order: stop-first

RollbackConfig:
  Parallelism: 1
  Order: stop-first
```

This replaces the override's mount list: retain any independently required mounts explicitly. A named Docker volume mounted at the same target is also supported, but the production instructions here use the specified bind mount. Linux `/proc/self/mountinfo` must identify a writable real filesystem mount exactly at `storage`; the database cannot be hidden beneath another unexpected submount or symlink. A directory on the container overlay filesystem is insufficient. Read-only and memory filesystem mounts are rejected. Do not put SQLite on a network filesystem.

Inspect without changing production:

```sh
docker service inspect whatappcrm --format '{{json .Spec.TaskTemplate.ContainerSpec.Mounts}}'
docker service inspect whatappcrm --format '{{json .Spec.UpdateConfig}}'
docker service ps whatappcrm
```

Do not dump the service environment: it contains secrets.

## Environment and the permanent key

Use `.env.caprover.example` as the configuration reference. Set secrets in CapRover, not in Git or the image. Preserve the ORIGINAL APP_KEY from the installation's secured configuration. Do not run `key:generate`, `composer run setup`, `composer run zeromsg:install` or demo seeding on production upgrades.

Important settings:

```env
APP_ENV=production
APP_DEBUG=false
DB_CONNECTION=sqlite
DB_DATABASE=/var/www/html/storage/app/database.sqlite
DEPLOYMENT_MODE=existing
ALLOW_DATABASE_INITIALIZATION=false
REQUIRE_PERSISTENT_STORAGE=true
DATABASE_INSTALLATION_ID=your-non-secret-installation-id
RUN_MIGRATIONS=true
DATABASE_BACKUP_ENABLED=true
DATABASE_BACKUP_BEFORE_MIGRATION=true
DATABASE_BACKUP_PATH=/var/www/html/storage/backups
DATABASE_BACKUP_RETENTION_DAYS=30
FILESYSTEM_DISK=local
SESSION_DRIVER=database
QUEUE_CONNECTION=database
CACHE_STORE=database
LOG_CHANNEL=stderr
LOG_LEVEL=info
```

Unset `DB_URL` for SQLite. Production uses the canonical storage database path even when DB_DATABASE is omitted; explicit conflicting paths are rejected. Web, Artisan, workers and scheduler load the same configuration. Local development retains `database/database.sqlite`; automated tests retain `:memory:`. Configuration caches are removed before deployment validation and rebuilt only after success.

For offline administrative helpers, keep a root-only `chmod 600` environment file outside the repository, for example `/root/zeromsg.production.env`, containing the same production settings and original key. Pass it using Docker `--env-file`; do not put keys in CLI arguments, logs or shell history. Diagnostic `key_verified=true` means the configured key matches the stored installation HMAC; the key and HMAC are not printed. Adoption also checks whether existing encrypted Meta credentials decrypt with that key.

## Safe initial rollout for the existing production database

1. Preserve the current image identifier, CapRover settings, original APP_KEY, full storage and existing backups independently. Inspect the actual service; do not assume it matches this repository.
2. Arrange a maintenance window. Run `docker service scale whatappcrm=0` and wait until all tasks stop. Stop any independent workers or administrative writers. A maintenance HTTP page alone does not stop queue/scheduler writes.
3. Inspect the specified existing backup candidates, without altering them:
   - `/root/zeromsg-backup-20261206-063511/current/storage/app/database.sqlite`
   - `/root/zeromsg-backup-20261206-063511/previous/storage/app/database.sqlite`
   These are recovery candidates, not defaults in application code. Compare integrity, migration history, table counts, timestamps and known installation history; a valid database alone does not prove it is the desired backup. Retain any WAL/journal files supplied with a raw backup. Do not combine databases or automatically choose the newest filename.
4. Restore the administrator-selected **entire storage tree**, including private/public uploads, into `/srv/zeromsg/storage` while the service remains stopped. Never copy an actively written SQLite main file by itself. If `/srv/zeromsg/storage/app/database.sqlite` already exists, preserve it and its sidecars separately before any explicit replacement. Do not merge unrelated installation storage trees.
5. Verify the staged database header and `PRAGMA quick_check`, expected schema, migration history and representative counts using an offline SQLite tool or the guarded adoption helper. Restore original ownership to UID/GID 33 and restrict the database to `0600`; directories must be traversable and writable by that user. Never use `chmod 777`.
6. Build/push the new image. With the service still stopped, run the explicit adoption below. It takes a verified pre-adoption SQLite snapshot, validates schema and existing ciphertext, and binds the storage marker and database row to a chosen installation ID and key.
7. Set DATABASE_INSTALLATION_ID to the adopted ID, keep existing mode, install the persistent override, and deploy the new image with one instance and stop-first updates. Saving settings may start the configured instance: ensure storage and adoption are complete first.
8. Confirm `/up` becomes healthy; run diagnostics in the new task as `www-data`, verify expected counts and that Meta credentials are readable, then validate the application UI. Do not send WhatsApp messages as a deployment test.

## Explicit adoption of a legacy/restored database

Normal existing mode rejects a database without an identity marker. Adoption is a CLI-only administrator operation and does not replace an existing database. Stop all writers first. Use the newly built image tag in place of `ZEROMSG_IMAGE`:

```sh
docker run --rm --user 33:33 --entrypoint php \
  --env-file /root/zeromsg.production.env \
  -v /srv/zeromsg/storage:/var/www/html/storage \
  ZEROMSG_IMAGE artisan zeromsg:deployment adopt \
  --installation-id=YOUR_INSTALLATION_ID --confirm-adoption --no-interaction
```

Create the storage/app directory and correct ownership before invoking the helper. The installation ID must have 8-100 letters, digits, underscores or hyphens. Set DATABASE_INSTALLATION_ID in the helper environment to the same value or leave it unset for this initial adoption. Keep `.zeromsg-installation.json` with the full storage backup. Identity is also stored inside `zeromsg_installation` in the database; copying a marker onto an unrelated database does not make it valid. A different existing identity/key is rejected rather than silently adopted. A failed marker publication can be retried only with the same ID and key.

Legacy pre-adoption snapshots are separately named `legacy-before-adoption-*`, with checksum metadata. They are never pruned automatically and do not have the new identity contract. Restore these only through the explicitly approved legacy procedure above, retaining the original key. Do not relabel arbitrary legacy files as new-format backups.

## First-time installation

Only for a genuinely new installation with an empty, mounted persistent storage directory:

```env
DEPLOYMENT_MODE=install
ALLOW_DATABASE_INITIALIZATION=true
REQUIRE_PERSISTENT_STORAGE=true
RUN_MIGRATIONS=true
```

Create a permanent APP_KEY once through a secure administrator process and save it separately before starting. Choose a non-secret DATABASE_INSTALLATION_ID (or capture the generated UUID from diagnostics). The installer creates the database exclusively, runs reviewed migrations, validates it, and publishes identity/readiness. It never overwrites an existing file, including a zero-byte database.

**After successful installation, immediately set DEPLOYMENT_MODE=existing and ALLOW_DATABASE_INITIALIZATION=false, then redeploy.** Leaving install mode enabled causes the next restart to stop safely instead of reinitializing. An interrupted first installation may leave an incomplete database: inspect and preserve it; initialization never silently resumes or deletes it. A deliberate administrator cleanup of a proven unused first-install attempt is required before retrying, or repair it offline and explicitly adopt it.

## Safe source-code updates and forward migrations

Keep the host mount, key and installation ID unchanged. Set instance count 1 and stop-first ordering before upload. The image excludes .env files, SQLite files/sidecars, storage contents, backup archives, private keys, auth files and cached configuration. Runtime does not copy an image database over storage.

`database/reviewed-migrations.json` records SHA-256 of each reviewed migration, with CRLF normalized to LF. Every future pending migration needs review for data preservation, locking, disk usage and rollback compatibility before adding its hash to the manifest. Do not rewrite previously applied migrations. Generate an updated hash after review with:

```sh
php -r '$p=$argv[1]; echo hash("sha256", str_replace("\r\n", "\n", file_get_contents($p))), PHP_EOL;' database/migrations/REVIEWED_FILE.php
```

Before any existing-install pending migrations, startup verifies the database and identity, creates a consistent snapshot, verifies its integrity/checksum, then runs only:

```sh
php artisan migrate --force --no-interaction
```

Backup or migration failure stops startup without starting Apache, workers or scheduler. No automatic rollback is attempted: successfully committed earlier forward migrations may remain. Keep the snapshot and active database for investigation. Disabling DATABASE_BACKUP_BEFORE_MIGRATION while migrations are pending stops startup; it does not permit an unprotected migration. RUN_MIGRATIONS=false is supported only when the schema is already current. Do not use fresh/refresh/reset/wipe, rollback or unconditional seeding in production.

For manual migration work, use the same maintenance window, review gate, backup and original key. Direct administrative Artisan migration commands do not run the entrypoint's orchestration automatically. The safe normal production path is the guarded entrypoint; do not bypass it for routine deployments.

## Diagnostics, integrity and readiness

Inside the current application task (use its actual container ID):

```sh
docker exec -u www-data CONTAINER_ID php artisan zeromsg:deployment diagnose
docker exec -u www-data CONTAINER_ID php artisan zeromsg:deployment check
docker exec -u www-data CONTAINER_ID php artisan schedule:list
```

Checks cover writable mount, canonical path, application-user permissions, SQLite header/version, quick_check, expected tables/critical columns, baseline Laravel migration history, storage/database identity and APP_KEY binding. Valid empty application tables are allowed. Diagnose reports driver/path, mount status, file size, integrity, migration status, installation ID and counts; no row values or credentials.

Public `/up` checks startup readiness, persistent mount, identity, schema, pending migrations and connectivity. It does not repeat quick_check on every request and returns no internal database details. Startup performs the integrity check. Docker HEALTHCHECK still uses `/up`; an unvalidated deployment never starts the service processes. Readiness is container-local, never inherited from the persistent volume.

## Backups and retention

```sh
docker exec -u www-data CONTAINER_ID php artisan zeromsg:backup
```

SQLite VACUUM INTO creates a consistent snapshot even when WAL contains committed changes. Each backup is verified, flushed, restricted to `0600`, atomically renamed from a partial filename, then accompanied by JSON size/time/checksum/installation metadata. Retention runs only after a new verified backup is published, preserves that newest known-good snapshot, and only prunes matching installation backups older than the configured age whose checksum still matches. A nonpositive retention setting disables pruning. Incomplete/orphaned files and legacy backups require administrator review and are not automatically pruned.

The default directory is persistent `storage/backups`; configurable backup paths must remain canonical beneath the verified storage mount. Keep database backups together with their `.json` metadata. The SQLite database lock uses flock in persistent storage and is independent of database cache availability. Backups, adoption and restore cannot overlap. Do not delete the lock file to bypass an active operation.

Automatic backups run daily at 02:00 in the configured Laravel application timezone when DATABASE_BACKUP_ENABLED=true and SQLite is selected. Supervisor already runs schedule:work. The scheduled task prevents overlap and writes restricted output to `storage/logs/database-backups.log`; failures also produce a sanitized error on the configured log channel. Monitor both. Keep enough free disk space for a snapshot plus recovery copy. A database backup does not include uploaded files: also back up the complete storage tree and original configuration securely.

## Off-server backup and optional encryption

A backup on this host protects against container replacement, not disk/server failure. Copy only published SQLite snapshots together with their metadata and full persistent-file backups to another host or object storage using your existing SSH/rsync/rclone infrastructure. No new runtime dependency is introduced. Keep the original APP_KEY separately in your existing secret manager. Never put it beside an unencrypted public backup.

If GnuPG is already available on the administration/backup host, optionally encrypt an archive of a selected snapshot and metadata using a dedicated backup recipient public key before off-server transfer:

```sh
tar -C /srv/zeromsg/storage/backups -cf - SELECTED.sqlite SELECTED.sqlite.json \
  | gpg --encrypt --recipient BACKUP_RECIPIENT_FINGERPRINT --output /secure-export/zeromsg-selected.tar.gpg
```

Verify decryption in an isolated recovery drill, retain original checksum metadata, and restrict exports to the backup operator. SSH transport encryption alone does not encrypt backups at rest. Do not configure untrusted shell hooks containing secrets in application settings.

## Offline restoration of a new-format backup

Restore is intentionally not a web endpoint or normal startup command. Select an exact backup; never use an unchecked wildcard or automatic latest-backup selection. A standard restore must belong to the same installation and original key. For legacy backups use the adoption procedure above.

1. Record current image/configuration and snapshot identifiers. Take an additional verified backup if the current database is readable.
2. Scale `whatappcrm` to zero and wait for all tasks, queue workers, schedulers and independent writers to stop. The restore tool cannot prove remote writers have stopped; `--writers-stopped` is an explicit administrator attestation, not a service-stop operation.
3. Securely stage the selected snapshot and its metadata in storage/backups, owned by UID/GID 33. Do not edit the installation marker or change APP_KEY.
4. Run the helper, which boots only Composer autoloading and works even if the active database is missing or corrupt:

```sh
docker run --rm --user 33:33 --entrypoint php \
  --env-file /root/zeromsg.production.env \
  -v /srv/zeromsg/storage:/var/www/html/storage \
  ZEROMSG_IMAGE database/restore.php \
  --backup=/var/www/html/storage/backups/EXPLICIT_BACKUP.sqlite \
  --storage=/var/www/html/storage \
  --installation-id=YOUR_INSTALLATION_ID \
  --confirm-replace=YOUR_INSTALLATION_ID --writers-stopped
```

The helper requires checksummed metadata, full schema/integrity and matching database/storage/key identity. It snapshots into a temporary file beside the target, verifies and flushes it, preserves the current main database and any WAL/SHM/journal files in a restricted `storage/recovery-*` directory, removes the old sidecars from the target, and atomically replaces the main file. It preserves existing file owner/group, uses `0600`, and verifies the replacement. Full storage/files must be restored separately to the corresponding backup point if needed. It never merges databases.

5. Keep the service stopped if anything fails. Inspect the returned recovery directory. Do not delete it or its sidecars. If failure occurs during sidecar preservation, collect sidecars from both the original path and recovery directory before recovery.
6. Run offline diagnostics, then restart exactly one existing-mode task with the corresponding compatible image and original key. Verify counts, uploads and readiness before restoring traffic.

## Emergency rollback

A Swarm image rollback changes code, not database state. Do not roll back code across incompatible committed schema changes. Prefer a reviewed forward fix. If a data restore is necessary, use a selected pre-migration snapshot with the compatible image and full storage backup, following the offline procedure.

To undo an offline restore using its preserved raw current database, stop all writers again. Preserve the newly restored database and sidecars separately first. In a recovery working directory, place `database.sqlite` and any matching `database.sqlite-wal`, `database.sqlite-shm`, `database.sqlite-journal` from the SAME recovery set together. Use SQLite to open/recover/check that set, create a consistent VACUUM INTO snapshot, verify its original installation identity and counts, then restore it through the new-format procedure with freshly calculated metadata. Do not copy a WAL onto an unrelated main file and do not remove a journal to force a database to open. Escalate corruption to manual recovery rather than guessing. Preserve all originals.

## Troubleshooting

- **Missing/unexpected mount:** inspect Swarm Mounts and CapRover override; an existing directory is not evidence of persistence. Populate and verify the correct host source before saving a fix. Never toggle install mode to suppress this error.
- **Missing/zero-byte database:** preserve storage and inspect the selected host mount and backups. Restore explicitly offline. Existing mode will not create a replacement.
- **Corrupt/header/schema error:** preserve the main file and sidecars, compare against verified snapshots, then recover offline. Empty user/contact tables alone do not constitute corruption.
- **Identity/key mismatch:** locate original configuration and intended storage; compare the non-secret ID. Do not replace the marker or rotate keys to make checks pass.
- **Permissions:** verify UID/GID 33, traversal/write permissions on storage/app, database and SQLite sidecars, and available space. A read-only mount cannot be fixed with chmod.
- **Migration review/duplicates:** review the indicated forward migration or resolve duplicates with explicit reference-preserving administration; no records are deleted automatically.
- **Failed backup:** check space, canonical backup path, permissions and concurrent database operations. A failed backup must block schema changes.
- **Installation interrupted:** existing database files are never overwritten. Preserve and inspect the partial installation before any explicitly approved cleanup/recovery.

## Container replacement and failure tests

`.github/workflows/caprover.yml` builds the image and runs `.github/persistence-smoke.sh` with synthetic keys and isolated named volumes. It creates actual tenant/user/account/contact/group/template/chat/message/API-key/job records and an uploaded file, compares their exact stored values through restart and repeated replacement, verifies decryption with the same key, and tests missing/empty/corrupt database, mount/key/path/identity failures, reviewed migration failure, backup failure and offline restoration. Synthetic template synchronization is disabled; no Meta request or real message is sent.

`php artisan test --compact tests/Unit/DeploymentSafetyTest.php` covers mount parsing, startup modes, safe failures, identity, consistent WAL snapshots, restoration, retention, diagnostics and external connection configuration. Run full PHP regressions too. Docker must be installed to run the container suite; a passing local PHP suite does not establish a passing Docker deployment. CI external database services use synthetic databases only.

## External MySQL, MariaDB and PostgreSQL

These drivers remain supported; SQLite checks and local-file initialization are not applied to them. Persistent storage remains required in production for uploads and the installation marker. Supply the driver, host, port, database, username and password using CapRover secrets/settings. DB_URL may be used for external databases, but an explicitly set conflicting DB_DATABASE is rejected. No fallback SQLite file is created. Existing schema, migration history, connectivity and identity are verified; new empty external schemas can use explicit install mode.

Built-in backup/restore is deliberately SQLite-only. For an existing external database with pending migrations, automatic startup migration refuses to proceed because it cannot create a verified database-native snapshot. Stop writers, take and restore-test a database-native dump/snapshot with your existing tooling (mysqldump/mariadb-dump or pg_dump), review pending migration hashes, run the reviewed forward migration explicitly using the original key, verify schema/identity, then start existing mode with RUN_MIGRATIONS=false. Do not disable backups and assume the SQLite snapshot command protects an external server. Configure native scheduled backups separately; the SQLite scheduled backup is not registered for external drivers.

For a future SQLite-to-MySQL move: test the entire transfer in isolation first; stop all writes; take full verified SQLite and storage backups; provision a new empty external database; run reviewed schema migrations; import all application tables with IDs/foreign keys, encrypted credential strings, API-key hashes and queue payloads preserved; check counts and representative relationships; reset sequences where appropriate; explicitly transfer the same installation identity/key after verification; compare all functionality; then change driver configuration once. Keep the original SQLite/storage untouched for rollback. Do not run two independent writable copies or silently switch drivers during a normal redeploy.


## Implementation inventory

Created for persistence safety:

- `.env.caprover.example`
- `.github/persistence-smoke.sh`, `.github/external-database-smoke.sh`
- `app/Console/Commands/DatabaseBackup.php`, `app/Console/Commands/DeploymentCheck.php`
- `app/Services/Deployment/MountValidator.php`, `app/Services/Deployment/SqliteDatabase.php`, `app/Services/Deployment/DeploymentGuard.php`
- `config/deployment.php`
- `database/reviewed-migrations.json`, `database/guard-local-install.php`, `database/restore.php`
- `tests/Unit/DeploymentSafetyTest.php`, `tests/Fixtures/persistence.php`
- `docs/caprover-persistent-deployment.md`

Modified for persistence safety:

- `caprover-entrypoint.sh`, `Dockerfile`, `.dockerignore`
- `.env.example`, `.github/workflows/caprover.yml`, `composer.json`
- `config/database.php`, `app/Providers/AppServiceProvider.php`
- `database/seeders/DatabaseSeeder.php`, `routes/console.php`

The existing captain-definition, Supervisor process architecture, Apache configuration and filesystem disk/link configuration remain applicable. Earlier template synchronization changes remain in the working tree.

References: [SQLite VACUUM INTO](https://www.sqlite.org/lang_vacuum.html), [CapRover Service Update Override](https://caprover.com/docs/service-update-override), [Laravel health checks](https://laravel.com/php/docs/13.x/deployment).
