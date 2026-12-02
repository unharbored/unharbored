# Running your own Unharbored

How to stand up your own Unharbored control plane from this repository: one management
server that runs the console, the session gateway and the queue worker, and
your own DigitalOcean account for everything it creates. About 30 minutes,
most of it waiting for DNS and the first server.

The management server itself, what runs where, backups and rebuilding it are
covered in [management-server.md](management-server.md). This page is the
path from nothing to a first deployed application.

## What you need

| | Why |
|---|---|
| A DigitalOcean account | Servers, managed databases, load balancers and Spaces are created in it. Everything is yours; Unharbored holds an API token. |
| A DigitalOcean personal access token, full access | Read once from a prompt, kept encrypted in the vault, verified before it is stored. |
| A domain whose DNS you control | Two names point at the management server: one for the console, one for agents. A third, a wildcard, is optional for previews. |
| A GitHub account (optional) | An OAuth app in it lets teams pick repositories from a list and have deploy keys and push webhooks added for them. |
| On your machine: Go 1.23+, Node 20+ with npm, PHP 8.4 with Composer, `rsync`, `ssh` | `provision.sh` builds the agent, the gateway and the console's JavaScript locally and copies everything up. |

Costs to you on DigitalOcean: the management server (the smallest Droplet,
about $6/mo, works), plus whatever you create through the console.

## 1. Pick names and create the management server

Choose two names, for example:

- `cp.example.com`: the console, GitHub webhooks and installers (HTTPS, Let's
  Encrypt)
- `agent.example.com`: where agents enroll and hold their sessions (ports
  443 and 9443, signed by your own certificate authority)

Create an Ubuntu 24.04 (or 26.04) Droplet with your SSH key. Give it a cloud firewall
allowing 22 from your own address, and 80, 443 and 9443 from anywhere.

Point both names at its IPv4 address with A records, and wait until they
resolve:

```bash
dig +short cp.example.com agent.example.com
```

DNS must be in place first: the console's certificate is issued during
setup.

## 2. Build and install it

From a clone of this repository:

```bash
git clone https://github.com/unharbored/unharbored.git && cd unharbored
CP_HOST=cp.example.com AGENT_HOST=agent.example.com \
  scripts/mgmt/provision.sh root@<droplet ip>
```

This builds the agent, gateway and console, copies the code up, and runs
`scripts/mgmt/setup.sh` there, which installs PHP 8.4, nginx and the rest,
writes a fresh `.env` with new keys, creates the database, issues the agent
certificate from a new certificate authority, obtains the console's HTTPS
certificate, and starts the gateway, the queue worker and the nightly jobs.
It is safe to run again; it never overwrites an existing database or `.env`.

It ends with:

```
services: active active active active active
console:  https://cp.example.com
agents:   https://agent.example.com (and agent.example.com:9443 for sessions)
```

**Save the `.env` somewhere private now**, above all `VAULT_MASTER_KEY`.
Without it, nothing in any backup can be decrypted:

```bash
ssh root@<droplet ip> cat /srv/cloud-manager/control-plane/.env
```

The other scripts in `scripts/mgmt/` default to the original author's
server. Point them at yours for the rest of this guide:

```bash
export CM_MGMT=root@<droplet ip>
```

## 3. Your login

```bash
scripts/mgmt/artisan.sh user:create you@example.com --name="Your Name"
```

It asks for a password (twelve characters or more) twice. Sign in at
`https://cp.example.com`.

## 4. Connect DigitalOcean

```bash
ssh -t $CM_MGMT 'cd /srv/cloud-manager/control-plane && sudo -u www-data php artisan cloud:connect org-1 --name="Your Org"'
scripts/mgmt/artisan.sh gateway:sync-organisations
```

The first command creates the team, asks for the token (it is not
echoed), checks it against the DigitalOcean API and stores it encrypted. The
second tells the gateway about the team, so its agents can connect.
(`-t` gives the prompt a terminal; `artisan.sh` has none.)

The first team is `org-1`; use that id here. Once it exists you can also
add or replace cloud provider keys in the console under Account → Providers.

## 5. Set up GitHub sign-in (optional)

This lets a team pick repositories from a list, as Forge does, and has
Unharbored add each application's deploy key and push-to-deploy webhook for
it. Without it you can still deploy any public repository, or a private one
with a deploy key you add yourself.

One GitHub OAuth app serves the whole control plane. Every team connects its
own GitHub account through it.

