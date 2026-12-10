#!/usr/bin/env bash
# One-time move of Michicast from its own Caddy and MySQL (before #290) onto the
# droplet's shared services (laravel-droplet-infra, shared/). Run once, as the
# deploy user, after pulling the #290 code:
#
#   cd ~/michimono && git pull --ff-only && bash deploy/migrate-to-shared.sh
#
# What it does, in order (Michicast is offline for a few minutes):
#   1. stops Michicast's PHP and web containers so nothing writes;
#   2. dumps the database from the old MySQL to ~/michicast-before-shared-*.sql.gz;
#   3. removes the old caddy and mysql containers (their volumes are kept);
#   4. starts the shared services (laravel-droplet-infra's shared/deploy.sh);
#   5. creates Michicast's database and user there and imports the dump as that user;
#   6. runs deploy/deploy.sh, which installs the site and checks https://<DOMAIN>/up;
#   7. offers to delete the old volumes (default: keep them).
#
# Michicast only uses its own containers and volumes plus the shared services'
# public interface (shared/deploy.sh, shared/app.sh, the shared-mysql network).
# The shared Caddy requests a fresh certificate; the old one isn't copied.
set -euo pipefail

cd "$(dirname "$0")/.."
ENV_FILE=deploy/.env
INFRA_DIR=${SHARED_SERVICES_DIR:-$HOME/laravel-droplet-infra}
SHARED_APP=$INFRA_DIR/shared/app.sh
OLD_VOLUMES=(michicast_mysql-data michicast_caddy-data michicast_caddy-config)
TEMP_MYSQL=michicast-migrate-mysql

