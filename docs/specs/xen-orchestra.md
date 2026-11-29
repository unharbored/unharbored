# Xen Orchestra as a provider

Status: proposed. Nothing here is built, and nothing has been run against a real Xen Orchestra. Every API detail below comes from forum posts and the public docs and must be checked against the Swagger spec of the instance it is used with.

## What was asked

Let Unharbored create, list and delete servers on a hypervisor run by a small ISP (Todd), through Xen Orchestra (XO), the web console and API for XCP-ng and XenServer. Today he builds a server from a ticket and bills monthly.

## Decided

| Question | Decision |
|---|---|
| Fit | A new provider beside Hetzner and Vultr: `app/Lib/Providers/XenOrchestra`, the same three parts (client, provider, servers). The agent and gateway are not touched. |
| Method | `api`: Unharbored creates the machine, then the agent enrols as on any other provider. |
| Billing and a customer portal | **Not part of this spec.** See "Not now". |

## What exists

A provider is about 200 lines (Vultr: client 31, provider 88, servers 91). The providers spec already says what happens when a provider lacks a balancer, object store or managed database: the shape is shown but locked, with the reason, and local or self-run services fill the gap.

## Connecting

The team enters three things, not one key:

- the address of its Xen Orchestra (HTTPS, a name it controls);
- an API token (how to create one is to be confirmed in Swagger);
- the template to build servers from, picked from a list read from the instance.

Connecting calls a read-only endpoint first and changes nothing. A wrong address, a refused token and a token without the needed rights get three different messages (the DigitalOcean work is the model).

## What a server is

- **Region** is a pool, **size** is whatever the template and the create call allow. Where the create call cannot set CPU or memory (one report says it cannot on the paid XOA), the size is the template's, and the console shows that instead of offering sizes it cannot honour.
- **Image** is a template the team prepared: cloud-init installed in the guest, cleaned, machine-id reset, as the XO docs describe. Unharbored does not build images. The page says what the template must contain and checks what it can.
- **First boot** passes the install command Unharbored already generates. A report says cloud-config sent through the API does not behave like the web console, which fills it in on the client. This has to be tried first; if it fails, the fallback is a config drive the template reads, or the Custom route (SSH once).
- **Delete** removes the VM and its disks.

## Not available here

No object storage, balancer or managed database. Multi-server applications therefore need a bucket the team brings (the existing rule); single-server applications work. The autoscaler should work if create and delete work.

## Safety

- The token is stored in the vault like any provider key, and is never sent anywhere but the address entered. That address is the team's own, so a name that resolves to a private range is allowed here and refused for every other provider. This is a deliberate exception and needs a test.
- A token that can do everything in XO is more than Unharbored needs. Ask for the narrowest role XO offers and say so on the connect page. If XO has no narrower role, say that plainly.
- Everything Unharbored creates is named and tagged so a delete only ever touches what it made.

## Open questions

1. Does Todd run XOA (paid) or XO from source, and which version? The create call differs.
2. How is a token created, and what is the narrowest role that can create and delete VMs?
3. Does cloud-init user-data reach the guest through the API as sent?
4. What does the template need beyond cloud-init (guest tools, a network that gives an address)?
5. Is there a stable create call, given the maintainers say the REST API is moving to a new version?
6. How would Unharbored reach the guest's address to enrol? The agent dials out, so the guest needs outbound access to the control plane only.

## Test plan

The code cannot be called finished without a real instance: create, wait for the agent to enrol, list, delete, and the three error messages. Either Todd's test pool and token, or XCP-ng nested in a KVM VM on a test host. Until then the provider is marked untested.

## Build order

1. Read Swagger on a real instance and settle questions 2 to 5 (half a day).
2. Client, connect check, list pools and templates.
3. Create with first-boot install, delete, and the locked shapes.
4. Docs and the three error messages.

About two to three days once an instance exists.

## Not now: billing and a customer portal

He bills monthly and a ticket builds the server. Per-minute billing and a portal for his customers would make Unharbored a hosting product for him. That is a different product from this spec, with different needs: metering, invoices, tax, payments, abuse handling, support. It also breaks decisions already made (no resold capacity; no billing or system admin in the public edition). Revisit only if he says this provider is useful and asks for it. The cheaper step in between is a usage record (who created what, when, and when it was deleted), which the audit log already holds the beginnings of, so his billing system could read it.
