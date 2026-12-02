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

/** A deploy someone has given up on is stopped on its server, and fails as it would at any failed step. */
final class OperationCancelTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{node: string, kind: string}> */
    private array $sent = [];

    /** What the gateway answers a cancel_running with. */
    private array $answer = ['status' => 'succeeded', 'outcome_known' => true, 'detail' => ['stopped' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('organizations')->insert(['id' => 'org-1', 'name' => 'Org', 'created_at' => now(), 'updated_at' => now()]);
        $http = new HttpFactory;
        $http->fake(['gw.test/*' => function (Request $r) use ($http) {
            $this->sent[] = ['node' => (string) preg_replace('#.*/v1/nodes/([^/]+)/commands#', '$1', $r->url()), 'kind' => $r['kind']];

            return $http->response($this->answer);
        }]);
        $this->app->instance(GatewayClient::class, new GatewayClient('http://gw.test', 't', $http, new AuditLog));
        $this->app->forgetInstance(OperationRunner::class);
    }

    private function operation(bool $start): int
    {
        $operations = app(Operations::class);
        $id = $operations->create('org-1', 'deploy', 'Deploy shop', 'console', 'me', ['build'], nodeId: 'web-1.org-1');
        if ($start) {
            $operations->start($id);
        }

        return $id;
    }

    public function test_a_running_deploy_has_its_server_told_to_stop(): void
    {
        $id = $this->operation(start: true);

        $message = app(OperationRunner::class)->cancel($id, 'me@example.com');

        $this->assertSame('Stopped. The operation fails at the step that was running.', $message);
        $this->assertSame([['node' => 'web-1.org-1', 'kind' => 'cancel_running']], $this->sent);
        $this->assertStringContainsString('requested by me@example.com', (string) app(Operations::class)->find($id)->log);
    }

    public function test_an_agent_that_cannot_stop_a_command_is_said_so(): void
    {
        $this->answer = ['status' => 'failed', 'outcome_known' => true, 'error' => 'unknown command kind "cancel_running"'];
        $id = $this->operation(start: true);

        $this->assertStringStartsWith('Not stopped on web-1', app(OperationRunner::class)->cancel($id, 'me@example.com'));
    }

    public function test_a_queued_operation_is_failed_so_it_never_starts(): void
    {
        $id = $this->operation(start: false);

        app(OperationRunner::class)->cancel($id, 'me@example.com');

        $this->assertSame('failed', app(Operations::class)->find($id)->status);
        $this->assertSame('failed', app(OperationRunner::class)->run($id), 'A cancelled operation is not run when its job comes up.');
        $this->assertSame([], $this->sent);
    }

    public function test_a_finished_operation_cannot_be_cancelled(): void
    {
        $id = $this->operation(start: true);
        app(Operations::class)->succeed($id);

        $this->expectException(\InvalidArgumentException::class);
        app(OperationRunner::class)->cancel($id, 'me@example.com');
    }
}
