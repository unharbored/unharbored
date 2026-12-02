# Static sites from pasted or uploaded files

Status: built on branch `feature/static-uploads`, not yet merged and **not yet tried on a real server**. Reviewed once in the style of Todd (security and operations); the points it raised are folded in below.

What was built: all three steps of the build order. Saving a version (paste, files, folder or zip), the `site:upload` command, deploy and roll back to any version, delete, keeping the newest 20 (the live one is never pruned), the audit events, the Files & versions tab, and a new-application source for files you paste or upload. The tests prove the recipes and the screens; they did not run a real nginx or a real certificate.

How it differs from the plan above:

- **A new upload application stops at its address.** It has nothing to deploy until the first version is saved, so the wizard does not wait for a deploy or ask for a certificate. Save the first version (the Files tab deploys it at once), then turn HTTPS on under Domain & HTTPS.
- **Rollback always goes through the kept tarball**, not the release folder. The server keeps its own checked copy of every version it has deployed, so a rollback does not need the bucket. It is the same recipe as a deploy, which is why there is one code path.
- **The new-application source and the Files tab are for a single server.** An upload application cannot autoscale.
- **Hardening for uploaded files** (`disable_symlinks on from=$document_root`, `X-Content-Type-Options: nosniff`, `autoindex off`) is added only to the nginx block of an upload site, so a static site from Git is unchanged.

## What was asked

A static site made by pasting or uploading HTML and JavaScript files, not from a Git repository. Every save is a version. A version can be rolled back to. Served as an ordinary static site on the application's own server, over the application's own domain and certificate. An in-app editor and preview are plausible later.

## Decided

| Question | Decision |
|---|---|
| Where versions are kept | The team's own S3-compatible bucket when one is attached; otherwise the **server's own disk**. Unharbored never keeps customers' files in a bucket of its own. |
| Who serves it | The application's own nginx, from a release folder, exactly as a static site from Git. Never from the bucket. |
| Rollback | To any version in the list. |
| Editor and preview | **Later.** A plain textarea for pasted files now. |
| FreeBSD | Not considered. Recipes, the agent install and the server stack assume Ubuntu. |

## What exists

A static application is a repository. The deploy (`Deployer::deploy`) clones the branch into `releases/<id>`, swaps the `current` symlink, and prunes to the newest five releases. `Deployer::rollback` goes back to the previous release only. The deployer already knows how to pass a packed build through a bucket (`artifact` and `unpack`: a presigned PUT and GET, `tar -xzf` as the deploy user). Domain, HTTPS and the new-application wizard all work for a static application already.

## The change

### Records

- `sites.source` is `git` or `upload`. `repository` and `deploy_key_public` are NOT NULL today; a migration makes them nullable. Git polling, webhooks and previews skip an `upload` site.
- A `site_versions` table: site, number, label, size, file count, SHA-256, where the tarball is kept (`bucket` or `server`), who saved it, when, and the release id once deployed.

### Saving a version

The control plane checks and rebuilds every upload, so the server only ever extracts a tarball Unharbored made:

- Paste one or more files, or upload files or a zip. A queued job does the work, with a hard memory and time limit.
- Refuse `..` and absolute paths, symlinks and hardlinks, `.git`, `.env`, `.htaccess`, `.php` and `.phtml`; case collisions, Windows reserved names and odd Unicode.
- Limits to start with: 50 MB, 2000 files, 10 MB per file; the unpacked size is checked against the zip's declared size and the compression ratio is capped.
- Warn when there is no `index.html`, and when a file looks like it holds a key (`AKIA…`, `dop_v1_…`, a private key block).
- Rebuild as a `tar.gz` Unharbored writes, and record its SHA-256.

### Where it is kept

- **With a bucket:** the tarball goes to the team's bucket with a presigned PUT, as `artifact` does for builds. The control plane keeps nothing afterwards.
- **Without one:** the control plane holds the tarball only while the deploy runs. The server fetches it once from a short-lived signed address on the control plane (about five minutes), checks the checksum, and keeps it under a root-owned folder beside the releases (for example `/var/lib/cloud-manager/static/<site>/<n>.tar.gz`). The control plane then deletes its copy. If the server is lost, its versions are lost with it; the Files tab says so and offers to attach a bucket.

### Deploying a version

The fetch stage extracts the version into `releases/<id>`: the SHA-256 from the database is verified first, extraction uses `--no-same-owner --no-same-permissions`, and symlink and hardlink entries are refused. No build step. Activation, health check and prune are the existing ones.

### Rollback

Rolling back to a version uses a release folder still on disk (the last five) when there is one, and only then the kept tarball (the bucket, or the server's own copy). A bucket outage must never stop a rollback that a folder on disk could do. A live version cannot be deleted.

### Retention

Keep the last 20 versions. Deleting the application deletes its versions, and its bucket if Unharbored made it.

### Console

A **Files** tab on an upload application:

- Add version: paste files or upload them, with an optional label. A line says that anything saved is public.
- The list: number, label, size, date, a Live marker, and Deploy and Delete on each row.
- The wizard gets a third source beside GitHub and another repository, with an optional bucket step that shows its cost before anything is created.

### Audit

`site.version_saved`, `site.version_deployed`, `site.version_deleted`: who did it and a hash of the file list. Saves are rate limited per team.

## Serving safely

To verify on a real server before shipping (the nginx block for a static site was not found in the code when this was written; the one read is Laravel's):

- No `.php` is passed to PHP-FPM; dotfiles are denied; `autoindex off`; `disable_symlinks on`; `X-Content-Type-Options: nosniff`; correct types for `.js`, `.mjs` and `.wasm`.
- Check whether the free domain's parent is on the Public Suffix List. If not, one site can set cookies for another.

**Any preview of uploaded JavaScript must never run on the panel's origin.** It runs on the application's own domain, or in an iframe with `sandbox` and without `allow-same-origin`. Otherwise it is stored XSS against the admin's session.

## What it costs

- No new bill unless the team attaches a bucket, which shows its price first.
- Server disk: up to 20 versions of at most 50 MB each per application.

## Later

- The in-app editor and preview (the rule above applies).
- `cloud static push <dir>` and an API endpoint to save a version.
- Response headers a person can set (CSP and so on).
- A copy of a server's versions kept on another server.

## Open questions

1. How large an upload can the control plane take, and how long may the queued job run?
2. Does the free domain's parent sit on the Public Suffix List?
3. Which rule do uploaded files get on a provider with no object storage? (The server disk, as decided; the Files tab warns.)

## Build order

1. Migration, packer and validation, deploy from a version, and `php artisan site:upload` to try it. Confirm the static nginx block here.
2. The Files tab: paste, upload, versions list, Deploy, Delete.
3. The wizard source, the optional bucket step, audit and docs.

About three days for steps 1 to 3. Left to do: try it on a real server (see Serving safely), and check the Public Suffix List question.
