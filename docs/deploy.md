# Deploy

Host setup and app deploy are split. [laravel-droplet-infra](https://github.com/Michimono/laravel-droplet-infra) owns the host and the droplet's **shared services**: the one Caddy (HTTPS on 80/443, certificates) and the one MySQL that every app on the droplet uses. This repo only covers Michicast's own containers and its deploy. Michicast talks to the shared services only through that repo's `shared/app.sh`. Day-to-day operation (admins, moderation, dashboards, backups, outages) is in [operations.md](operations.md).

## 1. Host first-boot (Ansible)

Provision Docker, the deploy user, swap, UFW, and the app directory with:

https://github.com/Michimono/laravel-droplet-infra

On a fresh Ubuntu 26.04 droplet (as root):

```sh
sudo apt-get update
sudo apt-get install -y ansible
git clone https://github.com/Michimono/laravel-droplet-infra.git ~/laravel-droplet-infra
cd ~/laravel-droplet-infra
cp vars/secrets.yml.example vars/secrets.yml
# set deploy_user_password in vars/secrets.yml
ansible-playbook playbooks/provision.yml
```

That repo's defaults create user `michimono` and directory `~/michimono`. Ansible does **not** deploy this app, write `deploy/.env`, or run Compose. It does open TCP **80** and **443** in UFW so Caddy can serve HTTP (ACME) and HTTPS.

Then start the shared services once, as `michimono` (later runs only update them):

```sh
cd ~/laravel-droplet-infra && git pull --ff-only && bash shared/deploy.sh
```

It asks for the Let's Encrypt email and generates the MySQL root password, both kept in that repo's `shared/.env`. Michicast never sees the root password. If `laravel-droplet-infra` lives somewhere other than `~/laravel-droplet-infra`, export `SHARED_SERVICES_DIR` before running Michicast's scripts.

### Swap

A 1 GB droplet needs swap. The image build (npm and Composer stages) is the memory peak; a build that gets killed has run out of memory. Check that swap exists:

```sh
swapon --show
free -h
```

Keep at least 1 GB of swap (2 GB is safer if you build on the droplet). If the Ansible swap role did not create any:

```sh
sudo fallocate -l 2G /swapfile
sudo chmod 600 /swapfile
sudo mkswap /swapfile
sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
```

## 2. DNS

Point an **A** (and optional **AAAA**) record for your public hostname at the droplet's IP. Propagation must reach the droplet before the first certificate issuance; Let's Encrypt validates over HTTP on port 80.

Use the same hostname as `APP_URL` / `DOMAIN` in `deploy/.env` (for example `APP_URL=https://cast.example.com` and `DOMAIN=cast.example.com`).

## 3. App deploy (this repo)

Log in as `michimono`, then clone once:

```sh
# Clone into ~/michimono if the directory is still empty
git clone https://github.com/Michimono/michicast.git ~/michimono
```

Every deploy, the first one included, is the same two steps:

```sh
cd ~/michimono
git pull --ff-only
bash deploy/deploy.sh
```

`deploy/deploy.sh` makes sure `deploy/.env` is production-ready, then deploys.

On the first run it copies `deploy/.env.example` to `deploy/.env` (mode `600`) and asks only for what it can't generate:

| Prompt | Key |
| --- | --- |
| Domain | `DOMAIN`; `APP_URL` is set to `https://<domain>` from it. |
| Platform admin email(s) | `PLATFORM_ADMIN_EMAILS` |
| Configure SMTP now? | Yes asks for `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` and `MAIL_FROM_ADDRESS`. No keeps `MAIL_MAILER=log` and sets `DEPLOY_ALLOW_LOG_MAILER=true` so it isn't asked again. |

It generates every secret still empty or set to `change-me`: `APP_KEY`, `DB_PASSWORD` and `REDIS_PASSWORD`. It always enforces `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true` and `DB_HOST=mysql`.

**Back up `deploy/.env`.** `APP_KEY` decrypts destination credentials and 2FA secrets. Once Michicast's database has tables, the script refuses to generate a new `APP_KEY` and tells you to restore the old one. `DB_PASSWORD` is the source of truth for the database user: every deploy sets the user's password on the shared MySQL to it.

Later runs ask nothing when `deploy/.env` is complete. If a required value is missing they prompt for it, or, without a terminal, stop and list the missing keys. To edit a value, change it in `deploy/.env` and re-run.

The deploy itself:

1. checks the shared services are up (`shared/app.sh check`);
2. makes sure database `DB_DATABASE` and user `DB_USERNAME` exist on the shared MySQL with `DB_PASSWORD` (`shared/app.sh db`);
3. runs `docker compose build --pull`, `docker compose up -d --remove-orphans --wait`, `php artisan migrate --force` in the `app` container, and `php artisan horizon:terminate` so Horizon restarts on the new code;
4. renders `docker/caddy/michicast.caddy` with `DOMAIN` and hands it to the shared Caddy (`shared/app.sh site michicast`), which validates it and reloads;
5. checks `https://<DOMAIN>/up`.

To only check or complete `deploy/.env` without deploying: `bash deploy/deploy.sh --env-only`.

### Moving an existing droplet to the shared services (once)

Before #290 Michicast ran its own `caddy` and `mysql` containers. On a droplet that still has them, `deploy/deploy.sh` stops with a pointer to the one-time move:

```sh
cd ~/laravel-droplet-infra && git pull --ff-only
cd ~/michimono && git pull --ff-only && bash deploy/migrate-to-shared.sh
```

It asks once, then takes Michicast offline for a few minutes: it stops the app containers, dumps the database to `~/michicast-before-shared-<date>.sql.gz`, removes the old `caddy` and `mysql` containers (volumes kept), runs `shared/deploy.sh`, creates the database and user on the shared MySQL, imports the dump as that user, and runs `deploy/deploy.sh`. The shared Caddy gets a fresh certificate on the first request. At the end it offers to delete the old volumes (`michicast_mysql-data`, `michicast_caddy-data`, `michicast_caddy-config`); keeping them for a while is the safe default. `MYSQL_DATABASE`, `MYSQL_USER`, `MYSQL_PASSWORD` and `MYSQL_ROOT_PASSWORD` in `deploy/.env` are unused afterwards and can be deleted.

If it stops before the old containers are removed, nothing has changed: check out the previous commit and run `docker compose up -d`. After that point the dump and the old volumes are still there to go back to.

### First certificate issuance

After DNS points at the droplet:

1. Run `bash deploy/deploy.sh`.
2. Watch the shared Caddy obtain the cert: `docker compose -f ~/laravel-droplet-infra/shared/compose.yaml logs -f caddy`.
3. Open `https://<DOMAIN>`; you should get a valid certificate. `http://<DOMAIN>` should redirect to HTTPS.
4. Confirm `Strict-Transport-Security` on an HTTPS response and that session cookies include `Secure`.

Renewal is automatic inside the shared Caddy. No cron or certbot step is required on the host.

### First admin

1. Open `https://<DOMAIN>/users/create` and register with the email you put in `PLATFORM_ADMIN_EMAILS`. Registration is open by default.
2. Open `https://<DOMAIN>/admin` and confirm your password. The admin sidebar should list Overview, Users, Organizations, Activity, Audit, Settings, Horizon and Pulse.
3. If `/admin` answers 404, your email is not in `PLATFORM_ADMIN_EMAILS` or the app container predates the change; see [Promote or revoke an admin](operations.md#promote-or-revoke-an-admin).

Health check: `curl -fsS https://<DOMAIN>/up`.

## Compose stack

`compose.yaml` defines five services and publishes no ports. `web` joins the external `edge` network as `michicast-web`, where the shared Caddy proxies to it. The PHP services join the external `shared-mysql` network, where the shared MySQL answers as `mysql`. Both networks belong to laravel-droplet-infra.

| Service | What it does | Expected memory |
| --- | --- | --- |
| `web` | nginx. Serves `public/` and passes PHP to `app`. Sets the CSP header (looser only on `/admin/horizon` and `/admin/pulse`). | ~5-15 MB |
| `app` | php-fpm, `pm = ondemand`, at most 3 children, `memory_limit = 128M`. Also where `php artisan` commands run. | ~20 MB idle, up to ~150 MB under load |
| `horizon` | `php artisan horizon`. Queue workers for `default` and `mail` on Redis, at most 2 processes (worker limit 128 MB, master 64 MB). | ~80-150 MB |
| `scheduler` | `php artisan schedule:work`. Runs `projects:dispatch` every minute plus the daily prunes. | ~30-60 MB, short spikes per tick |
| `redis` | Redis 7, `maxmemory 64mb`, `noeviction`, AOF on. Holds the queue and Horizon metrics. Data in the `redis-data` volume. | under ~80 MB |

The shared Caddy (~20-40 MB) and MySQL (~200-350 MB) come on top, once per droplet. The memory figures are rough expectations from these limits, not guarantees; check the real numbers with `docker stats --no-stream`. Together they leave little headroom on 1 GB, which is why swap matters. There is no Pulse worker service (see [Pulse](operations.md#pulse)).

Volumes: `redis-data` and `app-storage` (logs, framework cache, shared by `app`, `horizon`, `scheduler` and read-only by `web`). The database lives in the shared MySQL's volume.

Useful commands, run from `~/michimono`:

```sh
docker compose ps
docker compose logs -f app horizon scheduler
docker compose exec app php artisan about
```

Application logs go to `storage/logs/laravel.log` in the `app-storage` volume: `docker compose exec app tail -n 100 storage/logs/laravel.log`.

Changing `deploy/.env` needs `docker compose up -d` to recreate the containers. `docker compose restart` does not reload the env file.