**1. Create the OAuth app.** On GitHub, go to Settings → Developer settings →
OAuth Apps → New OAuth App. To have an organisation own it instead of your
account, start from the organisation's Settings → Developer settings → OAuth
Apps. It is an *OAuth app*, not a *GitHub App*. Fill in:

| Field | Value |
|---|---|
| Application name | Anything, such as `Unharbored (cp.example.com)`. People see it when they connect. |
| Homepage URL | `https://cp.example.com` |
| Authorization callback URL | `https://cp.example.com/github/callback`, exactly: the console's name with `https://` and no trailing slash. |
| Enable Device Flow | Leave off. |

Press **Register application**, copy the **Client ID**, then press
**Generate a new client secret** and copy it. GitHub shows the secret once.

**2. Give them to the control plane.**

On a bare server, add both lines to `/srv/cloud-manager/control-plane/.env`:

```
GITHUB_CLIENT_ID=Ov23li...
GITHUB_CLIENT_SECRET=...
```

The configuration is cached, so rebuild the cache and reload PHP:

```bash
ssh $CM_MGMT 'cd /srv/cloud-manager/control-plane && sudo -u www-data php artisan config:cache && systemctl reload php8.4-fpm && sudo -u www-data php artisan queue:restart'
```

In Docker, put the same two lines in the `.env` next to
`docker-compose.yml` and run `docker compose up -d`. The containers restart
with them.

**3. Connect each team.** In the console, a team owner or manager goes to Account →
GitHub → **Connect GitHub**. GitHub asks to allow the `repo` scope: read and
write access to the account's repositories, private ones included. There is no
narrower scope that can add deploy keys and webhooks. The token stays on the
control plane, encrypted. Servers only ever hold a read-only deploy key.

- **Organisation repositories** show up once the organisation allows the app.
  On GitHub's authorisation screen, press **Grant** (or **Request**) next to
  the organisation. If it restricts third-party access, an owner approves the
  request under the organisation's Settings → Third-party access.
- **Admin access is needed** on a repository for Unharbored to add the deploy
  key and the webhook to it.
- **GitHub must be able to reach the console.** Push-to-deploy webhooks go to
  `https://cp.example.com/api/git/hook/...`, so the console must be reachable
  from the internet.

**If something goes wrong:**

- **"The redirect_uri is not associated with this application".** The
  callback URL on GitHub does not match the console's address. Fix it on
  GitHub; nothing changes on the control plane.
- **"GitHub no longer accepts this team's connection".** The team's token was
  revoked. Someone revoked the app under their GitHub Settings → Applications,
  or pressed **Revoke all user tokens** on the OAuth app. Disconnect under
  Account → GitHub, then connect again. Generating a new client secret
  revokes nothing: connections made with the old one keep working.
- **A repository is missing from the list.** It belongs to an organisation
  that has not allowed the app (see above). Or use its address under "use an
  address from any Git host".

## 6. Your first server and application

In the console:

1. **Servers → Add a server → + Create Droplet**: a region and size. It takes about four
   minutes: the Droplet boots, its agent enrolls, then nginx, PHP 8.4,
   Composer and the rest are installed. You can skip this and let the wizard
   create one in step 2.
2. **Sites → + New application**: pick a repository, single server or
   autoscaling, the database, cache and uploads, any variables, then Create.
   One operation does the rest and shows each step as it runs; a failed step
   stops there and says why.

The application gets an address like `app.203-0-113-7.sslip.io` with HTTPS
straight away. Add your own domain from its settings once DNS points at it.

Pushes to its branch deploy it from then on.

## Optional

**Managed databases.** Databases → create a PostgreSQL, MySQL or Valkey
cluster (about $15/mo each). New applications can then use it; one cluster
serves many applications, each with its own database and user.

**Off-site backups of the control plane.** The database is snapshotted
nightly on the server. To keep copies in another region too:

```bash
scripts/mgmt/artisan.sh backup:offsite org-1 --region=sfo3
```

This creates a Spaces bucket (about $5/mo) and a key limited to it. Site
databases are backed up nightly to it as well, 14 days kept.

**Make the backup key write-only.** The key `backup:offsite` makes can also
delete, so anyone who gets into the server could wipe the copies. The console
warns ("The backup key can delete backups") until that is fixed. Do it on your
own side, in the DigitalOcean console:

1. Spaces Object Storage -> Access Keys -> Create Access Key.
2. Choose "Limited Access", pick the backup bucket, and give it the
   `Read/Write` permission only (not `Read/Write/Delete`). If you cannot get
   write-only, turn on Object Lock for the bucket instead (any S3 service that
   has it: Backblaze B2, AWS S3, Wasabi). Spaces has no Object Lock.
