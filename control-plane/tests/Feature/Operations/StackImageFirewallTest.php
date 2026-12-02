<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Lib\Audit\AuditLog;
use App\Lib\Gateway\GatewayClient;
use App\Lib\Operations\OperationRunner;
use App\Lib\Operations\Operations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A provider image with its own ufw on and only SSH let in (Vultr's Ubuntu) must not hide what the server serves. */
final class StackImageFirewallTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> the shell commands the server was sent */
    private array $shell = [];

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('organizations')->insert(['id' => 'org-1', 'name' => 'Org', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('nodes')->insert(['node_id' => 'web-1.org-1', 'organization_id' => 'org-1', 'created_at' => now(), 'updated_at' => now()]);
        $http = new HttpFactory;
        $http->fake(['gw.test/*' => function (Request $r) use ($http) {
            if ($r['kind'] === 'exec') {
                $this->shell[] = (string) ($r['args']['args'][1] ?? '');
            }

            return $http->response(['status' => 'succeeded', 'outcome_known' => true, 'detail' => ['output' => "opened\n", 'run' => ['steps' => []]]]);
        }]);
        $this->app->instance(GatewayClient::class, new GatewayClient('http://gw.test', 't', $http, new AuditLog));
        $this->app->forgetInstance(OperationRunner::class);
    }

    private function installStack(): int
    {
        $id = app(Operations::class)->create('org-1', 'stack', 'Install the stack', 'console', 'me', ['install'], nodeId: 'web-1.org-1');
        app(OperationRunner::class)->run($id);

        return $id;
    }

    public function test_with_the_panel_firewall_off_the_web_ports_are_opened_in_an_image_firewall(): void
    {
        $id = $this->installStack();

        $this->assertSame('succeeded', app(Operations::class)->find($id)->status, (string) app(Operations::class)->find($id)->log);
        $this->assertCount(1, array_filter($this->shell, fn ($c) => str_contains($c, 'ufw allow 80/tcp') && str_contains($c, 'Status: active')));
        $this->assertStringContainsString('ports 80 and 443 opened', (string) app(Operations::class)->find($id)->log);
    }

    public function test_with_the_panel_firewall_on_its_own_rules_decide(): void
    {
        DB::table('nodes')->where('node_id', 'web-1.org-1')->update(['firewall' => json_encode(['enabled' => true, 'web' => ['203.0.113.7']])]);

        $this->installStack();

        $this->assertSame([], array_values(array_filter($this->shell, fn ($c) => str_contains($c, 'ufw allow'))));
    }
}
