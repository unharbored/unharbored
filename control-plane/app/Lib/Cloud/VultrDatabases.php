<?php

declare(strict_types=1);

namespace App\Lib\Cloud;

use App\Lib\Audit\Actor;
use App\Lib\Audit\AuditLog;
use App\Lib\Providers\Vultr\VultrClient;
use App\Lib\Providers\Vultr\VultrProvider;
use App\Lib\Resources\ResourceManager;
use App\Lib\Resources\ResourceRecord;
use App\Lib\Resources\ResourceState;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

/**
 * Vultr Managed Databases that the organisation already has, brought in so sites can be attached to them. Unharbored
 * never creates or destroys one: bringing it in changes nothing at Vultr, and forgetting it leaves it there.
 *
 * DatabaseClusters hands a Vultr cluster to this class for the parts that talk to Vultr, and keeps what every cluster
 * shares: the grant run from the site's server, the .env, the audit.
 *
 * Vultr's access list (trusted_ips) admits everyone when it is empty. Adding the first address would shut out
 * whatever already uses the database, so a cluster with an empty list is refused, and removing a server never
 * leaves the list empty.
 */
final class VultrDatabases
{
    public const PROVIDER = VultrProvider::PROVIDER;

    public function __construct(private readonly ResourceManager $resources, private readonly AuditLog $audit) {}

    public static function isVultr(ResourceRecord $cluster): bool
    {
        return $cluster->provider === self::PROVIDER;
    }

    private function api(string $organizationId, string $reason): VultrClient
    {
        return app(VultrProvider::class)->api($organizationId, $reason, Actor::system('control-plane'));
    }

    /**
     * The running PostgreSQL and MySQL databases in the Vultr account that Unharbored is not tracking.
     *
     * @return list<array{id: string, name: string, engine: string, version: ?string, region: ?string, size: ?string, nodes: int}>
     */
    public function discover(string $organizationId): array
    {
        $known = DB::table('resources')->where('organization_id', $organizationId)->where('type', 'database_cluster')->where('provider', self::PROVIDER)
            ->where('state', '!=', 'deleted')->whereNotNull('external_id')->pluck('external_id')->map(fn ($id) => (string) $id)->all();
        $found = [];
        foreach ($this->api($organizationId, 'Listing database clusters that can be brought in')->get('/databases', ['per_page' => 500])['databases'] ?? [] as $db) {
            if (! in_array($db['database_engine'] ?? null, DatabaseClusters::ADOPTABLE, true) || ($db['status'] ?? null) !== 'Running' || in_array((string) ($db['id'] ?? ''), $known, true)) {
                continue;
            }
            $found[] = ['id' => (string) $db['id'], 'name' => (string) (($db['label'] ?? '') ?: $db['id']), 'engine' => (string) $db['database_engine'],
                'version' => $db['database_engine_version'] ?? null, 'region' => $db['region'] ?? null, 'size' => $db['plan'] ?? null, 'nodes' => 1 + (int) ($db['plan_replicas'] ?? 0)];
        }

        return $found;
    }

    /** Records one of them. Nothing at Vultr changes, and its admin password is not kept: it is asked for when needed. */
    public function adopt(string $organizationId, string $databaseId): ResourceRecord
    {
        $actor = Actor::system('control-plane');
        $db = $this->api($organizationId, 'Bringing in a database cluster')->get('/databases/'.rawurlencode($databaseId))['database']
            ?? throw new InvalidArgumentException('That database is not in your Vultr account.');
        if (! in_array($db['database_engine'] ?? null, DatabaseClusters::ADOPTABLE, true)) {
            throw new InvalidArgumentException('Only PostgreSQL and MySQL clusters can be brought in.');
        }
        if (($db['status'] ?? null) !== 'Running') {
            throw new InvalidArgumentException('That cluster is not running yet.');
        }
        if (DB::table('resources')->where('organization_id', $organizationId)->where('type', 'database_cluster')->where('provider', self::PROVIDER)
            ->where('state', '!=', 'deleted')->where('external_id', (string) $db['id'])->exists()) {
            throw new InvalidArgumentException('That cluster is already here.');
        }

        $name = (string) (($db['label'] ?? '') ?: 'cluster');
        $slug = DatabaseClusters::adoptedSlug($organizationId, $name);
        $resource = $this->resources->declare($organizationId, 'database_cluster', $slug, [
            'engine' => $db['database_engine'], 'region' => $db['region'] ?? null, 'size' => $db['plan'] ?? null, 'version' => $db['database_engine_version'] ?? null,
            // A database in a VPC gives its private name as host; site servers reach it from outside.
            'host' => ($db['public_host'] ?? '') ?: ($db['host'] ?? null), 'port' => isset($db['port']) ? (int) $db['port'] : null,
            'ca_pem' => self::pem((string) ($db['ca_certificate'] ?? '')),
            'adopted' => true, 'adopted_name' => $name,
        ], provider: self::PROVIDER);
        $resource = $this->resources->transition($resource, ResourceState::Provisioning, reason: 'Bringing in an existing cluster', actor: $actor);
        $resource = $this->resources->recordExternalId($resource, (string) $db['id']);
        $resource = $this->resources->transition($resource, ResourceState::Active, reason: 'Existing cluster brought in; nothing was changed at Vultr', actor: $actor);
        $this->audit->record($organizationId, $actor, 'database_cluster.adopted', resourceType: 'database_cluster', resourceId: $slug,
            metadata: ['cluster' => $name, 'engine' => $db['database_engine'], 'provider' => self::PROVIDER]);

        return $resource;
    }