3. Put the new key in the vault, replacing the old one, then delete the old key
   in the console.
4. Set a lifecycle rule on the bucket to expire objects after 14 days, since
   the key can no longer delete old copies itself. A refused delete is not an
   error for the nightly backup.

**Previews.** Create a server for previews, then:

```bash
scripts/mgmt/artisan.sh node:role <server>.org-1 preview
```

Set `PREVIEW_DOMAIN=preview.example.com` in the control plane's `.env` (there is
no default; previews refuse to start without it), run
`scripts/mgmt/artisan.sh config:cache`, and add a DNS record
`*.preview.example.com` pointing at the preview server. Previews then get
`https://<branch>.<app>.preview.example.com`.

**Alert email.** Alerts → set an address. Email needs a mailer in the
control plane's `.env` (`MAIL_MAILER`, `MAIL_HOST` and so on, as for any
Laravel app); without one, alerts still show in the console and go to a
webhook if set.

**The `cloud` command line and MCP server.** API tokens → create one, then
`go build -o cloud ./cmd/cloud && ./cloud login https://cp.example.com`. See
[api.md](api.md).

## Running in Docker

Instead of steps 1 and 2, the control plane runs from the `Dockerfile` and
`docker-compose.yml` in this repository, on any host with Docker. The two
names from step 1 must point at the host first, with 80, 443 and 9443 open.

```bash
git clone https://github.com/unharbored/unharbored.git && cd unharbored
CP_HOST=cp.example.com AGENT_HOST=agent.example.com docker compose up -d --build
docker compose exec web cat /var/lib/cloud-manager/.env    # save VAULT_MASTER_KEY now
docker compose exec web php artisan user:create you@example.com --name="Your Name"
```

Put the two names in a `.env` file next to `docker-compose.yml` to keep them
for later commands. Step 4 is the same, with
`docker compose exec web php artisan …` in place of `scripts/mgmt/artisan.sh …`.
For step 5, the GitHub keys also go in that `.env`, as step 5 shows.

One image runs every part (console, queue worker, Reverb, cron jobs and the
gateway) as separate services. Caddy replaces nginx and certbot: it gets the
console's certificate itself. Your data is in the `data` volume (database,
`.env`, certificates, backups) and `storage` volume; back both up. To update:
`git pull && docker compose up -d --build`; migrations run on start. The
gateway's API port (9444) is never published. If 80 or 443 is taken on the
host, set `HTTP_PORT` and `HTTPS_PORT`, but Let's Encrypt needs the real ports
reachable from outside.

**MySQL instead of SQLite.** SQLite in the data volume is the default and is
enough for one host. To use MySQL 8.4, choose it before the first start (a later
switch does not move your data):

```bash
DB_CONNECTION=mysql MYSQL_PASSWORD=<a long password> COMPOSE_PROFILES=mysql \
  CP_HOST=cp.example.com AGENT_HOST=agent.example.com docker compose up -d --build
```

Put those in the `.env` next to `docker-compose.yml` to keep them. This starts
a `mysql` service (its data is the `mysql` volume; back it up too). Backups
become `mysqldump` files, `control-plane-<stamp>.sql.gz`. To restore one over
the running database:

```bash
docker compose exec -T web sh -c 'gunzip -c /var/lib/cloud-manager/backups/<file>.sql.gz' \
  | docker compose exec -T mysql sh -c 'mysql -u unharbored -p"$MYSQL_PASSWORD" unharbored'
```

Only the bundled MySQL service is supported: the control plane does not
connect to a database you run elsewhere, managed or not.

Not covered here: the scripts in `scripts/mgmt/` (`deploy.sh`, `artisan.sh`
and the rest) are for the bare-server install and do not apply.

## Customising

If you need something this repository does not do, do not edit its files:
every file you change is a possible conflict the next time you `git pull`.
Put your own code in `control-plane/custom/` instead. It is not in git, so an
update never touches it, and the deploy script copies it up with the rest.

```
control-plane/custom/
  Providers/MyProvider.php    service providers, registered automatically
  routes/web.php              web routes (web middleware)
  routes/api.php              API routes (under /api, api middleware)
  migrations/                 your own tables
  Anything.php                other classes, namespace Custom\
```

A provider is where listeners, bindings and commands go. For example,
`custom/Providers/MyProvider.php`:

