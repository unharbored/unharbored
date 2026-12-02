<?php

declare(strict_types=1);

namespace Tests\Feature\GitHub;

use App\Lib\Audit\AuditLog;
use App\Lib\GitHub\GitHub;
use App\Lib\Operations\OperationRunner;
use App\Lib\Operations\Operations;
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
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use stdClass;
use Tests\TestCase;

/**
 * GitHub works the way Forge does: one OAuth app for the instance, and a team connects its own account. The lines held
 * here: a connection belongs to the team that started it and only to the person who started it, the token stays on the
 * control plane (servers get a read-only deploy key), the deploy key and webhook are put on the repository, and a
 * webhook only counts when it is signed with the application's own secret.
 */
final class GitHubConnectionTest extends TestCase
{
    use RefreshDatabase;

    private HttpFactory $http;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['vault.master_key' => LocalKeyManager::generateMasterKey(), 'app.url' => 'https://cp.example.com',
            'control_plane.github_client_id' => 'Iv1.client', 'control_plane.github_client_secret' => 'shh']);
        $this->app->forgetInstance(KeyManager::class);
        $this->app->forgetInstance(Vault::class);
        $this->http = new HttpFactory;
        $this->app->instance(HttpFactory::class, $this->http);
        $this->app->forgetInstance(GitHub::class);

        DB::table('organizations')->insert(['id' => 'org-1', 'name' => 'Org', 'created_at' => now(), 'updated_at' => now()]);
        $this->user = User::factory()->create();
        DB::table('memberships')->insert(['user_id' => $this->user->id, 'organization_id' => 'org-1', 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function github(): GitHub
    {
        return new GitHub($this->http, $this->app->make(Vault::class), new AuditLog);
    }

    private function sites(): Sites
    {
        return new Sites($this->app->make(Vault::class), new AuditLog);
    }

    private function connect(): void
    {
        $this->http->fake([
            'github.com/login/oauth/access_token' => $this->http->response(['access_token' => 'gho_abc'], 200),
            'api.github.com/user' => $this->http->response(['login' => 'acme-dev'], 200),
        ]);
        $url = $this->github()->authorizeUrl('org-1', (int) $this->user->id, 'https://cp.example.com/github/callback');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->github()->complete($query['state'], 'code123', (int) $this->user->id);
    }

    private function site(): stdClass
    {
        $site = $this->sites()->create('org-1', 'web-1.org-1', 'demo', 'demo.example.com', 'git@github.com:Acme/Demo.git', 'main');
        DB::table('sites')->where('id', $site->id)->update(['deploy_key_public' => 'ssh-ed25519 AAAAtest demo']);

        return DB::table('sites')->find($site->id);
    }

    private function hook(stdClass $site, array $payload, string $event = 'push', ?string $secret = null): TestResponse
    {
        $secret ??= $this->sites()->webhookSecret($site);
        $body = (string) json_encode($payload);

        return $this->call('POST', "/api/git/hook/{$site->id}/{$this->sites()->webhookSecret($site)}", [], [], [], [
            'HTTP_X_GITHUB_EVENT' => $event,
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    // ------------------------------------------------------------- connecting

    public function test_connecting_sends_the_person_to_github_asking_for_repo_access_with_a_state(): void
    {
        $this->actingAs($this->user)->get('/account/github/connect')->assertRedirectContains('https://github.com/login/oauth/authorize?client_id=Iv1.client');
    }

    public function test_an_instance_with_no_oauth_app_says_so_instead_of_redirecting(): void
    {
        config(['control_plane.github_client_id' => '']);

        $this->actingAs($this->user)->get('/account/github/connect')->assertRedirect('/account?tab=github')->assertSessionHasErrors('github');
    }

    public function test_the_token_goes_to_the_vault_and_the_login_is_recorded(): void
    {
        $this->connect();

        $this->assertSame('gho_abc', $this->app->make(Vault::class)->get('org-1', 'github:oauth_token'));
        $this->assertSame('acme-dev', DB::table('github_connections')->where('organization_id', 'org-1')->value('login'));
        $this->assertSame(1, DB::table('audit_records')->where('action', 'github.connected')->count());
        $this->assertStringNotContainsString('gho_abc', (string) json_encode(DB::table('audit_records')->get()), 'The token is never in the audit log.');
    }

    public function test_a_state_works_once_and_only_for_the_person_who_started_it(): void
    {
        $this->http->fake(['*' => $this->http->response(['access_token' => 'gho_abc', 'login' => 'acme-dev'], 200)]);
        $url = $this->github()->authorizeUrl('org-1', (int) $this->user->id, 'https://cp.example.com/github/callback');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        try {
            $this->github()->complete($query['state'], 'c', (int) $this->user->id + 1);
            $this->fail('Another person completed it.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('expired or was already used', $e->getMessage());
        }
        // Trying it used it up, so the owner of the link cannot be led into a connection someone else prepared either.
        $this->expectException(\RuntimeException::class);
        $this->github()->complete($query['state'], 'c', (int) $this->user->id);
    }

    public function test_the_callback_connects_and_returns_to_the_github_tab(): void
    {
        $this->http->fake([
            'github.com/login/oauth/access_token' => $this->http->response(['access_token' => 'gho_abc'], 200),
            'api.github.com/user' => $this->http->response(['login' => 'acme-dev'], 200),
        ]);
        $state = 'a-state';
        Cache::put(GitHub::stateKey($state), ['organization' => 'org-1', 'user' => $this->user->id], 600);

        $this->actingAs($this->user)->get("/github/callback?code=c1&state={$state}")->assertRedirect('/account?tab=github')->assertSessionHas('status');

        $this->assertTrue($this->github()->connected('org-1'));
    }

    public function test_a_bad_state_is_refused_without_connecting(): void
    {
        $this->actingAs($this->user)->get('/github/callback?code=c1&state=nope')->assertRedirect('/account?tab=github')->assertSessionHasErrors('github');

        $this->assertFalse($this->github()->connected('org-1'));
    }

    public function test_disconnecting_forgets_the_token_and_keeps_what_is_already_deployed(): void
    {
        $this->connect();
        $this->http->fake(['api.github.com/applications/*' => $this->http->response('', 204)]);
        $site = $this->site();

        $this->actingAs($this->user)->delete('/account/github')->assertRedirect('/account?tab=github');

        $this->assertFalse($this->github()->connected('org-1'));
        $this->assertNull($this->app->make(Vault::class)->get('org-1', 'github:oauth_token'));
        $this->assertNotNull(DB::table('sites')->find($site->id), 'The application stays.');
    }

    public function test_disconnecting_revokes_only_this_teams_token_not_every_token_the_person_gave_the_app(): void
    {
        $this->connect();
        $this->http->fake(['api.github.com/applications/*' => $this->http->response('', 204)]);

        $this->actingAs($this->user)->delete('/account/github');

        $this->http->assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/applications/Iv1.client/token') && $r['access_token'] === 'gho_abc');
        $this->http->assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/grant'));
    }

    public function test_a_token_github_no_longer_accepts_says_to_connect_again(): void
    {
        $this->connect();
        $this->http->fake(['api.github.com/user/repos*' => $this->http->response(['message' => 'Bad credentials'], 401)]);

        $this->expectExceptionMessage('GitHub no longer accepts this team\'s connection');
        $this->github()->repositories('org-1');
    }

    public function test_the_account_tab_shows_who_is_connected(): void
    {
        $this->connect();

        $this->actingAs($this->user)->get('/account?tab=github')->assertInertia(fn ($page) => $page->where('github.login', 'acme-dev')->where('github.configured', true));
    }

    // -------------------------------------------------------------- repositories

    public function test_repositories_are_the_connected_accounts_most_recent_first_and_use_its_token(): void
    {
        $this->connect();
        $this->http->fake(['api.github.com/user/repos*' => $this->http->response([
            ['full_name' => 'acme/shop', 'pushed_at' => '2026-12-01T10:00:00Z', 'default_branch' => 'main', 'private' => true],
        ], 200)]);

        $repos = $this->github()->repositories('org-1');

        $this->assertSame(['acme/shop'], array_column($repos, 'full_name'));
        $this->http->assertSent(fn (Request $r) => str_contains($r->url(), '/user/repos') && $r['sort'] === 'pushed' && $r->hasHeader('Authorization', 'Bearer gho_abc'));
    }

    public function test_one_team_cannot_read_with_another_teams_connection(): void
    {
        $this->connect();
        DB::table('organizations')->insert(['id' => 'org-2', 'name' => 'Other', 'created_at' => now(), 'updated_at' => now()]);

        $this->expectExceptionMessage('GitHub is not connected');
        $this->github()->repositories('org-2');
    }

    public function test_a_team_that_is_not_connected_cannot_read_anything(): void
    {
        $this->assertFalse($this->github()->canRead('org-1', 'acme/shop'));
    }

    // ------------------------------------------------------- deploy key and hook

    public function test_the_deploy_key_is_added_read_only_and_the_webhook_is_signed_with_the_applications_secret(): void
    {
        $this->connect();
        $this->http->fake([
            'api.github.com/repos/Acme/Demo/keys' => $this->http->response(['id' => 1], 201),
            'api.github.com/repos/Acme/Demo/hooks*' => fn (Request $r) => $r->method() === 'GET' ? $this->http->response([], 200) : $this->http->response(['id' => 2], 201),
        ]);
        $site = $this->site();

        $result = $this->sites()->addToGitHub($site);

        $this->assertSame(['key' => null, 'hook' => null], $result);
        $this->http->assertSent(fn (Request $r) => str_ends_with($r->url(), '/keys') && $r['read_only'] === true && $r['key'] === 'ssh-ed25519 AAAAtest demo');
        $this->http->assertSent(fn (Request $r) => str_ends_with($r->url(), '/hooks') && $r->method() === 'POST'
            && $r['config']['secret'] === $this->sites()->webhookSecret($site) && $r['config']['url'] === $this->sites()->hookUrl($site)
            && $r['events'] === ['push', 'pull_request']);
    }

    public function test_without_admin_on_the_repository_the_key_is_left_to_add_by_hand(): void
    {
        $this->connect();
        $this->http->fake(['api.github.com/repos/Acme/Demo/keys' => $this->http->response(['message' => 'Not Found'], 404)]);

        $result = $this->sites()->addToGitHub($this->site());

        $this->assertStringContainsString('needs admin access', (string) $result['key']);
    }

    public function test_a_key_already_on_the_repository_is_fine(): void
    {
        $this->connect();
        $this->http->fake([
            'api.github.com/repos/Acme/Demo/keys' => $this->http->response(['message' => 'Validation Failed', 'errors' => [['message' => 'key is already in use']]], 422),
        ]);
        $site = $this->site();
        $this->http->fake(['api.github.com/repos/Acme/Demo/hooks*' => $this->http->response([['config' => ['url' => $this->sites()->hookUrl($site)]]], 200)]);

        $this->assertSame(['key' => null, 'hook' => null], $this->sites()->addToGitHub($site));
    }

    public function test_the_source_settings_button_puts_the_key_and_webhook_on_github(): void
    {
        $this->connect();
        $this->http->fake([
            'api.github.com/repos/Acme/Demo/keys' => $this->http->response(['id' => 1], 201),
            'api.github.com/repos/Acme/Demo/hooks*' => fn (Request $r) => $r->method() === 'GET' ? $this->http->response([], 200) : $this->http->response(['id' => 2], 201),
        ]);
        $site = $this->site();

        $this->actingAs($this->user)->post("/site/settings/{$site->id}/github")->assertSessionHasNoErrors();
    }

    // ------------------------------------------------------------------ webhooks

    public function test_a_signed_push_to_the_deployed_branch_deploys_that_application(): void
    {
        Queue::fake();
        $site = $this->site();
        DB::table('sites')->where('id', $site->id)->update(['push_to_deploy' => true]);
        $site = DB::table('sites')->find($site->id);

        $this->hook($site, ['ref' => 'refs/heads/main', 'after' => str_repeat('a', 40), 'repository' => ['full_name' => 'Acme/Demo']])->assertStatus(202);

        $this->assertSame(1, DB::table('operations')->where('kind', 'deploy')->count());
    }

    public function test_a_push_signed_with_the_wrong_secret_does_nothing(): void
    {
        Queue::fake();
        $site = $this->site();
        DB::table('sites')->where('id', $site->id)->update(['push_to_deploy' => true]);

        $this->hook(DB::table('sites')->find($site->id), ['ref' => 'refs/heads/main', 'after' => str_repeat('a', 40)], 'push', 'not-the-secret')->assertOk();

        $this->assertSame(0, DB::table('operations')->where('kind', 'deploy')->count());
    }

    public function test_a_pull_request_with_a_wrong_signature_makes_no_preview(): void
    {
        $site = $this->site();

        $response = $this->hook($site, ['action' => 'opened', 'number' => 3, 'pull_request' => ['number' => 3, 'head' => ['ref' => 'f', 'repo' => ['full_name' => 'Acme/Demo']], 'base' => ['ref' => 'main', 'repo' => ['full_name' => 'Acme/Demo']]]], 'pull_request', 'not-the-secret');

        $response->assertOk()->assertJson(['ignored' => 'its signature was wrong']);
        $this->assertSame(0, DB::table('sites')->whereNotNull('parent_site_id')->count());
    }

    // ------------------------------------------------------------ the access step

    public function test_creating_an_application_adds_the_key_and_webhook_when_the_team_is_connected(): void
    {
        Queue::fake();
        $this->connect();
        $this->http->fake([
            'api.github.com/repos/Acme/Demo/keys' => $this->http->response(['id' => 1], 201),
            'api.github.com/repos/Acme/Demo/hooks*' => fn (Request $r) => $r->method() === 'GET' ? $this->http->response([], 200) : $this->http->response(['id' => 2], 201),
        ]);
        $site = $this->site();
        $id = app(Operations::class)->create('org-1', 'app_create', 'Create demo', 'console', 'me', ['access', 'deploy'], $site->id, meta: ['done' => [], 'children' => [], 'steps' => ['access', 'deploy']]);

        app(OperationRunner::class)->run($id);

        $this->http->assertSent(fn (Request $r) => str_ends_with($r->url(), '/keys'));
        $this->assertTrue(json_decode((string) DB::table('operations')->find($id)->meta, true)['github_tried']);
    }
}
