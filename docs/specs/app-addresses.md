# Application addresses and custom domains

Status: **draft, two options, not chosen.** Takes over from ROADMAP Phase 7j.

## The problem

A new application gets `<name>.<ip>.sslip.io`. To use a real domain the user
opens **Move to domain**, types it, adds DNS somewhere on their own with no help
beyond the server's IP, then comes back and turns HTTPS on by hand. Usability
finding #10: "no help with domains and DNS". The sslip.io name also breaks when
the server's address changes (balancer added, server replaced).

## What exists

- `sites.domain` is the one served name: nginx `server_name`, the certificate's
  lineage, `APP_URL` (`Sites::changeDomain`, `Sites.php` ~1260). No unique
  constraint across sites.
- **Use a free address** gives the sslip.io name (`NewApplications::sslipDomain`).
- **Move to domain** (`SiteWebController::moveDomain`, `SiteSettings/Domain.vue`)
  switches `sites.domain`, turns TLS off, rewrites `APP_URL`.
- `Dns\Lookup::addresses` resolves a name through the control plane's own resolver.
- `Dns\Spaceship` sets and deletes records in one domain per team (`set` uses
  `force`, `list` stops at 5,000 records). Used for previews.
- Certificates: Let's Encrypt over HTTP-01 per name, or uploaded.
- An Incus team's visitors without IPv6 arrive through its ingress
  (`Sites.php:2526`), one per team (`Incus\Ingress::nodeId`).

---

## Option A: explain DNS well

Keep sslip.io as the free name. Make adding a custom domain hard to get wrong.

**Move to domain** becomes a short guided flow:

1. **The records to add**, each with a copy button, in the form registrars use:

   | Type | Name | Value |
   |------|------|-------|
   | A    | `@`  | `5.6.7.8` |
   | AAAA | `@`  | `2a03:…` (only when the server has IPv6) |
   | A    | `www` | `5.6.7.8` (offered for a bare domain) |

   The value is the address visitors reach: the balancer when there is one, the
   team's Incus ingress when the app is behind it, otherwise the server.
2. **Where their DNS is.** Look up the domain's nameservers and say "Your DNS
   is at Namecheap", with a link to that provider's page for adding records.
   Spaceship, Cloudflare, GoDaddy, Namecheap, Route 53, DigitalOcean; anything
   else gets a general explanation.
3. **Check** (button, and on page load) asks a public resolver, not the control
   plane's cached one, and shows what it found against what it expects:
   "`shop.com` points at 1.2.3.4 — it should be 5.6.7.8." It names the common
   mistakes:
   - an old **AAAA** record pointing elsewhere (Let's Encrypt tries IPv6 first,
     so HTTPS fails even with a correct A record)
   - **Cloudflare's proxy** on: "turn the proxy off (grey cloud) until HTTPS is on"
   - a registrar's **parked-page** record left beside the new one
   - a **CAA** record that does not allow Let's Encrypt
4. **HTTPS turns on by itself** when the check passes.
5. **When the address changes** (balancer added or removed, server replaced),
   the operation's result lists every domain whose record now needs changing,
   with the new value, and the Domain card shows "DNS needs updating" until a
   check passes.

No new table, setting, job, key or provider. One domain per application stays.

**Cost:** nothing per month. **Build:** a day or two.

**For:** small, no new security surface, works for self-hosters with any DNS
provider, fixes usability #10.
**Against:** DNS does not follow the app; every move means the customer edits
their records. The free name stays an ugly sslip.io one that breaks when the
address changes.

Later, without changing the design: teams with Spaceship or DigitalOcean
connected get **Add these records for me**, using `Spaceship::set`.

---

## Option B: generated names, the Vercel and Forge model

Every application gets `<name>-<4 random>.<address domain>` the moment it
exists, written to DNS by the control plane. Custom subdomains CNAME to it, so
they follow the app when it moves. Includes everything in Option A for the
records themselves.

**Which domain the names go under**, first match wins:

1. **The team's own DNS**, if they have connected a provider (Spaceship today,
   DigitalOcean to add): `shop-x7k2.apps.theirco.com`. Kept under a subdomain so
   our writes never touch their www or mail records. Their own registered domain,
   so their own Let's Encrypt limit.