```php
<?php

namespace Custom\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class MyProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(\Illuminate\Auth\Events\Login::class, fn ($e) => logger("{$e->user->email} signed in"));
        $this->commands([\Custom\Commands\NightlyReport::class]);
    }
}
```

After adding a class under a new folder, run `composer dump-autoload` on the
server (the deploy script already runs composer).

**What stays stable across updates, and what does not.**

- Stable, so build on these first: the `cloud` command line and the HTTP API
  ([api.md](api.md)), webhooks, configuration in `.env` and `config/`, and
  the application templates.
- Not stable: the classes under `app/Lib` and the database tables. They are
  internal and can change in any release. Code in `custom/` that calls them
  may need a fix after an update, so read the "Breaking" section of the
  release notes ([CHANGELOG.md](../CHANGELOG.md)) before you deploy one.

If you keep finding you need to change core files, that is worth an issue:
the thing you need is probably a missing extension point.

## Updating

```bash
git pull
scripts/mgmt/deploy.sh          # uses $CM_MGMT
```

Deploys copy the code, migrate and restart the worker; they never touch the
database or `.env`. New agent versions: `scripts/mgmt/release-agent.sh`.

## Building from source

Everything is built from this repository with stock tools: Go (the version in
`go.mod`), PHP 8.4 with Composer, and Node with npm. There is no prebuilt
bundle and no separate build service; `scripts/mgmt/provision.sh` and
`scripts/mgmt/deploy.sh` run the commands below for you.

**The agent** (what runs on every server). From the repository root:

```bash
scripts/build-agent.sh
```

It builds `./cmd/agent` for `linux-amd64` and `linux-arm64` with
`CGO_ENABLED=0 go build -ldflags "-s -w -X ...agentcore.Version=<commit>"`
into `control-plane/storage/agent/cloud-manager-agent-<platform>`, and prints
each file's size and sha256. That directory is what the control plane serves;
it computes the checksum from the files there, so there is no checksum file to
keep in sync. To publish the build to your management server, commit and run
`scripts/mgmt/release-agent.sh` (it refuses to run with uncommitted changes
under `cmd/` or `internal/`).

**The gateway** (the agent-facing endpoint on the management server):

```bash
CGO_ENABLED=0 GOOS=linux GOARCH=amd64 go build -trimpath -buildvcs=false \
  -ldflags "-s -w" -o gateway ./cmd/gateway
```

This is the command `scripts/mgmt/deploy.sh` runs; it compares the sha256 of
the result with the installed `/usr/local/bin/gateway` and restarts the
gateway only if they differ.

**The console** (the Laravel app and its Vue front end), in `control-plane/`:

```bash
composer install --no-dev --optimize-autoloader
npm ci && npm run build
```

`composer.lock` and `package-lock.json` pin every PHP and JavaScript
dependency, so the same checkout installs the same versions. `npm run build`
writes `public/build`, which is not in git.

### Checking what you built

Go builds of the gateway are reproducible with the flags above: the same
checkout and Go version gives the same sha256 on every build. The agent
embeds the commit in its version, so it is reproducible for the same commit
and Go version.

```bash
sha256sum control-plane/storage/agent/cloud-manager-agent-linux-amd64
curl -s https://agent.example.com/api/agent/linux-amd64/sha256
```

The second returns JSON with `sha256`, `bytes` and `version`. The sha256
values must match. A server verifies its download against that checksum
(embedded in the cloud-init the control plane generates) before it runs it.

Auditing dependencies:

```bash
go list -m all                        # only the main module: no third-party Go code
composer show --locked                # every PHP package in composer.lock
npm ls --all | wc -l                  # the JavaScript tree, counted
```

### What was run

On the author's machine, Go 1.25.6 on macOS: `go list -m all` printed only
`github.com/unharbored/unharbored`. The gateway command above, built twice,
gave the identical sha256 both times. The agent built for `linux/arm64` with
the version flag. In `control-plane/`, `npm ci` and `npm run build`
succeeded; `npm ls --all` printed 196 lines and `composer show --locked`
132 (counts change as dependencies change). `composer validate` passed.
Not run: `composer install`, `scripts/build-agent.sh` and the
`/api/agent/<platform>/sha256` request (the repository has no served agent
build and there is no running control plane in the checkout); the endpoint
and its fields were read from `AgentDownloadController`.

## If the control plane is down

Your servers and the sites on them keep serving. nginx, PHP-FPM, supervisor
workers, cron and the databases do not depend on the control plane; what you
lose is the console, deploys, and the metrics and logs it collects. (Each
agent keeps trying to reconnect; this part is by design in ADR 0001, and was
not tested for this page.)

