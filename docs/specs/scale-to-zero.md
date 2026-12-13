# Scale to zero and serverless Postgres

Status: **findings, not built.** Written 2026-12-03. Answers "how could we do
serverless Laravel like Laravel Cloud?" and "how does Cloud do serverless
Postgres?". Extends `FEATURE-COMPARISON.md` §9.1, which calls sub-second web
scale-to-zero "the one genuine miss", and the serverless Postgres row in §6.

## Why Cloud's approach does not transfer

Cloud runs applications as containers on hardware it owns, keeps a warm pool
of hosts, and wakes a sleeping application in under 500 ms on a host that is
already running. Unharbored creates servers in the customer's own account
(`PLAN.md`: "We never resell DO capacity in v1"), so there is no warm pool we
own, and a powered-off VM takes tens of seconds to boot.

The useful question is therefore not "how do we make a VM wake in 500 ms" but
"on infrastructure that is already running, how many applications can sleep,
and how fast can they wake?"

## What any scale-to-zero needs

1. **An always-on piece that holds the first request**, starts the
   application, then forwards the request. This is connection-shaped work and
   belongs in Go (the agent, or the gateway), not PHP (see ADR 0007).
2. **Idle detection.** No requests for N minutes puts the application to
   sleep. The agent already streams logs and metrics.
3. **A fast start.** The release is already built and on disk (ADR 0006).
4. **State outside the application.** The database is managed or always on;
   sessions and cache in the database or Redis; files in object storage
   (`static-uploads.md`).
5. **Scheduler and queue wake-ups.** A sleeping application cannot run
   `schedule:run` every minute or it never sleeps. The control plane reads the
   application's schedule and wakes it only when a task is due. Queue workers
   wake on queue depth (worker scale-to-zero is already ROADMAP Phase 4).

Items 2 to 5 are shared by every option below. Only item 1 and the start
mechanism differ.

## Options

| | How | Wake time | Fit |
|---|---|---|---|
| **A. Sleeping apps on a shared server** | The server stays on; each application sleeps. nginx falls back to a wake handler in the agent when an application's FPM socket is down; the handler starts that application's pool and workers, then forwards. Cheapest first step: `pm = ondemand` in the generated pools, which already takes PHP workers to zero when idle. Pools are written without it today (`ServerStack.php`, the `listen = /run/php/...` pool). | ~100–300 ms | **Best.** Reuses agent, nginx and recipes. The customer still pays for the server, but one server holds dozens of preview, staging and low-traffic applications. That density is the real saving here. |
| **B. Incus, a container per app** | Each application in its own Incus container, stopped when idle; the same wake handler on the host starts it. | ~1–2 s (system container), less for an OCI app container | **Good** for bare metal. Better isolation than A. |
| **C. Hibernating VMs** (already planned) | Power off idle Droplets; power on through the provider API on the first request. | 30–60 s | Staging and previews only, as §9.1 says. The wake proxy cannot run on the VM that is off; put it on a small always-on server in the customer's account, never on ours (that would put every customer's traffic through our infrastructure). |
| **D. DOKS with Knative or KEDA** (Phase 8) | Knative Serving provides the request-holding proxy and scale-to-zero; or KEDA's HTTP add-on with the HPA. Sits beside `kubernetes-apps.md`. | Seconds (image pull plus PHP boot) | Real scale-to-zero, but a large new tier. |
| **E. AWS Lambda through Bref** | The Vapor model: the app becomes a function, assets on S3/CloudFront, queues on SQS, Aurora or RDS. The AWS provider and `Signer.php` exist. | ~0.3–1 s cold start | The only option where the customer pays nothing while idle. A separate deploy model needing stateless apps. Only if AWS customers ask. |

## Recommendation

Build A first, in this order:

1. `pm = ondemand` with an idle timeout in the generated FPM pools. A one-line
   recipe change; idle applications stop holding memory at once.