    /** Vultr may give the certificate as PEM or as base64 of it. */
    private static function pem(string $certificate): ?string
    {
        if (str_contains($certificate, 'BEGIN CERTIFICATE')) {
            return $certificate;
        }
        $decoded = base64_decode($certificate, true);

        return $decoded !== false && str_contains($decoded, 'BEGIN CERTIFICATE') ? $decoded : null;
    }

    /**
     * A database and a user called $name for the site, the user with a fresh password. With $mustBeNew, either
     * name already on the cluster is refused rather than touched; without it (re-attaching) the database is kept
     * and the user is replaced, which is how its password is rotated.
     *
     * @return array{done: list<string>, password: string, admin_user: string, admin_password: string}
     */
    public function provision(stdClass $site, ResourceRecord $cluster, string $name, bool $mustBeNew): array
    {
        $api = $this->api($site->organization_id, "Giving {$site->name} a database on {$cluster->slug}");
        $cid = rawurlencode((string) $cluster->externalId);
        $databases = array_column($api->get("/databases/{$cid}/dbs")['dbs'] ?? [], 'name');
        $users = array_column($api->get("/databases/{$cid}/users")['users'] ?? [], 'username');
        if ($mustBeNew && (in_array($name, $databases, true) || in_array($name, $users, true))) {
            throw new InvalidArgumentException("{$cluster->slug} already has a database or user called {$name}, and it was not made here, so it is not touched. Give the application another name or use a different cluster.");
        }

        $done = [];
        if (in_array($name, $databases, true)) {
            $done[] = "database {$name} already exists";
        } else {
            $api->post("/databases/{$cid}/dbs", ['name' => $name]);
            $done[] = "database {$name} created";
        }
        if (in_array($name, $users, true)) {
            $api->delete("/databases/{$cid}/users/".rawurlencode($name));
        }
        $password = (string) (($api->post("/databases/{$cid}/users", ['username' => $name])['user']['password'] ?? null)
            ?: throw new RuntimeException('Vultr created the user but returned no password.'));
        $done[] = "user {$name} created";

        $admin = $api->get("/databases/{$cid}")['database'] ?? [];

        return ['done' => $done, 'password' => $password, 'admin_user' => (string) ($admin['user'] ?? ''), 'admin_password' => (string) ($admin['password'] ?? '')];
    }

    /**
     * Drops a database and a user called $name, those that exist.
     *
     * @return list<string>
     */
    public function drop(string $organizationId, ResourceRecord $cluster, string $name): array
    {
        $api = $this->api($organizationId, "Dropping database {$name} from {$cluster->slug}");
        $cid = rawurlencode((string) $cluster->externalId);
        $done = [];
        if (in_array($name, array_column($api->get("/databases/{$cid}/users")['users'] ?? [], 'username'), true)) {
            $api->delete("/databases/{$cid}/users/".rawurlencode($name));
            $done[] = "user {$name} dropped";
        }
        if (in_array($name, array_column($api->get("/databases/{$cid}/dbs")['dbs'] ?? [], 'name'), true)) {
            $api->delete("/databases/{$cid}/dbs/".rawurlencode($name));
            $done[] = "database {$name} dropped";
        }

        return $done;
    }

    /** Adds the server's address to the cluster's trusted addresses, keeping every one already there. */
    public function admit(string $organizationId, ResourceRecord $cluster, string $nodeId): string
    {
        $address = app(DatabaseServers::class)->addressOf($organizationId, $nodeId);
        $api = $this->api($organizationId, "Admitting {$nodeId} to {$cluster->slug}");
        $cid = rawurlencode((string) $cluster->externalId);
        $trusted = array_values($api->get("/databases/{$cid}")['database']['trusted_ips'] ?? []);
        if ($trusted === []) {
            throw new InvalidArgumentException("{$cluster->slug} accepts connections from any address. Adding {$address} would shut out everything else that uses it, so nothing was changed. Add the addresses that use it now under Trusted Sources at Vultr, then try again.");
        }
        if (in_array($address, array_map(self::bare(...), $trusted), true)) {
            return "{$cluster->slug} already trusts {$address}";
        }
        $api->put("/databases/{$cid}", ['trusted_ips' => [...$trusted, $address]]);

        return "{$cluster->slug} trusts {$address}";
    }

    /** Takes the server's address off the cluster's trusted addresses, unless it is the last one: an empty list trusts everyone. */
    public function release(string $organizationId, ResourceRecord $cluster, string $nodeId): string
    {
        $address = app(DatabaseServers::class)->addressOf($organizationId, $nodeId);
        $api = $this->api($organizationId, "Releasing {$nodeId} from {$cluster->slug}");
        $cid = rawurlencode((string) $cluster->externalId);
        $trusted = array_values($api->get("/databases/{$cid}")['database']['trusted_ips'] ?? []);
        $kept = array_values(array_filter($trusted, fn ($ip) => self::bare((string) $ip) !== $address));
        if (count($kept) === count($trusted)) {
            return "{$cluster->slug} did not trust {$address}";
        }
        if ($kept === []) {
            return "{$cluster->slug} still trusts {$address}: it is the last trusted address, and an empty list would let everyone in. Remove it at Vultr once something else is trusted.";
        }
        $api->put("/databases/{$cid}", ['trusted_ips' => $kept]);

        return "{$cluster->slug} no longer trusts {$address}";
    }

    /** "203.0.113.7/32" and "203.0.113.7" name the same server. */
    private static function bare(string $ip): string
    {
        return str_ends_with($ip, '/32') ? substr($ip, 0, -3) : $ip;
    }
}