### Getting in

The platform holds no SSH key to your servers
([ADR 0001](adr/0001-agent-not-ssh.md)): the agent connects out, nothing
connects in. You log in with your own key as the login user (`cloudmgr` by default;
it is recorded per server) and use `sudo`. The sudo password is generated
by Unharbored and kept in its vault, so read it from the console before an
outage, or keep a copy. If you do not have it, the other way in is the
provider's own console or your provider root access (not verified here). Sites are owned by the `deploy` user:

```bash
ssh cloudmgr@<server ip>
sudo -u deploy -i
```

The keys come from the team's SSH key list in the console and are written
to the login user's `~/.ssh/authorized_keys`; adding one while the control
plane is down means editing that file as root.

### Where a site lives

For a site called `myapp`, on each of its servers:

```
/home/deploy/myapp/
  releases/<release id>/   one folder per deploy: <UTC timestamp>-<branch>
  current -> /home/deploy/myapp/releases/<release id>   the live release
  shared/.env              the site's environment file
  shared/storage/          uploads, logs, framework caches
```

nginx serves from `current`. Every release links `.env` and `storage` to
the files in `shared/`. If the site has a root folder inside the repository,
the app is at `current/<that folder>`. The five newest releases are kept,
plus the live one and its rollback target.

### What a deploy does

For a PHP site the control plane runs these steps as the `deploy` user, in
this order. Nothing is switched until the release is built:

1. Make sure the folders, deploy key, `shared/.env` and nginx config exist.
2. Clone the branch into `releases/<id>`, using the site's deploy key (or a
   token, or anonymously for a public repository).
3. Create the framework folders in `shared/storage` if missing, and link
   `.env` and `storage` from `shared/` into the release.
4. Build, with the site's PHP version:
   `composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader`,
   then `php artisan migrate --force`, then `php artisan optimize`. (A site
   with its own build commands runs those instead of `composer install`.)
5. Activate: point a new symlink at the release and rename it over
   `current`, which is atomic.
6. Afterwards: write and load the site's supervisor programs, write the
   scheduler cron entry, reload PHP-FPM, run `php artisan queue:restart`
   (and again through the previous release), restart any other supervisor
   programs the site has.
7. Delete releases beyond the newest five.

By hand, for a Laravel site with an existing `shared/` folder:

```bash
sudo -u deploy -i
cd ~/myapp
id=$(date -u +%Y%m%dT%H%M%SZ)-main
git clone --branch main <repository url> releases/$id    # needs the deploy key or a token
cd releases/$id
rm -rf storage .env
ln -s ~/myapp/shared/storage storage
ln -s ~/myapp/shared/.env .env
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
php8.4 artisan migrate --force        # backwards-compatible migrations only
php8.4 artisan optimize
ln -s ~/myapp/releases/$id ~/myapp/.current.tmp
mv -T ~/myapp/.current.tmp ~/myapp/current            # the swap
php8.4 artisan queue:restart
```

Use your site's PHP version in place of `8.4` (`/usr/bin/php<version>`). The
exact link layout the agent makes is in `internal/deploy/manager.go`. This
sequence is assembled from the code, not run against a server. Not verified:
whether `composer` needs `COMPOSER_HOME` or credentials for private packages
(the control plane passes them from its own vault; on a server with private
packages you have to supply your own `auth.json`). Reload PHP-FPM and
supervisor as below afterwards.

### Rolling back by hand

A rollback is the same swap, pointed at the release before the current one.
The agent picks the release folder immediately before the live one in name
order (names start with a UTC timestamp), and repeated rollbacks keep moving
backwards. It does not undo migrations.

```bash
sudo -u deploy -i
cd ~/myapp
readlink current                 # the live release
ls releases                      # oldest first
ln -s ~/myapp/releases/<previous id> .current.tmp
mv -T .current.tmp current
php8.4 artisan queue:restart     # run from ~/myapp/current
```

If a migration in the bad release changed the database in a way the old code
cannot read, rolling back the code alone is not enough. When the control plane
is back, its record of the live release may be out of date; not verified how
it reconciles with a switch made by hand, so check Sites after it returns.

### Restarting services

Run as your login user with `sudo`. Names are what the code installs; the
unit and program names were read, not tested on a live server.

