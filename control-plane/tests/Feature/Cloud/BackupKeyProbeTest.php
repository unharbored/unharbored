<?php

declare(strict_types=1);

namespace Tests\Feature\Cloud;

use App\Lib\Alerts\Alerts;
use App\Lib\Audit\AuditLog;
use App\Lib\Cloud\CredentialStore;
use App\Lib\Cloud\Spaces;
use App\Lib\Gateway\GatewayClient;
use App\Lib\Resources\ResourceManager;
use App\Lib\Resources\ResourceState;
use App\Lib\Sites\Sites;
use App\Lib\Vault\KeyManager;
use App\Lib\Vault\LocalKeyManager;
use App\Lib\Vault\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The off-box backup key should only write: the probe asks the bucket to delete a name no backup has, and a key
 * that is allowed to is reported.
 */
final class BackupKeyProbeTest extends TestCase
{
    use RefreshDatabase;

    private HttpFactory $http;

    private int $deleteStatus = 204;

    private string $lockBody = '';

    /** @var list<Request> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['vault.master_key' => LocalKeyManager::generateMasterKey()]);
        $this->app->forgetInstance(KeyManager::class);
        $this->app->forgetInstance(Vault::class);
        Cache::flush();
        $this->http = new HttpFactory;
        $this->http->fake(function (Request $r) {
            if (str_contains($r->url(), 'gw.test')) {
                return $this->http->response(['nodes' => []]);
            }
            $this->sent[] = $r;
            if ($r->method() === 'DELETE') {
                return $this->http->response('', $this->deleteStatus);
            }

            return $this->http->response($this->lockBody, $this->lockBody === '' ? 403 : 200);
        });
        $this->app->instance(HttpFactory::class, $this->http);
        $this->app->instance(GatewayClient::class, new GatewayClient('http://gw.test', 't', $this->http, new AuditLog));
        DB::table('organizations')->insert(['id' => 'org-1', 'name' => 'Org', 'created_at' => now(), 'updated_at' => now()]);
        $vault = $this->app->make(Vault::class);
        $resources = new ResourceManager(new AuditLog);
        $r = $resources->declare('org-1', 'backup_bucket', 'control-plane', ['region' => 'sfo3', 'bucket' => 'cm-backups-test', 'key_id' => 'AKB']);
        $r = $resources->transition($r, ResourceState::Provisioning, reason: 't');
        $resources->transition($r, ResourceState::Active, reason: 't');
        $vault->put('org-1', Spaces::BACKUP_SECRET, 'secret', ['bucket' => 'cm-backups-test']);
        $credentials = new CredentialStore($vault, $this->http, Cache::store('array'), new AuditLog);
        $this->app->instance(Spaces::class, new Spaces($credentials, $resources, new Sites($vault, new AuditLog), new AuditLog, $this->http, $vault));
    }

    /** @return list<Request> */
    private function deletes(): array
    {
        return array_values(array_filter($this->sent, fn ($r) => $r->method() === 'DELETE'));
    }

    public function test_a_key_that_can_delete_opens_a_warning_after_a_probe_on_a_name_no_backup_has(): void
    {
        $changes = $this->app->make(Alerts::class)->check('org-1');

        $this->assertContains('opened: The backup key can delete backups', $changes);
        $this->assertCount(1, $this->deletes());
        $this->assertMatchesRegularExpression('#/cm-backups-test/cm-write-check-[0-9a-f]{24}\?#', $this->deletes()[0]->url());
    }

    public function test_a_refused_delete_is_the_good_answer(): void
    {
        $this->deleteStatus = 403;

        $this->assertSame([], $this->app->make(Alerts::class)->check('org-1'));
    }

    public function test_object_lock_means_a_delete_cannot_wipe_anything(): void
    {
        $this->lockBody = '<ObjectLockConfiguration><ObjectLockEnabled>Enabled</ObjectLockEnabled></ObjectLockConfiguration>';

        $this->assertSame([], $this->app->make(Alerts::class)->check('org-1'));
    }

    public function test_the_probe_runs_once_a_day_and_an_odd_answer_is_not_a_warning(): void
    {
        $alerts = $this->app->make(Alerts::class);
        $alerts->check('org-1');
        $alerts->check('org-1');
        $this->assertCount(1, $this->deletes());

        Cache::flush();
        DB::table('alerts')->delete();
        $this->deleteStatus = 500;
        $this->assertSame([], $alerts->check('org-1'));
    }
}
