<?php

declare(strict_types=1);

namespace Tests\Feature\Cloud;

use App\Lib\Audit\AuditLog;
use App\Lib\Cloud\CredentialStore;
use App\Lib\Cloud\DatabaseClusters;
use App\Lib\Cloud\VultrDatabases;
use App\Lib\Gateway\GatewayClient;
use App\Lib\Resources\ResourceManager;
use App\Lib\Resources\ResourceRecord;
use App\Lib\Resources\ResourceState;
use App\Lib\Sites\Sites;
use App\Lib\Vault\KeyManager;
use App\Lib\Vault\LocalKeyManager;
use App\Lib\Vault\Vault;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;
use Tests\TestCase;

/**
 * A Vultr Managed Database brought in: nothing at Vultr changes until a site is attached, a site never meets a
 * database or user already there, and Vultr's access list is never left open to everyone.
 */
final class VultrDatabasesTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'api.vultr.com/v2';

    private HttpFactory $http;

    private ResourceManager $resources;

    private Sites $sites;

    protected function setUp(): void
    {
        parent::setUp();
        config(['vault.master_key' => LocalKeyManager::generateMasterKey()]);
        $this->app->forgetInstance(KeyManager::class);
        $this->app->forgetInstance(Vault::class);
        Cache::store('array')->clear();
        $this->http = new HttpFactory;
        $this->app->instance(HttpFactory::class, $this->http);
        $credentials = new CredentialStore(vault: $this->app->make(Vault::class), http: $this->http, cache: Cache::store('array'), audit: new AuditLog);
        $this->app->instance(CredentialStore::class, $credentials);
        $this->resources = new ResourceManager(new AuditLog);
        $this->sites = new Sites($this->app->make(Vault::class), new AuditLog);
        DB::table('organizations')->insert(['id' => 'org-1', 'name' => 'Org', 'created_at' => now(), 'updated_at' => now()]);
        $credentials->connectSecret('org-1', 'vultr', ['token' => 'vtok'], 'vtok', 'api_token');
    }

    private function clusters(): DatabaseClusters
    {
        return new DatabaseClusters($this->app->make(CredentialStore::class), $this->resources, $this->sites, new AuditLog,
            new GatewayClient('http://gw.test', 't', $this->http, new AuditLog));
    }

    /** @param  array<string, mixed>  $overrides */
    private function database(array $overrides = []): array
    {
        return $overrides + ['id' => 'vdb-1', 'label' => 'Legacy PG', 'database_engine' => 'pg', 'database_engine_version' => '16', 'status' => 'Running',
            'region' => 'ewr', 'plan' => 'vultr-dbaas-startup-cc-1-55-2', 'host' => 'private-legacy.vultrdb.com', 'public_host' => 'legacy.vultrdb.com', 'port' => '16751',
            'user' => 'vultradmin', 'password' => 'admin-secret', 'trusted_ips' => ['198.51.100.9/32'], 'ca_certificate' => base64_encode("-----BEGIN CERTIFICATE-----\nCA\n-----END CERTIFICATE-----\n")];
    }

    private function adopted(): ResourceRecord
    {
        $this->http->fake([self::API.'/databases/vdb-1' => $this->http->response(['database' => $this->database()])]);

        return app(VultrDatabases::class)->adopt('org-1', 'vdb-1');
    }

    private function siteOnVultr(): stdClass
    {
        $server = $this->resources->declare('org-1', 'server', 'web-1', ['ipv4' => '203.0.113.20'], provider: 'vultr');
        $this->resources->recordExternalId($server, 'inst-1');
        DB::table('nodes')->insert(['node_id' => 'web-1.org-1', 'organization_id' => 'org-1', 'provider' => 'vultr', 'created_at' => now(), 'updated_at' => now()]);

        return $this->sites->create('org-1', 'web-1.org-1', 'shop-app', 'shop.example.com', 'git@github.com:acme/shop.git');
    }

    /** @param  list<string>  $trusted */
    private function fakeAttach(array $trusted, array $dbs = [], array $users = []): void
    {
        // Fakes stack and the first match wins, so each scenario starts from none.
        $this->http = new HttpFactory;
        $this->app->instance(HttpFactory::class, $this->http);
        $this->http->fake([
            self::API.'/databases/vdb-1/dbs' => fn (Request $r) => $r->method() === 'GET' ? $this->http->response(['dbs' => $dbs]) : $this->http->response(['db' => ['name' => 'shop_app']], 201),
            self::API.'/databases/vdb-1/users/*' => $this->http->response([], 204),
            self::API.'/databases/vdb-1/users' => fn (Request $r) => $r->method() === 'GET' ? $this->http->response(['users' => $users])
                : $this->http->response(['user' => ['username' => 'shop_app', 'password' => 'site-secret']], 201),
            self::API.'/databases/vdb-1' => fn (Request $r) => $r->method() === 'GET' ? $this->http->response(['database' => $this->database(['trusted_ips' => $trusted])])
                : $this->http->response(['database' => $this->database()]),
            'gw.test/*' => $this->http->response(['status' => 'succeeded', 'outcome_known' => true]),
        ]);
    }

    public function test_only_running_postgres_and_mysql_databases_not_already_here_are_offered(): void
    {
        $this->adopted();
        $this->http->fake([self::API.'/databases?*' => $this->http->response(['databases' => [
            $this->database(),
            $this->database(['id' => 'vdb-2', 'label' => 'Shop MySQL', 'database_engine' => 'mysql']),
            $this->database(['id' => 'vdb-3', 'database_engine' => 'valkey']),
            $this->database(['id' => 'vdb-4', 'status' => 'Rebuilding']),
        ]])]);

        $this->assertSame(['vdb-2'], array_column(app(VultrDatabases::class)->discover('org-1'), 'id'));
    }

    public function test_bringing_one_in_records_where_it_is_and_changes_nothing_at_vultr(): void
    {
        $record = $this->adopted();

        $this->assertSame([ResourceState::Active, 'vultr', 'legacy-pg', 'vdb-1'], [$record->state, $record->provider, $record->slug, $record->externalId]);
        $this->assertTrue(DatabaseClusters::isAdopted($record));
        $this->assertSame(['legacy.vultrdb.com', 16751], [$record->attributes['host'], $record->attributes['port']], 'The public name, not the VPC one.');
        $this->assertStringContainsString('BEGIN CERTIFICATE', $record->attributes['ca_pem']);
        $this->assertStringNotContainsString('admin-secret', (string) json_encode($record->attributes));
        $this->http->assertNotSent(fn (Request $r) => $r->method() !== 'GET');
    }

    public function test_attaching_trusts_the_server_keeps_other_addresses_and_gives_the_site_its_own_user(): void
    {
        $cluster = $this->adopted();
        $site = $this->siteOnVultr();
        $this->fakeAttach(['198.51.100.9/32']);

        $this->clusters()->attach($site, $cluster);

        $this->http->assertSent(fn (Request $r) => $r->method() === 'PUT' && $r['trusted_ips'] === ['198.51.100.9/32', '203.0.113.20']);
        $this->http->assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/users') && $r['username'] === 'shop_app');
        $env = $this->sites->env($this->sites->find('web-1.org-1', 'shop-app'));
        foreach (['DB_CONNECTION=pgsql', 'DB_HOST=legacy.vultrdb.com', 'DB_PORT=16751', 'DB_USERNAME=shop_app', 'DB_PASSWORD=site-secret'] as $line) {
            $this->assertStringContainsString($line, $env);
        }
        $this->assertStringNotContainsString('admin-secret', $env);
        $this->assertSame($cluster->id, (int) DB::table('sites')->where('id', $site->id)->value('database_cluster_id'));
    }

    public function test_a_database_open_to_every_address_is_refused_rather_than_locked_down(): void
    {
        $cluster = $this->adopted();
        $this->fakeAttach([]);

        try {
            $this->clusters()->attach($this->siteOnVultr(), $cluster);
            $this->fail('An empty list must stop it.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('accepts connections from any address', $e->getMessage());
        }
        $this->http->assertNotSent(fn (Request $r) => $r->method() !== 'GET');
    }

    public function test_attaching_never_meets_a_database_or_user_already_there(): void
    {
        $cluster = $this->adopted();
        $this->fakeAttach(['198.51.100.9/32'], users: [['username' => 'vultradmin'], ['username' => 'shop_app']]);

        try {
            $this->clusters()->attach($this->siteOnVultr(), $cluster);
            $this->fail('The existing user must stop it.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('already has a database or user called shop_app', $e->getMessage());
        }
        $this->http->assertNotSent(fn (Request $r) => in_array($r->method(), ['POST', 'DELETE'], true));
    }

    public function test_releasing_a_server_never_leaves_the_list_empty(): void
    {
        $cluster = $this->adopted();
        $site = $this->siteOnVultr();
        DB::table('sites')->where('id', $site->id)->update(['database_cluster_id' => $cluster->id]);
        $site = DB::table('sites')->find($site->id);

        $this->fakeAttach(['198.51.100.9/32', '203.0.113.20/32']);
        $this->assertSame(['legacy-pg no longer trusts 203.0.113.20'], $this->clusters()->releaseServer($site, 'web-1.org-1'));
        $this->http->assertSent(fn (Request $r) => $r->method() === 'PUT' && $r['trusted_ips'] === ['198.51.100.9/32']);

        $this->fakeAttach(['203.0.113.20']);
        $this->assertStringContainsString('still trusts 203.0.113.20', $this->clusters()->releaseServer($site, 'web-1.org-1')[0]);
        $this->http->assertNotSent(fn (Request $r) => $r->method() === 'PUT');
    }

    public function test_the_console_looks_in_vultr_and_brings_one_in(): void
    {
        $owner = User::factory()->create();
        DB::table('memberships')->insert(['user_id' => $owner->id, 'organization_id' => 'org-1', 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        $this->http->fake([
            self::API.'/databases?*' => $this->http->response(['databases' => [$this->database()]]),
            self::API.'/databases/vdb-1' => $this->http->response(['database' => $this->database()]),
        ]);

        $this->actingAs($owner)->getJson('/databases/discover')->assertOk()
            ->assertJsonPath('clusters.0.id', 'vdb-1')->assertJsonPath('clusters.0.provider', 'vultr');
        $this->actingAs($owner)->post('/databases/adopt', ['cluster' => 'vdb-1', 'provider' => 'vultr'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('vultr', DB::table('resources')->where('type', 'database_cluster')->sole()->provider);
    }
}
