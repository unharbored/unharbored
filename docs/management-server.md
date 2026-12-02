# The management server

One Droplet runs the platform: the control plane (Laravel), the session
gateway (Go), the queue worker that runs operations, and nginx for two names.
If it is lost, every site keeps serving, but nothing can be deployed or
changed until it is back. This page is how to get it back.

## What runs there

| Piece | Where | Notes |
|---|---|---|
| Control plane | `/srv/cloud-manager/control-plane` | Code owned by root, not writable by PHP |
| Database | `/var/lib/cloud-manager/control-plane.sqlite` | Outside the code, so deploys never touch it |
| Configuration | `control-plane/.env` | `VAULT_MASTER_KEY`, `APP_KEY`, `GATEWAY_TOKEN`, names |
| Gateway | `/usr/local/bin/gateway`, `cm-gateway.service` | Re-syncs organisations on every start |
| Queue workers | `cm-queue.target` (`cm-queue@1-3`) | Run deploys and every other operation, three at a time |
| Agent name | `agent.example.com`, nginx `cloud-manager-agent` | Organisation CA certificate; only `/api/*` and `/up` |
| Console name | `cp.example.com`, nginx `cloud-manager-cp` | Let's Encrypt; the console, webhooks, installers |
| Backups | `/var/lib/cloud-manager/backups`, `/etc/cron.d/cloud-manager`, Spaces bucket `cm-backups-c33afc3b` (sfo3) | Nightly at 03:17 UTC, 14 kept in each place |

Everything above is written by `scripts/mgmt/setup.sh`. Nothing on the
server is configured by hand any more; if it differs from the script, the
script is right.

## Host security

Part of `scripts/mgmt/setup.sh` (the "Firewall and SSH" section, in this
repository). Setup installs and configures:

- **ufw**: deny incoming; allow 22, 80, 443 and 9443 (the gateway's agent port).
  Reverb, the gateway API and PHP listen on loopback only.
- **SSH**: no password login, root by key only. Written to
  `/etc/ssh/sshd_config.d/10-cloud-manager.conf`. Setup skips this, with a
  warning, if `/root/.ssh/authorized_keys` is empty, and removes the file if
  `sshd -t` rejects it.
- **fail2ban** for sshd: 5 failures, 1 hour ban
  (`/etc/fail2ban/jail.d/cloud-manager.local`).

Safe to change: the ban time and retry count, and adding `ufw allow` lines
for a new service. Must stay: the allow rules for 22, 80, 443 and 9443
(removing 9443 disconnects every agent), allow-before-enable order,
`PermitRootLogin prohibit-password` (`deploy.sh` logs in as root with a key),
and the authorized_keys check. The cloud firewall `cm-mgmt-fw` is still a
second layer; keep it.

To apply or re-run, from your machine: `CP_HOST=... AGENT_HOST=...
scripts/mgmt/provision.sh root@<ip>`. A second run changes nothing. Open a
second SSH session first and keep it open until you have tested a new login.
To check: `ufw status verbose`, `sshd -T | grep -i -E 'passwordauth|permitroot'`,
`fail2ban-client status sshd`.

Attach an SSH key when you create the server. A Hetzner server made without one comes up with an expired root password, so a key login is refused with "Password change required" and the setup cannot run.

## Deploying

```bash
scripts/mgmt/deploy.sh            # set CM_MGMT=root@host (or scripts/mgmt/local.env), or pass a host
```

Copies the code, installs dependencies, migrates, clears caches, reloads
PHP-FPM, restarts the queue worker. It never touches the database, `.env`,
`storage/` or `bootstrap/cache/`.

## What to keep somewhere else

Two things, kept **apart** from each other:

1. **The database snapshots.** Encrypted secrets, the organisation CA's key
   (wrapped), the audit chain, every record. Useless without item 2.
2. **The `.env`**, above all `VAULT_MASTER_KEY`. Without it, every secret in
   every snapshot is unreadable: DigitalOcean token, GitHub token, site
   `.env`s, the CA key. With it and a snapshot, everything comes back.

Today the snapshots exist only on the server's own disk. That covers a bad
migration or a corrupted database, not losing the Droplet. To cover that,
copy them off (see Open decisions), and keep the `.env` in a password
manager:

```bash
ssh root@203.0.113.10 cat /srv/cloud-manager/control-plane/.env   # save it, privately
```

## An audit copy a break-in cannot rewrite

The audit log is hash chained, but someone with root on this box could rewrite the
whole chain. A copy that has already left cannot be rewritten from here. Set one
or both of these in the `.env`:

- `AUDIT_EXPORT_URL`: a URL that takes a POST. Each batch is sent as JSON
  `{"lines": [...], "text": "..."}`, one line per record.
- `AUDIT_EXPORT_FILE`: a file on a mount this server can only append to.

Then run `php artisan audit:export` from cron (every five minutes is fine). It sends
only records it has not sent before and remembers where it got to in
`storage/app/audit-export.json`; if a send fails nothing is marked as sent. Every
line ends in `"chain"`, a SHA-256 of the previous line's chain and this line, so a
changed, removed or reordered line is found by
`php artisan audit:export --verify=<file>`. Keep what the receiver stores: the
verify check needs the whole file, and it cannot see lines cut off the end, so
compare the last `chain` with `storage/app/audit-export.json` when it matters.

Records go out in the order they were written, across every team, and include
the team id. Secrets are already redacted before they reach the log.

## Off-box backup key

The bucket key in the vault should only write, so one break-in cannot delete
the backups. Create a write-only key (or turn on object lock) yourself: see
"Make the backup key write-only" in `self-hosting.md`. The control plane checks
once a day, with a delete of a made-up object name, and warns in the console if
the key can delete.

## Rebuilding

If the server is gone, fetch the newest snapshot from the Spaces bucket
`cm-backups-c33afc3b` (sfo3): in the DigitalOcean console under Spaces, or
with any S3 client and a Spaces key you make for the purpose. Its key in the
vault went with the server. You also need `VAULT_MASTER_KEY` and the `.env`.

On a fresh Ubuntu 24.04 or 26.04 server (any size; the smallest works), with your
SSH key and the cloud firewall `cm-mgmt-fw` attached (22 from you, 80 and
443 and 9443 from anywhere):

```bash
RESTORE_DB=./control-plane-<stamp>.sqlite.gz RESTORE_ENV=./cp.env \
CP_HOST=cp.example.com AGENT_HOST=agent.example.com \
  scripts/mgmt/provision.sh root@<new ip>
```

Then point `cp.example.com` and `agent.example.com` at the new IP.
Agents follow the name and pin the organisation CA, which the restore brings
back unchanged, so no node needs touching: they reconnect when DNS updates.
The console certificate is issued by Let's Encrypt during setup, so point
`cp.example.com` at the new IP **before** running it, or rerun the script
after.

Without `RESTORE_*`, the same command builds a new, empty control plane with
fresh keys.

### PHP version

On 24.04 setup installs PHP 8.4 from the ondrej PPA. 26.04 has no 8.4 in either
the distribution or the PPA, so setup uses the distribution's PHP 8.5
(`composer.json` allows `^8.4`). Units, cron and nginx use the unversioned
`php` and `/run/php/php-fpm.sock`, so they follow whichever is installed.
The suite and the original production server run 8.4; a 26.04 panel
(`app.unharbored.com`, 2026-11-24) runs 8.5, which has had far less use.

### What was tested

`setup.sh` was run in a fresh Ubuntu 24.04 container twice: once from
nothing, and once restoring a snapshot and `.env` into a second container
under different names. After the restore, a vault secret decrypted, records
were intact, the audit chain verified, the organisation CA's fingerprint was
unchanged, and a new agent certificate for the new name was signed by it.
systemd inside that container could not start services, so nginx, PHP-FPM,
the gateway and the queue worker were started by hand there; their
configuration was otherwise exercised as written.

## Open decisions

- **Gateway and control plane on one machine.** A single point of failure,
  accepted for now; splitting them is Phase 3 territory.
