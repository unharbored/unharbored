<?php

declare(strict_types=1);

namespace App\Lib\GitHub;

use App\Lib\Audit\Actor;
use App\Lib\Audit\AuditLog;
use App\Lib\Vault\Vault;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;

/**
 * A team's connection to GitHub, the way Forge does it. The instance has one OAuth app (GITHUB_CLIENT_ID and
 * GITHUB_CLIENT_SECRET); a team presses "Connect GitHub", authorises it, and its token is kept in the team's vault.
 * The token only ever stays on the control plane: it lists the repositories and branches the person can see, and it
 * adds a read-only deploy key and a push webhook to a repository. Servers fetch code with the deploy key, never
 * with the token, so what a server holds can read one repository and nothing else.
 *
 * Each team's token is its own person's access, so one team can never see another team's repositories.
 */
final class GitHub
{
    private const API = 'https://api.github.com';

    private const STATE_TTL_SECONDS = 600;

    /** GitHub's scope for private repositories, their deploy keys and their webhooks. There is no narrower one. */
    private const SCOPE = 'repo';

    public function __construct(
        private readonly HttpFactory $http,
        private readonly Vault $vault,
        private readonly AuditLog $audit,
    ) {}

    /** Whether this instance has an OAuth app, so a team can connect at all. */
    public static function configured(): bool
    {
        return (string) config('control_plane.github_client_id') !== '' && (string) config('control_plane.github_client_secret') !== '';
    }

    public function find(string $organizationId): ?stdClass
    {
        return DB::table('github_connections')->where('organization_id', $organizationId)->first();
    }

    public function connected(string $organizationId): bool
    {
        return $this->find($organizationId) !== null;
    }

    /** Where to send the browser to authorise: GitHub, with a state that is good once and ties the answer to this team. */
    public function authorizeUrl(string $organizationId, int $userId, string $callback): string
    {
        $state = bin2hex(random_bytes(24));
        Cache::put(self::stateKey($state), ['organization' => $organizationId, 'user' => $userId], self::STATE_TTL_SECONDS);

        return 'https://github.com/login/oauth/authorize?'.http_build_query([
            'client_id' => (string) config('control_plane.github_client_id'),
            'redirect_uri' => $callback,
            'scope' => self::SCOPE,
            'state' => $state,
            'allow_signup' => 'false',
        ]);
    }

    /**
     * Finishes the connection: trades the single-use code for the person's token, and keeps it. The state must be
     * the one made for this signed-in user, so a link someone else started cannot connect their GitHub to your team.
     *
     * @return string the organisation connected
     */
    public function complete(string $state, string $code, int $userId): string
    {
        $pending = Cache::pull(self::stateKey($state));
        if (! is_array($pending) || (int) $pending['user'] !== $userId) {
            throw new RuntimeException('This link has expired or was already used. Connect GitHub again.');
        }
        $organizationId = (string) $pending['organization'];

        $response = $this->http->acceptJson()->timeout(20)->asForm()->post('https://github.com/login/oauth/access_token', [
            'client_id' => (string) config('control_plane.github_client_id'),
            'client_secret' => (string) config('control_plane.github_client_secret'),
            'code' => $code,
        ]);
        $token = (string) $response->json('access_token');
        if (! $response->successful() || $token === '') {
            throw new RuntimeException('GitHub did not accept the sign-in: '.($response->json('error_description') ?? 'no detail').'.');
        }

        $user = $this->http->acceptJson()->withToken($token)->timeout(20)->get(self::API.'/user');
        if (! $user->successful()) {
            throw new RuntimeException('GitHub would not say who signed in.');
        }

        $this->vault->put($organizationId, 'github:oauth_token', $token);
        DB::table('github_connections')->updateOrInsert(['organization_id' => $organizationId], [
            'login' => (string) $user->json('login'), 'connected_by' => $userId, 'updated_at' => now(), 'created_at' => now(),
        ]);
        $this->audit->record($organizationId, Actor::system('github'), 'github.connected', resourceType: 'github', resourceId: (string) $user->json('login'));

        return $organizationId;
    }

    /**
     * Forgets the token, and tells GitHub to revoke that one token. Not the grant: revoking the grant ends every token the person
     * gave this app, so disconnecting one team would break each other team they connected. Deploy keys and webhooks already on
     * repositories are left, and keep working.
     */
    public function disconnect(string $organizationId, Actor $by): void
    {
        $connection = $this->find($organizationId);
        if ($connection === null) {
            return;
        }
        $token = $this->vault->get($organizationId, 'github:oauth_token');
        if ($token !== null && self::configured()) {
            try {
                $this->http->acceptJson()->withBasicAuth((string) config('control_plane.github_client_id'), (string) config('control_plane.github_client_secret'))
                    ->timeout(15)->send('DELETE', self::API.'/applications/'.config('control_plane.github_client_id').'/token', ['json' => ['access_token' => $token]]);
            } catch (\Throwable) {
                // Forgetting it here is what matters; GitHub's list of authorised apps can be cleared by hand.
            }
        }
        $this->vault->forget($organizationId, 'github:oauth_token');
        DB::table('github_connections')->where('organization_id', $organizationId)->delete();
        $this->audit->record($organizationId, $by, 'github.disconnected', resourceType: 'github', resourceId: (string) $connection->login);
    }

