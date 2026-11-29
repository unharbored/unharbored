<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Lib\Audit\Actor;
use App\Lib\Audit\AuditLog;
use App\Lib\Dns\Spaceship;
use App\Lib\Sites\Sites;
use App\Lib\Vault\KeyManager;
use App\Lib\Vault\LocalKeyManager;
use App\Lib\Vault\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Env changes, restored env versions and DNS key changes say who and what, and never a value. */
final class AuditCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['vault.master_key' => LocalKeyManager::generateMasterKey()]);
        $this->app->forgetInstance(KeyManager::class);
        $this->app->forgetInstance(Vault::class);
    }

    public function test_an_env_change_records_who_and_which_keys_but_not_the_values(): void
    {
        $sites = new Sites($this->app->make(Vault::class), new AuditLog);
        $site = $sites->create('org-1', 'web-1.org-1', 'shop', 'shop.example.com', 'git@github.com:acme/shop.git');

        $sites->setEnv($site, $sites->customEnv($site)."MAIL_HOST=smtp.example.com\n", 'edited in the console by matt@example.com');
        $sites->setEnv($site, $sites->customEnv($site)."CACHE_STORE=redis\n", 'second change');
        $sites->restoreEnvVersion($site, 1, 'matt@example.com');

        $rows = DB::table('audit_records')->where('action', 'site.env_updated')->orderBy('sequence')->get();
        $this->assertCount(3, $rows);
        $rows = collect([$rows[0], $rows[2]])->values();
        $this->assertSame('edited in the console by matt@example.com', $rows[0]->reason);
        $this->assertSame(['MAIL_HOST'], json_decode((string) $rows[0]->metadata, true)['added']);
        $this->assertStringNotContainsString('smtp.example.com', (string) $rows[0]->metadata);
        $this->assertSame('restored version 1 by matt@example.com', $rows[1]->reason);
        $this->assertSame(['CACHE_STORE'], json_decode((string) $rows[1]->metadata, true)['removed']);
    }

    public function test_dns_key_changes_name_the_person(): void
    {
        $http = new HttpFactory;
        $http->fake(['*' => $http->response(['items' => [], 'total' => 0])]);
        $this->app->instance(HttpFactory::class, $http);
        $this->app->forgetInstance(Spaceship::class);
        $dns = $this->app->make(Spaceship::class);
        $matt = Actor::user('7', 'matt@example.com');

        $dns->connect('org-1', 'example.com', 'k', 's', $matt);
        $dns->setDomains('org-1', 'example.com, example.org', $matt);
        $dns->disconnect('org-1', $matt);

        $rows = DB::table('audit_records')->whereIn('action', ['dns.connected', 'dns.domains_changed', 'dns.disconnected'])->get();
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertSame('matt@example.com', $row->actor_label, $row->action);
        }
    }
}