say()  { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33mWARN:\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31mERROR:\033[0m %s\n' "$*" >&2; exit 1; }

get_env() {
    local line
    line=$(grep -E "^$1=" "$ENV_FILE" | tail -n 1 || true)
    line=${line#*=}
    line=${line%$'\r'}
    case $line in
        \"*\") line=${line#\"}; line=${line%\"} ;;
        \'*\') line=${line#\'}; line=${line%\'} ;;
    esac
    printf '%s' "$line"
}

confirm() {
    local reply
    [ -r /dev/tty ] || die "Run this in an interactive terminal."
    printf '%s [y/N]: ' "$1" > /dev/tty
    IFS= read -r reply < /dev/tty
    case $reply in [yY]*) return 0 ;; *) return 1 ;; esac
}

# Michicast's own containers (Compose project michicast) for one service.
own_containers() {
    docker ps -aq --filter "label=com.docker.compose.project=michicast" --filter "label=com.docker.compose.service=$1"
}

# --- 0. Preconditions -----------------------------------------------------------

[ -f "$ENV_FILE" ] || die "$ENV_FILE is missing. This script moves an existing Michicast; a new droplet only needs bash deploy/deploy.sh."
docker info > /dev/null 2>&1 || die "Can't talk to Docker."
docker volume inspect michicast_mysql-data > /dev/null 2>&1 \
    || die "There is no old Michicast MySQL volume (michicast_mysql-data), so there's nothing to move. Run bash deploy/deploy.sh."
[ -x "$SHARED_APP" ] || die "$SHARED_APP is missing. Clone or pull laravel-droplet-infra into $INFRA_DIR first."

db=$(get_env DB_DATABASE)
user=$(get_env DB_USERNAME)
password=$(get_env DB_PASSWORD)
[ -n "$password" ] || password=$(get_env MYSQL_PASSWORD)
root_password=$(get_env MYSQL_ROOT_PASSWORD)
[ -n "$db" ] && [ -n "$user" ] && [ -n "$password" ] || die "DB_DATABASE, DB_USERNAME and DB_PASSWORD must be set in $ENV_FILE."
[ -n "$root_password" ] || die "MYSQL_ROOT_PASSWORD (the old MySQL's root password) is missing from $ENV_FILE; it's needed to dump the old database."

if "$SHARED_APP" check > /dev/null 2>&1 && [ "$("$SHARED_APP" tables "$db" | tr -d '[:space:]')" != 0 ]; then
    die "Database $db on the shared MySQL already has tables, so the move looks done. Run bash deploy/deploy.sh. (The old volumes can be removed with: docker volume rm ${OLD_VOLUMES[*]})"
fi

say "This moves Michicast onto the droplet's shared Caddy and MySQL."
say "Michicast will be offline for a few minutes. The old volumes are kept until you say otherwise."
confirm "Continue?" || die "Stopped. Nothing was changed."

# --- 1. Stop writers -------------------------------------------------------------

say "Stopping Michicast's app, web, horizon and scheduler"
for service in app web horizon scheduler; do
    ids=$(own_containers "$service")
    [ -z "$ids" ] || docker stop $ids > /dev/null
done

# --- 2. Dump the old database ------------------------------------------------------

old_mysql=$(docker ps -q --filter "label=com.docker.compose.project=michicast" --filter "label=com.docker.compose.service=mysql" | head -n 1)
if [ -z "$old_mysql" ]; then
    say "The old MySQL isn't running; starting it from its volume for the dump"
    docker rm -f "$TEMP_MYSQL" > /dev/null 2>&1 || true
    old_mysql=$(docker run -d --name "$TEMP_MYSQL" -v michicast_mysql-data:/var/lib/mysql mysql:8.0 \
        --innodb-buffer-pool-size=64M --performance-schema=OFF --disable-log-bin)
fi
for _ in $(seq 1 30); do
    MYSQL_PWD=$root_password docker exec -e MYSQL_PWD "$old_mysql" mysqladmin ping -uroot --silent > /dev/null 2>&1 && break
    sleep 2
done
MYSQL_PWD=$root_password docker exec -e MYSQL_PWD "$old_mysql" mysqladmin ping -uroot --silent > /dev/null 2>&1 \
    || die "The old MySQL didn't answer with MYSQL_ROOT_PASSWORD from $ENV_FILE. Nothing was removed; start Michicast again with the previous code (git checkout the previous commit, docker compose up -d)."

dump=$HOME/michicast-before-shared-$(date +%F-%H%M).sql.gz
say "Dumping $db to $dump"
MYSQL_PWD=$root_password docker exec -e MYSQL_PWD "$old_mysql" \
    mysqldump -uroot --single-transaction --no-tablespaces --routines --triggers "$db" | gzip > "$dump"
chmod 600 "$dump"
gzip -t "$dump" && gunzip -c "$dump" | tail -n 1 | grep -q 'Dump completed' \
    || die "The dump at $dump looks incomplete. Nothing was removed; start Michicast again with the previous code."

# --- 3. Remove the old caddy and mysql containers (volumes stay) ---------------------

say "Removing the old caddy and mysql containers (their volumes stay)"
for service in caddy mysql; do
    ids=$(own_containers "$service")
    [ -z "$ids" ] || docker rm -f $ids > /dev/null
done
docker rm -f "$TEMP_MYSQL" > /dev/null 2>&1 || true

# --- 4. Shared services ------------------------------------------------------------

say "Starting the shared services ($INFRA_DIR/shared/deploy.sh)"
bash "$INFRA_DIR/shared/deploy.sh"

# --- 5. Database on the shared MySQL + import ----------------------------------------

say "Creating database $db and user $user on the shared MySQL"
printf '%s' "$password" | "$SHARED_APP" db "$db" "$user"

say "Importing the dump as $user"
gunzip -c "$dump" | MYSQL_PWD=$password docker run --rm -i --network shared-mysql -e MYSQL_PWD mysql:8.0 \
    mysql -h mysql -u"$user" "$db"
tables=$("$SHARED_APP" tables "$db" | tr -d '[:space:]')
[ "$tables" != 0 ] || die "The import left $db empty. The dump is at $dump and the old volume is untouched."
say "Imported $tables tables"

# --- 6. Deploy ----------------------------------------------------------------------

bash deploy/deploy.sh

# --- 7. Old volumes ------------------------------------------------------------------

say "Michicast now runs on the shared services. Keep $dump somewhere safe."
if confirm "Delete the old volumes now (${OLD_VOLUMES[*]})? Keeping them costs only disk space."; then
    for volume in "${OLD_VOLUMES[@]}"; do docker volume rm "$volume" > /dev/null 2>&1 || true; done
    say "Old volumes removed."
else
    say "Kept. Remove them later with: docker volume rm ${OLD_VOLUMES[*]}"
fi