2. The agent's wake handler, the nginx fallback to it, an idle timer, and a
   per-application "sleeps after N minutes" setting.
3. Wake on schedule and on queue depth, driven by the control plane.
4. Reuse the wake handler for B on Incus hosts and as the wake proxy for C.

D stays in Phase 8. E is a product decision of its own.

## Serverless Postgres: how Cloud does it

From search results summarising Laravel's documentation; the Cloud docs page
itself was not read directly.

- **Powered by Neon**, not built by Laravel.
- **Compute is separate from storage.** Compute is a plain Postgres process
  with no data of its own. Storage is Neon's layer: safekeepers take the WAL,
  pageservers serve pages, object storage underneath. Because compute holds
  no state it can stop, start and resize freely.
- **Sleeps when idle.** After a period without queries the compute shuts
  down; the next query starts it again, on the order of a few hundred ms. Any
  query resets the idle timer. Hibernation is on by default for Starter plans.
- **Autoscaling** within a range of compute units. The docs say 0.25 to 10
  with a 4 CU default; a plan example shows 0.5–2, so defaults vary by plan.
- **Billed per second while awake**, nothing while asleep.
- **Also:** PgBouncer pooling (up to 10,000 connections), continuous change
  history for point-in-time restore, pgvector. Neon's copy-on-write branching
  is what makes cheap per-preview databases possible.
- **Gotchas:** anything that queries on a timer keeps it awake (queue workers
  polling a `database` queue, the scheduler, health checks); the first request
  after sleep pays the wake-up; regions are limited (the docs disagree between
  us-east-1 and us-east-2).

## Serverless Postgres: what it means for us

| Option | Fits our model? | Effort |
|---|---|---|
| **1. Neon as a database provider.** The customer connects their own Neon account. We create a project per application through Neon's API, inject the pooled URL, and create and delete a branch per preview. | Yes: the customer's account, the same technology Cloud uses | Small to medium: API client, credential type, a connection step in the deploy, branch hooks in previews |
| **2. AWS Aurora Serverless v2.** Can scale to zero. Reuses the AWS provider. | AWS customers only | Medium. Slower to wake than Neon, no branching. |
| **3. Self-hosted Neon** (Apache 2.0). | Only if we host compute, which is not v1 | Large: pageservers, safekeepers, storage broker, S3, operations. |

Notes:

- **On a shared server, idle databases are already cheap.** Under option A the
  customer's applications share one always-on Postgres, and nobody is billed
  per hour for an idle database. Serverless Postgres matters when databases
  are separate billed resources, mainly preview environments.
- **There is no database driver abstraction yet.** `kubernetes-apps.md`
  mentions a `DatabaseDriver`, but no such interface exists;
  `Lib/Cloud/DatabaseClusters.php` is DigitalOcean only. Neon would be the
  second implementation and the point to extract one.

**Recommendation: option 1.** Same technology as Cloud, keeps the
customer-owned model, and branch-per-preview fits the planned previews. It
moves the comparison row from "partial" to parity, except for Cloud's single
bill.

## Not in v1: hosting applications ourselves

Running customer applications on our own hosts, as Cloud does, reverses the
"never resell" decision and brings billing, abuse handling and support with
it. Decided 2026-12-03: not v1. Sizing notes for that case live in the private
SaaS plan.

## Sources

- [Laravel Cloud docs: Postgres](https://laravel.com/cloud/docs/resources/databases/postgres)
- [Laravel Cloud docs: pricing](https://laravel.com/cloud/docs/pricing)
- [Laravel blog: Your Laravel Cloud stack now scales to zero](https://laravel.com/blog/your-laravel-cloud-stack-now-scales-to-zero)
- [Laravel blog: Backup strategies in Serverless Postgres](https://laravel.com/blog/creating-backup-strategies-in-serverless-postgres-with-laravel-cloud)
- [Neon: serverless architecture](https://neon.com/docs/introduction/serverless.md)