    public static function stateKey(string $state): string
    {
        return 'github-connect:'.hash('sha256', $state);
    }

    /**
     * Every repository the person can read, most recently pushed first.
     *
     * @return list<array{full_name: string, pushed_at: ?string, default_branch: string, private: bool}>
     */
    public function repositories(string $organizationId): array
    {
        $http = $this->api($organizationId);
        $out = [];
        for ($page = 1; $page <= 10; $page++) {
            $repos = $http->get(self::API.'/user/repos', ['per_page' => 100, 'page' => $page, 'sort' => 'pushed', 'affiliation' => 'owner,collaborator,organization_member'])->throw()->json() ?? [];
            foreach ($repos as $r) {
                $out[] = ['full_name' => (string) $r['full_name'], 'pushed_at' => $r['pushed_at'] ?? null,
                    'default_branch' => (string) ($r['default_branch'] ?? 'main'), 'private' => (bool) ($r['private'] ?? false)];
            }
            if (count($repos) < 100) {
                break;
            }
        }

        return $out;
    }

    /** Whether the connected account can read this repository. */
    public function canRead(string $organizationId, string $fullName): bool
    {
        try {
            return $this->api($organizationId)->get(self::API."/repos/{$fullName}")->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<string> The repository's branches, its default first. */
    public function branches(string $organizationId, string $fullName): array
    {
        $http = $this->api($organizationId);
        $default = (string) $http->get(self::API."/repos/{$fullName}")->throw()->json('default_branch');
        $names = array_column($http->get(self::API."/repos/{$fullName}/branches", ['per_page' => 100])->throw()->json() ?? [], 'name');

        return array_values(array_unique([$default, ...$names]));
    }

    /**
     * What a branch holds, read from its composer.json, package.json and
     * .env.example: enough to fill in a new application's settings.
     *
     * @return array{framework: ?string, php: ?string, frontend: ?string, env: array<string, string>}
     */
    public function detect(string $organizationId, string $fullName, string $branch, string $dir = ''): array
    {
        $read = $this->reader($organizationId, $fullName, $branch);

        return self::summarise($dir === '' ? $read : fn (string $file): ?string => $read("{$dir}/{$file}"));
    }

    /**
     * A way to read one file of a branch.
     *
     * @return callable(string): ?string
     */
    public function reader(string $organizationId, string $fullName, string $branch): callable
    {
        $http = $this->api($organizationId);

        return function (string $path) use ($http, $fullName, $branch): ?string {
            $response = $http->get(self::API."/repos/{$fullName}/contents/{$path}", ['ref' => $branch]);

            return $response->successful() ? base64_decode((string) $response->json('content'), false) ?: null : null;
        };
    }

    /**
     * Every file path on a branch, in one call. A very large repository is cut off by GitHub; what
     * came back is still returned.
     *
     * @return list<string>
     */
    public function paths(string $organizationId, string $fullName, string $branch): array
    {
        $response = $this->api($organizationId)->get(self::API."/repos/{$fullName}/git/trees/".rawurlencode($branch), ['recursive' => 1]);

        return $this->blobPaths($response->successful() ? (array) $response->json('tree') : []);
    }

    /**
     * The same for a public repository, with no login. Null when GitHub will not say (its limit for
     * callers with no login is low).
     *
     * @return list<string>|null
     */
    public function publicPaths(string $fullName, string $branch): ?array
    {
        $response = $this->http->acceptJson()->timeout(15)->get(self::API."/repos/{$fullName}/git/trees/".rawurlencode($branch), ['recursive' => 1]);

        return $response->successful() ? $this->blobPaths((array) $response->json('tree')) : null;
    }

    /**
     * Puts the application's read-only deploy key on the repository, so the server can clone it. Already there is fine.
     * Needs admin on the repository: when the person has less, the reason comes back and the key is shown to add by hand.
     *
     * @return string|null why it could not be added, or null when the key is on the repository
     */
    public function addDeployKey(string $organizationId, string $fullName, string $title, string $publicKey): ?string
    {
        $response = $this->api($organizationId)->post(self::API."/repos/{$fullName}/keys", ['title' => $title, 'key' => trim($publicKey), 'read_only' => true]);
        if ($response->successful()) {
            $this->audit->record($organizationId, Actor::system('github'), 'github.deploy_key_added', resourceType: 'repository', resourceId: $fullName);

            return null;
        }
        if ($response->status() === 422 && str_contains(strtolower((string) $response->body()), 'already in use')) {
            return null;
        }

        return $this->why($response->status(), $fullName, 'add a deploy key to');
    }

    /**
     * A webhook for pushes and pull requests, signed with the application's own secret. One already pointing at this
     * address is left alone.
     *
     * @return string|null why it could not be made, or null when the webhook is there
     */
    public function addWebhook(string $organizationId, string $fullName, string $url, string $secret): ?string
    {
        $http = $this->api($organizationId);
        $existing = $http->get(self::API."/repos/{$fullName}/hooks", ['per_page' => 100]);
        if ($existing->successful() && collect($existing->json())->contains(fn ($h) => ($h['config']['url'] ?? null) === $url)) {
            return null;
        }
        $response = $http->post(self::API."/repos/{$fullName}/hooks", [
            'name' => 'web', 'active' => true, 'events' => ['push', 'pull_request'],
            'config' => ['url' => $url, 'content_type' => 'json', 'secret' => $secret, 'insecure_ssl' => '0'],
        ]);
        if ($response->successful()) {
            $this->audit->record($organizationId, Actor::system('github'), 'github.webhook_added', resourceType: 'repository', resourceId: $fullName);

            return null;
        }

        return $this->why($response->status(), $fullName, 'add a webhook to');
    }

    private function why(int $status, string $fullName, string $doing): string
    {
        return match ($status) {
            404, 403 => "GitHub would not let your account {$doing} {$fullName}: it needs admin access to the repository.",
            default => "GitHub would not {$doing} {$fullName} ({$status}).",
        };
    }

    /** A request to GitHub as the team's connected person. */
    private function api(string $organizationId): PendingRequest
    {
        $token = $this->vault->get($organizationId, 'github:oauth_token')
            ?? throw new RuntimeException('GitHub is not connected. Connect it on the Account page, GitHub tab.');

        // A 401 is the token, not the request: revoked on GitHub, or pushed out by newer ones (GitHub keeps ten per person and app).
        return $this->http->acceptJson()->withToken($token)->timeout(20)->throwIf(
            fn ($response) => $response->status() === 401,
            fn () => throw new RuntimeException('GitHub no longer accepts this team\'s connection: it was revoked or replaced on GitHub. Disconnect GitHub on the Account page, GitHub tab, and connect it again.'),
        );
    }

    /** @param list<array<string, mixed>> $tree @return list<string> */
    private function blobPaths(array $tree): array
    {
        return array_values(array_map(fn ($e) => (string) $e['path'], array_filter($tree, fn ($e) => ($e['type'] ?? null) === 'blob')));
    }

    /**
     * What a repository holds, from a way of reading its files: the same for a
     * GitHub App repository and for any public one.
     *
     * @param  callable(string): ?string  $read
     * @return array{framework: ?string, php: ?string, frontend: ?string, env: array<string, string>}
     */
    public static function summarise(callable $read): array
    {
        $composer = json_decode((string) $read('composer.json'), true) ?: [];
        $package = json_decode((string) $read('package.json'), true) ?: [];
        $require = $composer['require'] ?? [];
        $framework = match (true) {
            isset($require['laravel/framework']) => 'Laravel '.preg_replace('/^[^0-9]*/', '', (string) $require['laravel/framework']),
            isset($require['symfony/framework-bundle']) => 'Symfony',
            $composer !== [] => 'PHP',
            default => null,
        };
        $deps = ($package['dependencies'] ?? []) + ($package['devDependencies'] ?? []);
        $frontend = isset($package['scripts']['build']) ? (isset($deps['vite']) ? 'Vite' : 'npm').' · npm run build' : null;

        $env = [];
        foreach (preg_split('/\R/', (string) $read('.env.example')) as $line) {
            if (preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/', trim($line), $m)) {
                $env[$m[1]] = trim($m[2], "\"'");
            }
        }

        return ['framework' => $framework, 'php' => isset($require['php']) ? (string) $require['php'] : null, 'frontend' => $frontend, 'env' => $env];
    }

    /**
     * owner/repo from git@github.com:owner/repo.git.
     */
    public static function fullName(string $repository): string
    {
        if (! preg_match('#^git@github\.com:([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+?)(\.git)?$#', $repository, $m)) {
            throw new RuntimeException("Not a GitHub repository: {$repository}");
        }

        return $m[1];
    }
}