```bash
sudo systemctl reload php8.4-fpm          # php<version>-fpm, the site's PHP version
sudo nginx -t && sudo systemctl reload nginx
sudo supervisorctl status                 # site programs are cm-<site>-worker, and so on
sudo supervisorctl restart cm-myapp-worker:*
sudo supervisorctl update                 # after editing /etc/supervisor/conf.d/cm-myapp.conf
sudo systemctl restart cloud-manager-agent
```

On the management server itself the pieces are `cm-queue.target` (three workers),
`cm-gateway.service` and nginx; see [management-server.md](management-server.md).
Restarting the agent is the way to make a server reconnect once the control
plane is back.

## What has been tested

This run predates the Vue console and the team and provider changes; the
commands were rechecked against the code since, but a fresh install has not
been repeated end to end.

2026-11-08, on a fresh s-1vcpu-1gb Droplet in nyc3, following this page with
sslip.io names (`cp.<ip>.sslip.io`, `agent.<ip>.sslip.io`, so no DNS records
were needed): steps 1 to 3 worked as written. Every service came up, the
console took a Let's Encrypt certificate and accepted the new login, the
agent name served a certificate from the new organisation CA, port 9443
answered, and the server used about 400 MB of its 1 GB. Steps 4 to 6 need a
DigitalOcean token and a GitHub account of the person installing, and were
not repeated there; they are the same commands the original server was set
up with.

Found on the way and fixed: a Droplet a few minutes old is still running
its own package updates, and setup stopped on apt's lock. It now waits.

**Docker**, 2026-12-02, on a Mac with `CP_HOST=localhost` (Caddy's own
certificate, not Let's Encrypt): the image built and every service came up,
three queue workers included. The console's login page answered. The agent
name's `/up` answered, and port 9443 served a certificate from the
organisation CA. Reverb's websocket upgraded through Caddy. `GITHUB_CLIENT_ID`
and `GITHUB_CLIENT_SECRET` from the compose environment reached the app, and
the GitHub authorise address carried the callback this page gives. Not
tested in Docker: a real Let's Encrypt certificate, a real agent enrolling,
signing in through a browser, and a whole GitHub connection. The MySQL
profile was tested on 2026-11-23 (the full test suite on MySQL 8.4).

## Limits worth knowing

- **Teams.** `org-1` is the first team. More can be created in the console,
  and an instance administrator decides who may create them
  (`instance:team-creation`).
- **Providers.** Servers can be created at DigitalOcean, Vultr, Linode,
  Hetzner and AWS. Load balancers and autoscaling are DigitalOcean's, and so
  are managed databases (a provider's own product, with backups and failover).
  On any other provider a database cluster is PostgreSQL or MySQL on a server
  Unharbored sets up and runs for you (Databases → Create a cluster): TLS
  only, open to your application servers alone, a database and user per site.
  It is one machine, with no failover and no provider backups: the nightly site
  dumps are the backup. A server from anywhere else can be added with its install
  command (Servers → Add your own server → Get install command). An
  application and everything it runs on stays on one provider.
- **Laravel first.** Laravel gets the most: queues, the scheduler, migrations
  and its variables set for you. Node, Go, Rust (Laravel for Rust included) and
  static sites build and run too, but get only the variables you give them.
- **One management server.** If it is down, sites keep serving, but nothing
  can be deployed or changed until it is back:
  [management-server.md](management-server.md) has the rebuild.

## Networking: IPv6, MTU and the firewall

- **Firewall and IPv6.** The per-server firewall is ufw. Turning it on makes
  sure `IPV6=yes` is set in `/etc/default/ufw`, so incoming IPv6 is denied by
  the same default as IPv4. An allow-list entry that is an IPv4 address or
  network opens IPv4 only; to allow an IPv6 source, list an IPv6 address. A
  port with an empty list is open to anyone on both. The server's Firewall
  panel lists every open port, who may reach it and why. The rules are only
  checked by unit tests of the generated steps; they have not been tested
  against a live server's IPv6 traffic.
- **MTU.** Unharbored sets no MTU anywhere. Each agent connects out over TLS
  to the gateway on port 9443 and the operating system's path MTU discovery
  does the rest. If you use WireGuard or Tailscale, their MTU is yours to set
  (WireGuard defaults to 1420, Tailscale to 1280). Behaviour with a lowered
  MTU or a blocked ICMP "fragmentation needed" message is not tested here.
  To check a server's path to the management server, run on the server
  (Linux, fragmentation forbidden; add 28 to the largest size that works for
  the MTU):

  ```
  ping -M do -s 1472 -c 3 <management-server-address>
  ```

  If that fails, lower `-s` until it passes. 1472 passing means a 1500 MTU.