2. **The install's shared domain**, if set in `.env` (`ADDRESS_DOMAIN`, key and
   secret beside it). The SaaS uses a separate registered domain, not a
   subdomain of `unharbored.com`: working name `on-unharbored.com` (about $10.18 a
   year at Spaceship, the same pattern as `on-forge.com`).
3. **sslip.io**, as today.

**Custom domains:** a subdomain gets **CNAME → the generated name**; an apex
gets an A record as in Option A. The generated record stays in DNS after a move
to a custom domain even though nginx no longer serves it, so the CNAME keeps
working.

**The record follows the application:** one step at the end of every operation
that touches a site sets the record to the current address (balancer, Incus
ingress or server). Not called from each of the ~9 places that change it.
Archiving keeps the record (an archived app still runs); deleting the app
deletes it, before the server is destroyed.

### What a shared domain requires

These are not optional; each one is a way to get a customer owned or offline.

- **Its own Spaceship account**, with two-factor login and the registrar lock.
  A Spaceship key reaches every domain in its account, so it must not share one
  with `unharbored.com`. The key goes in the vault, not plaintext `.env`.
- **Public Suffix List entry** for the domain, submitted before the first name
  is issued. Without it any app can set cookies that every other customer's app
  receives, and Let's Encrypt's 50 certificates a week is shared by every team.
  Review takes weeks; the list asks for two or more years left on the
  registration, so prepay 2–3 years.
- **Never reuse a generated name.** A customer's `www` CNAME still points at an
  old name after its app is deleted; whoever got that name next could take
  their traffic and a certificate. Every name issued is kept in a table with a
  unique index.
- **Only touch records we made.** `Spaceship::set` overwrites (`force`); check
  our own table first, and never edit or delete a record not in it, on the
  shared domain or a team's.
- **TTL 60 seconds** for generated names, so a freed IP stops getting traffic
  quickly.
- **CAA record** allowing only Let's Encrypt; watch certificate transparency
  logs (crt.sh) for certificates under the domain that we did not ask for.
- **Abuse:** an `abuse@` mailbox someone reads, and a way to take a name down.
  One phishing complaint can get the whole domain suspended at the registrar.
- **Rate limits:** Spaceship allows 300 changes per 5 minutes; the record step
  retries with backoff rather than failing the operation.
- **No bulk cleanup job.** Records are deleted with their app or server. A
  sweep that deletes "records with no live server" would delete everyone's the
  day the provider API times out; if one is ever added, it alerts instead of
  deleting past a small cap, and compares against our table, not Spaceship's
  5,000-record listing.

**Cost:** about $10 a year for the domain (prepaid 2–3 years). Nothing for customers.
**Build:** a week or more: the domain choice, the names table, the record
step, deletes in the right order, the shared-domain setup above, and Option A's
records screen.

**For:** a clean working name with no setup, custom subdomains that survive
moves and balancer changes (Forge does not have this), matches what Vercel and
Forge users expect.
**Against:** Matt runs a shared domain on behalf of every customer, with a key
that controls all their addresses, an abuse inbox, and a Public Suffix List
process. Self-hosters only get it if they connect a provider or set up their
own domain. Many more moving parts for what is mostly a nicer-looking name.

### Not doing (either option)

- Cloudflare in front of the shared domain (Forge's way round per-name
  certificates): every customer's traffic through Matt's account, real client
  addresses lost, and the Public Suffix List already lifts the limit.
- A wildcard certificate for the shared domain: its key would sit on every
  customer's server.
- Serving several names at once, or extra names that redirect.

---

## Choosing

Option A is the first half of Option B, so building A first loses nothing.
B can be added later if customers actually ask for generated names.

## Open questions for Matt

1. A, or A now and B later, or B?
2. If B: `on-unharbored.com` or another name? Previews onto it too, or keep
   `PREVIEW_DOMAIN`?
3. Ask Todd: how fast clouds and small providers reissue a released IP, and whether
   a small provider would offer DNS with a key that can only change one zone.
