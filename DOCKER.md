# Docker Deployment

Run Field Day Commander with Docker Compose. The setup includes an application container (web server, WebSockets, queue worker, scheduler) and a MySQL database container.

## Quick Start (prebuilt image)

You don't need a copy of the source code to run the prebuilt image. Make a directory for the install and let the image set it up:

```bash
mkdir fd-commander && cd fd-commander

# Writes docker-compose.yml, backup.sh, restore.sh and a .env with fresh secrets
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/work" ghcr.io/ckoval7/fielddaycommander:latest setup

docker compose up -d
docker compose logs -f app
```

The `-u` flag makes the files belong to you instead of the container's `www-data` user. The `.env` it writes holds `APP_KEY` and every password, so keep a copy with your backups. Running `setup` again won't replace any file or secret that's already there, so it's safe on an existing install.

The compose file is pinned to the release you ran `setup` from. To move to another release, set `FDC_TAG` in `.env` (for example `FDC_TAG=26.11.1`), then run:

```bash
docker compose pull && docker compose up -d
```

Images are published for `amd64` and `arm64`, so the same commands work on a Raspberry Pi 4 or 5 running a 64-bit OS.

| Tag | What it is |
|-----|------------|
| `latest` | The newest release |
| `26.10.8`, `26.10` | A specific release, or the newest release in that month |
| `next` | The newest image, whether it's a release or a pre-release |
| `26.12.1-rc.1` | A specific pre-release. You may also see tags like `26.12.1-beta.1` or `26.12.1-alpha.1`. |

### Try a pre-release

To try the next version of Field Day Commander early, [back up your install](#backups) first. Use pre-releases for testing. Don't run your Field Day on one.

Set `FDC_TAG=26.12.1-rc.1` in `.env` to try that version, or set `FDC_TAG=next` to follow the newest image. Then run `docker compose pull && docker compose up -d`. Image tags drop the leading `v` from version tags like `v26.12.1-rc.1`. Pre-releases leave `latest` and monthly tags like `26.12` alone.

To go back, set `FDC_TAG` to a release or remove it to use the image tag from setup, then run the same commands. If the pre-release migrated your database, you must restore your backup to go back to an older release.

Pre-releases ship without a Windows installer. Each one has a Helm chart with the same version, and Helm only installs it when you ask for that version (`--version 26.12.1-rc.1`) or pass `--devel`.

## Quick Start (build from source)

```bash
# 1. Generate .env with secure defaults (DB password, Reverb keys, etc.)
bash docker/setup.sh

# 2. Build and start
docker compose up -d

# 3. Check logs (first run will migrate and seed the database)
docker compose logs -f app
```

The setup script creates `.env` from `.env.example` and auto-generates all secrets (`APP_KEY`, `DB_PASSWORD`, `REVERB_APP_KEY`, etc.). Run it again on an existing `.env` to fill in any missing secrets without overwriting existing values.

Don't delete `.env` and run the script again on an existing install. MySQL only reads the passwords when its volume is first created, so the new random `DB_PASSWORD` and `DB_ROOT_PASSWORD` won't match the database, and the new `APP_KEY` breaks two-factor sign-in. The script warns you when it finds an old MySQL volume. Copy those values back from your old `.env` or a backup's `fdc-env-STAMP` file, or run `docker compose down -v` if you really want to start with an empty database.

The app will be available at `http://localhost` (or whichever port you set with `APP_PORT`).

## Configuration

### Running two callsigns

If two events share one site (for example a second callsign at the same
setup), each callsign's loggers need their own ports, set in that event's
**External Loggers** settings. The compose file publishes only the first
callsign's ports, so publish the second set with a `docker-compose.override.yml`
next to `docker-compose.yml`:

```yaml
services:
  app:
    ports:
      - "12061:12061/udp"   # N1MM Logger+, second callsign
      - "2239:2239/udp"     # WSJT-X / JTDX / JS8Call / Subspace Edition, second callsign
      - "2240:2240/udp"     # Plain UDP ADIF, second callsign
      - "1001:1001/tcp"     # N3FJP, second callsign
      - "20002:20002/tcp"   # fldigi Field Day server, second callsign
```

Use the same port numbers you enter in the second event's settings, then run
`docker compose up -d`. Installs with one callsign need nothing here.

### Environment Variables

These variables in `.env` are used by `docker-compose.yml`:

| Variable | Default | Description |
|----------|---------|-------------|
| `APP_PORT` | `80` | Host port mapped to the container |
| `APP_URL` | `http://localhost` | Address people use to reach the app. Set it for forgot password emails to work. |
| `MAIL_FOOTER_TEXT` | `Field Day Commander` | Email footer label, linked to the app address. |
| `MAIL_PRIVACY_URL` | *(empty)* | URL for an optional Privacy link in the email footer. |
| `MAIL_TERMS_URL` | *(empty)* | URL for an optional Terms link in the email footer. |
| `MAIL_DIGEST_MINUTES` | `2` | Minutes to wait after the first routine equipment update before sending one email per person. Reports of lost or damaged equipment go out right away. Set to `0` to skip the wait. |
| `SYSTEM_ACCOUNT_LOCKED` | `false` | Hide SYSTEM and allow it to sign in only with a one-time link. Set this after creating a named System Administrator. |
| `SETUP_FILE` | *(empty)* | Path inside the container to a first-time setup JSON file. |
| `SIGN_IN_LINK_KEY` | *(empty)* | Key an outside service can use to sign one-time links. Command-line links don't need it. |
| `HAMDB_URL` | `https://callsign.fieldday.tools` | Base URL for call sign lookups. Set it to `https://api.hamdb.org` to use HamDB.org, or enter the URL of your own HamDB-compatible server. |
| `UPDATE_CHECK` | `true` | Checks [fieldday.tools](https://fieldday.tools) daily for the latest release. The app version is sent in the `User-Agent` header. If the check runs offline, any previous result stays in effect and no error appears in the app. To stop daily checks, turn off **Check for new versions** under **System Preferences** > **Updates**, then click **Save Preferences**. Set `UPDATE_CHECK=false` to disable checks and hide the switch. |
| `SIGN_IN_LINK_MAX_MINUTES` | `10` | Maximum lifetime of a one-time sign-in link, in minutes. |
| `N3FJP_PORT` | `1000` | N3FJP TCP port published on the host and container. Set it in `.env` to match **TCP Port** on **External Loggers**, in the **N3FJP** card. |
| `FDSERVER_PORT` | `20001` | fldigi Field Day server TCP port published on the host and container. Set it in `.env` to match **TCP Port** on **External Loggers**, in the **fldigi Field Day Server** card. |
| `EXTERNAL_LOGGERS_ENABLED` | `true` | Set to `false` in `.env` to turn off the server's listeners. Logging programs then connect only through Field Day Commander Relay, and you can still import ADIF files. |
| `DB_DATABASE` | `fd_commander` | MySQL database name |
| `DB_USERNAME` | `fd_commander` | MySQL user |
| `APP_KEY` | *(required)* | Encryption key, generated by `docker/setup.sh`. Keep it with your backups. |
| `DB_PASSWORD` | *(required)* | MySQL password |
| `DB_ROOT_PASSWORD` | *(required)* | MySQL root password, generated by `docker/setup.sh`. Installs whose `.env` predates it keep the old `rootsecret` default (setup.sh prints how to change it). |
| `REDIS_PASSWORD` | *(required)* | Redis password, generated by `docker/setup.sh` |
| `OCTANE_WORKERS` / `OCTANE_MAX_REQUESTS` | `auto` / `500` | Passed to `octane:frankenphp` |
| `LOG_STACK` / `LOG_DAILY_DAYS` | `daily` / `14` | Daily log files under `storage/logs`, pruned after this many days |
| `TRUSTED_HOSTS` | *(empty)* | Other hostnames people use to reach the site, comma-separated. The `APP_URL` host, private IPs and `.local` names always work. Requests for any other name get an error page. |
| `SECURITY_HSTS_MAX_AGE` | `0` | HSTS max-age in seconds, sent only over HTTPS. Leave it at 0 unless the site always has a certificate browsers trust. |
| `REVERB_ALLOWED_ORIGINS` | *(empty)* | Extra origins allowed to open live-update connections. The hosts above already work, so you'll rarely need it. |
| `TRUSTED_PROXIES` | `127.0.0.1,::1,172.16.0.0/12` | Addresses whose `X-Forwarded-*` headers the app believes. The default covers a reverse proxy on the same host or in another container. If your proxy runs on a different machine, list its address. Don't add whole LAN ranges: anyone on them could fake their IP and get around the login limits. |

### Custom Port

```bash
APP_PORT=8080 docker compose up -d
```

## Architecture

The app container runs as the unprivileged `www-data` user (uid 33) and runs four processes via supervisord:

| Process | Command | Purpose |
|---------|---------|---------|
| Octane | `frankenphp php-cli artisan octane:frankenphp` | HTTP server (port 8000, mapped to `APP_PORT` on the host) |
| Reverb | `php artisan reverb:start` | WebSocket server (port 8080, internal) |
| Queue Worker | `php artisan queue:work` | Background job processing |
| Scheduler | `php artisan schedule:run` (every 60s) | Scheduled tasks |

WebSocket connections reach Reverb through Caddy's reverse proxy at the `/app` path — only the HTTP port is exposed.

## First Run

On first startup, the entrypoint script automatically:

1. Waits for the database to be ready
2. Runs all migrations
3. Runs production seeders (event types, bands, modes, sections, roles, permissions, etc.)
4. Generates Reverb WebSocket credentials if not set
5. Caches configuration, routes, views, and events

Seeders only run once. A marker file in the persistent storage volume prevents re-seeding on subsequent starts.

## Set Up From a File

To complete first-time setup without the wizard, save a JSON file such as `setup.json`:

```json
{
  "organization": {
    "name": "Example Radio Club",
    "callsign": "W1AW",
    "email": "club@example.org",
    "phone": "555-0100"
  },
  "timezone": "America/New_York",
  "site_name": "Example Radio Club",
  "site_tagline": "Field Day",
  "date_format": "Y-m-d",
  "time_format": "H:i:s",
  "contact_email": "contact@example.org",
  "admin": {
    "first_name": "Alex",
    "last_name": "Example",
    "call_sign": "K1ABC",
    "email": "alex@example.org"
  }
}
```

- `organization` and its `name` are required. Its `callsign`, `email`, and `phone` are optional.
- `timezone` is required. `site_name` defaults to the organization name. `site_tagline` and `contact_email` are optional.
- `date_format` can be `Y-m-d`, `m/d/Y`, `d/m/Y`, or `d.m.Y` and defaults to `Y-m-d`. `time_format` can be `H:i:s` or `h:i:s A` and defaults to `H:i:s`.
- `system_password` is optional. If supplied, it must have at least 12 characters, including uppercase and lowercase letters, a number, and a symbol. If omitted, SYSTEM gets a random password nobody knows. Use a one-time sign-in link to open it.
- `admin` is optional. Its `first_name`, `last_name`, `call_sign`, and `email` create a named System Administrator. The command prints an invitation link where they choose a password. You can also supply `invitation_token` of at least 40 characters and a future `invitation_expires_at` as an ISO date. Otherwise, a token is generated and the link lasts 72 hours, like invitations from User Management.

After starting Compose, apply the file from your host:

```bash
docker compose exec -T app php artisan setup:apply - < setup.json
```

You can also mount the file into the container and set `SETUP_FILE` to its path inside the container. The entrypoint applies it on boot and skips a missing file. Once setup is complete, `setup:apply` does nothing, so it can run on every boot. You can also run `php artisan setup:apply <file>` directly, using `-` for standard input.

`deploy.sh --setup-file <path>` uses the same format after the seeders run. It can't be combined with `--no-seeders`. The file is read as root, so the app user doesn't need permission to read it. For Helm, set `setup.existingSecret` to a Secret containing the file under `setup.json`. You can change the key with `setup.secretKey`. The chart mounts it read-only and applies it on boot. You can delete the Secret after setup.

## Sign In With a One-Time Link

If SYSTEM is locked, or you lose a password or two-factor device without email on the field LAN, create a one-time link on the server:

```bash
docker compose exec app php artisan user:sign-in-link
```

The command defaults to SYSTEM. Add a callsign to sign in to another account. The link bypasses the password and two-factor authentication, works once, and lasts up to `SIGN_IN_LINK_MAX_MINUTES` (10 minutes by default). Use `--minutes` to shorten it. A link session isn't sent to two-factor setup when two-factor authentication is required. A link won't open an account locked by an administrator.

If you'll open the link at an address other than `APP_URL`, add `--url=http://192.168.1.20`. Open it using the address it was made for. Add `--by="Support Tech"` to record who signed in. The default is "the server command line". Each use appears in **Audit Logs** as "Signed in with a one-time link".

For Helm, run `kubectl exec deploy/<release> -- php artisan user:sign-in-link`. On a `deploy.sh` install, run `sudo -u fdcommander php /var/www/fd-commander/artisan user:sign-in-link`. An outside service such as a hosting provider's support desk can sign links using `SIGN_IN_LINK_KEY`, or Helm's `signInLinks.keySecret`. Command-line links don't need that key.

Set `SYSTEM_ACCOUNT_LOCKED=true` after creating a named System Administrator. Locked SYSTEM can't sign in with a password, is hidden from the user list, and can't be edited by anyone else. Open it with a one-time link. The setting defaults to off. On `deploy.sh` use `--lock-system`, and on Helm set `app.systemAccountLocked`.

## Reverse Proxy (HTTPS)

The container serves plain HTTP (port 8000 inside the container, `APP_PORT` on the host). For HTTPS, place a reverse proxy in front of it. The app believes `X-Forwarded-Proto` and `X-Forwarded-For` from Docker's own networks, which covers a proxy on the same host or in another container. A proxy on a different machine needs its address in `TRUSTED_PROXIES`.

On Docker Desktop and WSL, every connection reaches the container from Docker's gateway address, even ones from other computers on the LAN. That address is inside the trusted range, so on those platforms a LAN client can still fake its IP. A Linux host keeps each client's real address. If you run Docker Desktop at a field site with untrusted devices on the network, set `TRUSTED_PROXIES=127.0.0.1` when there's no reverse proxy, or to your proxy container's fixed IP when there is one.

Example with Nginx:

```nginx
server {
    listen 443 ssl;
    server_name your-domain.com;

    ssl_certificate     /path/to/cert.pem;
    ssl_certificate_key /path/to/key.pem;

    # WebSocket endpoint (Reverb)
    location /app {
        proxy_pass http://127.0.0.1:80;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 60s;
        proxy_send_timeout 60s;
    }

    # Everything else
    location / {
        proxy_pass http://127.0.0.1:80;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
```

When behind a TLS proxy, update your `.env`:

```env
APP_URL=https://your-domain.com
REVERB_HOST=your-domain.com
REVERB_PORT=443
REVERB_SCHEME=https
SESSION_SECURE_COOKIE=true
```

Set `APP_URL` to the address people use to reach the app so forgot password emails can work.

`SESSION_SECURE_COOKIE=true` keeps the session cookie off plain HTTP. The container's Caddy sets `X-Content-Type-Options` and `Referrer-Policy`. For HSTS, set `SECURITY_HSTS_MAX_AGE=31536000` once the proxy has a certificate browsers trust (Let's Encrypt, for example), or add `Strict-Transport-Security` at the proxy. The app only sends it when the proxy forwards `X-Forwarded-Proto: https`. If people also reach the site by a name other than `your-domain.com`, list it in `TRUSTED_HOSTS`.

## Cloudflare

You can put Field Day Commander behind a Cloudflare Tunnel or use Cloudflare's DNS proxy (the orange cloud) with your server's public address.

### Cloudflare Tunnel

Run `cloudflared` on the Docker host or in a container on the same Compose network. Point the tunnel's public hostname at `http://app:8000` if `cloudflared` runs on the Compose network. `app` is the Compose service name. If it runs on the host, use `http://localhost:${APP_PORT}`, replacing `${APP_PORT}` with your host port (80 by default).

The default `TRUSTED_PROXIES` already trusts those connections, so the app gets each visitor's real IP. If `cloudflared` runs on another machine, add that machine's IP to `TRUSTED_PROXIES`.

### Proxied DNS

Your server must listen on a port Cloudflare proxies, such as 443 or 8443 for HTTPS, or 80 or 8080 for HTTP. Set Cloudflare's SSL/TLS mode to Full (strict) when the server has a certificate browsers trust. Flexible also works, but traffic between Cloudflare and your server isn't encrypted.

Add `cloudflare` to `TRUSTED_PROXIES` in `.env`. To keep the Docker defaults, use `TRUSTED_PROXIES=127.0.0.1,::1,172.16.0.0/12,cloudflare`.

`cloudflare` stands for Cloudflare's published proxy address ranges. The app has the list built in, so your server doesn't need to fetch it. Without this entry, login limits see visitors coming from the same Cloudflare address as sharing an IP, and the audit log records Cloudflare's addresses.

For other installs, use `--trusted-proxies cloudflare` with `deploy.sh`, adding any other entries to the same comma-separated list. With Helm, add `cloudflare` to `app.trustedProxies`.

### Settings for Either Setup

Use the `.env` block in [Reverse Proxy (HTTPS)](#reverse-proxy-https). Set `APP_URL` to your HTTPS address and set `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME`, and `SESSION_SECURE_COOKIE` as shown there. If you use a different hostname for Cloudflare, add it to `TRUSTED_HOSTS`.

Live updates use a WebSocket at `/app` on the same address the browser used to open the page. You can use the Cloudflare HTTPS address for relays, too.

Rocket Loader and Email Address Obfuscation could leave buttons and live updates broken. Field Day Commander opts its pages out of both, so you can leave those settings alone. Keep HTML pages out of any cache rules you add.

If the field site loses internet, people on your LAN can still reach the server at its LAN address. With `SESSION_SECURE_COOKIE=true`, use HTTPS on the LAN for sign-in.

## Adding Redis

Uncomment the `redis` service in `docker-compose.yml`, then update `.env`:

```env
CACHE_STORE=redis
REDIS_HOST=redis
REDIS_PORT=6379
```

## Managing Services

```bash
# View all process statuses inside the app container
docker compose exec app supervisorctl status

# Restart a specific process
docker compose exec app supervisorctl restart queue-worker

# Run artisan (exec runs as www-data, the container user)
docker compose exec app php artisan about

# Open a root shell for debugging
docker compose exec -u root app bash

# View logs
docker compose logs -f app
docker compose logs -f mysql

# Stop everything
docker compose down

# Stop and remove volumes (destroys data)
docker compose down -v
```

## Data Persistence

Two named volumes store persistent data:

| Volume | Contents |
|--------|----------|
| `app-storage` | Uploaded files, logs, framework cache |
| `mysql-data` | Database files |

These survive `docker compose down`. Use `docker compose down -v` to remove them (destructive). See [Backups](#backups) to copy them somewhere safe.

## Backups

`backup.sh` and `restore.sh` in the repo root back up and restore a Docker install. Run them as root from the directory holding `docker-compose.yml` (or pass `--compose-dir`):

```bash
# Database, storage/app (uploaded photos, logo) and .env, written to ./backups
sudo ./backup.sh --docker

# Database only; delete backups older than 14 days instead of 7
sudo ./backup.sh --docker --db-only --keep-days 14
```

Each run writes `fdc-db-STAMP.sql.gz`, `fdc-files-STAMP.tar.gz` and `fdc-env-STAMP`, each with a `.sha256` file that `restore.sh` checks before restoring. Backups are not encrypted, and `fdc-env-STAMP` holds `APP_KEY` and every password, so store them somewhere private. Copy them off the host; a backup on the same disk won't survive a disk failure. `--install-schedule` is for native installs only, so schedule Docker backups with cron or a systemd timer on the host, for example:

```cron
0 * * * *  root  cd /opt/fd-commander && ./backup.sh --docker --db-only
30 2 * * * root  cd /opt/fd-commander && ./backup.sh --docker
```

To restore, pass the database file; the matching files archive is picked up from the same directory:

```bash
sudo ./restore.sh backups/fdc-db-20261009-023000.sql.gz --docker
```

The script asks you to type `yes`, then saves the current data to `backups/pre-restore-*` before replacing anything, so a restore can be undone the same way.

**The `.env` file is not restored automatically.** Its `APP_KEY` encrypts two-factor secrets, and users with two-factor authentication are locked out if the database is restored under a different key. When restoring onto a new host, or after `.env` was regenerated, copy `APP_KEY` (and any `MAIL_*` settings) from the backup's `fdc-env-STAMP` into `.env` and run `docker compose up -d`. Keep the host's own `DB_PASSWORD` and `DB_ROOT_PASSWORD`, because the MySQL volume was created with them.

### Move data between Docker and the Windows server

Use portable backups to move your data between Docker and the Windows server. For routine Docker backups, use `backup.sh` and `restore.sh` as described above.

To move from Docker to Windows, run this command on the Docker host. It writes the ZIP to your current folder on the host, so the container doesn't need free disk space for the backup ZIP. Keep `-T` to disable the terminal and preserve the ZIP bytes.

```bash
docker compose exec -T app php artisan backup:create --stdout > fd-commander-backup.zip
```

If the command exits with a nonzero status, delete the incomplete ZIP.

On Windows, open **Restore Field Day Commander from a Backup** from the Start menu and select the ZIP.

To move from Windows to Docker, you can use an existing Windows backup or create a portable ZIP with `php artisan backup:create --portable` on the Windows server. Put the ZIP in your Compose directory and replace `<file>` with its filename. Stop the app services before you restore. The restore saves a backup before replacing the current data.

```bash
docker compose exec app supervisorctl stop octane reverb queue-worker scheduler
docker compose exec app mkdir -p /app/storage/backups
docker compose cp <file> app:/app/storage/backups/
docker compose exec app php artisan backup:restore /app/storage/backups/<file> --force
```

If the MySQL restore reports that the data may be partly restored, restore the safety backup it names before starting the services.

Keep the ZIP private. Its `settings.env` holds the `APP_KEY` needed for two-factor sign-in and can contain mail credentials. Docker reads its settings from the host's `.env`. If the backup uses a different key, copy its `APP_KEY` from `settings.env` into the host's `.env` after the restore, then run `docker compose up -d` to apply it and bring the services back up. If the key is already the same, start the services again with this command.

```bash
docker compose exec app supervisorctl start octane reverb queue-worker scheduler
```

### Run a hosted club's event on Docker

To run your event on a Docker server at your operating site, open **Local server** in your club management portal and choose **Move to a local server**. Download the file from that page when it's ready.

Your Docker server needs the same version of Field Day Commander as the hosted site or a newer version. Follow the [steps for restoring a ZIP on Docker](#move-data-between-docker-and-the-windows-server). Use the `APP_KEY` from the ZIP's `settings.env` in the Docker host's `.env` so the backup you upload uses your club's key.

After the event, run this command on the Docker host to save a ZIP. The `--for-check-in` option requires the server to have your club's move information before writing the backup.

```bash
docker compose exec -T app php artisan backup:create --stdout --for-check-in > fd-commander-check-in.zip
```

If the command fails, delete the ZIP. On the **Local server** page, upload the completed ZIP under **Bring your club back** and keep the page open until the upload finishes. You can also use any backup Field Day Commander made on that server after you restored the move file.

## Rebuilding

After pulling new code:

```bash
sudo ./backup.sh --docker          # migrations run on start, so back up first
bash docker/setup.sh               # adds any secrets new releases need
docker compose build
docker compose up -d
```

The entrypoint runs `php artisan migrate --force` on every start, so new migrations are applied automatically.

### Upgrading to the non-root image

The app container no longer runs as root: it runs as `www-data` and listens on port 8000 inside the container. Users still reach it on `APP_PORT` (80 by default) because Docker maps the host port.

- If you have a `docker-compose.override.yml` or a copy of the compose file, change the app port mapping from `"<host>:80"` to `"<host>:8000"`.
- Named volumes from earlier releases are already owned by `www-data` and need nothing. If the app exits with `ERROR: ... is not writable by www-data`, hand storage over once and start it again:

  ```bash
  docker compose run --rm --no-deps -u root --entrypoint chown app -R www-data:www-data /app/storage
  docker compose up -d
  ```

  For a bind-mounted storage directory, run `sudo chown -R 33:33 <host dir>` on the host instead.

## Local Development & Testing (Laravel Sail)

The compose file above (`docker-compose.yml`) is the **deployment** stack. For
local development and running the test suite, use **`docker-compose.sail.yml`**
instead. It is kept as a separate file so the two stacks cannot clobber each
other's containers or volumes.

Sail runs PHP 8.4, matching what the application targets — worth using even if
you have PHP installed locally, since a different local PHP version can produce
failures that do not reproduce in CI.

### Setup

```bash
# 1. Point the sail wrapper at the Sail compose file, and set your host UID/GID
#    so files written inside the container stay owned by you.
cat >> .env <<EOF
COMPOSE_FILE=docker-compose.sail.yml
WWWUSER=$(id -u)
WWWGROUP=$(id -g)
EOF

# 2. Build and start
vendor/bin/sail up -d

# 3. Generate an app key if .env does not have one yet
vendor/bin/sail artisan key:generate
```

### Everyday use

```bash
vendor/bin/sail up -d                  # start
vendor/bin/sail down                   # stop
vendor/bin/sail artisan test --compact # run the test suite
vendor/bin/sail artisan test --compact tests/Feature/Weather   # run a subset
vendor/bin/sail composer install
vendor/bin/sail npm run build
```

The full suite takes a long time. Pass a path or `--filter` to run only the
tests relevant to your change.

Tests use in-memory SQLite (see `phpunit.xml`), so the MySQL container is not
required for them — it is there for manual testing against a realistic database.

### Vulnerability scanning (Trivy)

The Sail stack includes [Trivy](https://trivy.dev/), which scans `composer.lock`
and `package-lock.json` for known CVEs. It sits behind a `scan` profile so it
does not start with `sail up`:

```bash
# Scan dependencies (uses the service's default arguments)
docker compose -f docker-compose.sail.yml run --rm trivy

# Only show what matters right now
docker compose -f docker-compose.sail.yml run --rm trivy \
    fs --scanners vuln --severity HIGH,CRITICAL /project

# Scan the built deployment image
docker compose -f docker-compose.sail.yml run --rm trivy image fd-commander-app
```

The vulnerability database is cached in the `sail-trivy-cache` volume, so only
the first run pays the download cost.

Trivy complements — rather than replaces — the native tooling. Use all three:

```bash
vendor/bin/sail composer audit
vendor/bin/sail npm audit
docker compose -f docker-compose.sail.yml run --rm trivy
```
