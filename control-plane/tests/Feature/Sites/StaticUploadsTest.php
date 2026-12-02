<?php

declare(strict_types=1);

namespace Tests\Feature\Sites;

use App\Lib\Audit\AuditLog;
use App\Lib\Gateway\GatewayClient;
use App\Lib\GitHub\GitHubApp;
use App\Lib\Operations\OperationRunner;
use App\Lib\Sites\Deployer;
use App\Lib\Sites\Runtimes;
use App\Lib\Sites\Sites;
use App\Lib\Sites\StaticPacker;
use App\Lib\Sites\StaticVersions;
use App\Lib\Vault\KeyManager;
use App\Lib\Vault\LocalKeyManager;
use App\Lib\Vault\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\TestCase;
use ZipArchive;

/**
 * Static sites from pasted or uploaded files: what the packer accepts and refuses, and how
 * a saved version is deployed.
 */
final class StaticUploadsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{kind: string, spec: array<string, mixed>}> */
    private array $calls = [];

    private HttpFactory $http;

    /** @var list<string> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['vault.master_key' => LocalKeyManager::generateMasterKey()]);
        $this->app->forgetInstance(KeyManager::class);
        $this->app->forgetInstance(Vault::class);
        DB::table('nodes')->insert(['node_id' => 'web-1.org-1', 'organization_id' => 'org-1', 'created_at' => now(), 'updated_at' => now()]);

        $this->http = new HttpFactory;
        $this->http->fake(['gw.test/*' => function (Request $r) {
            $this->calls[] = ['kind' => $r['kind'], 'spec' => $r['args']['spec'] ?? []];

            return $this->http->response(['status' => 'succeeded', 'outcome_known' => true, 'detail' => ['output' => '', 'current' => 'older', 'deleted' => []]]);
        }]);
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    private function sites(): Sites
    {
        return new Sites($this->app->make(Vault::class), new AuditLog);
    }

    private function deployer(): Deployer
    {
        return new Deployer($this->sites(), new GatewayClient('http://gw.test', 't', $this->http, new AuditLog), new AuditLog,
            new GitHubApp($this->http, $this->app->make(Vault::class), new AuditLog));
    }

    private function uploadSite(): stdClass
    {
        $site = $this->sites()->create('org-1', 'web-1.org-1', 'brochure', 'brochure.example.com', 'https://github.com/acme/brochure.git');
        $site = $this->sites()->setRuntime($site, 'static', []);
        DB::table('sites')->where('id', $site->id)->update(['source' => 'upload', 'repository' => null, 'deploy_key_public' => null]);

        return DB::table('sites')->find($site->id);
    }

    /** @param array<string, string> $files */
    private function pack(array $files, ?StaticPacker $packer = null): array
    {
        $packed = ($packer ?? new StaticPacker)->packFiles($files);
        $this->cleanup[] = $packed['path'];

        return $packed;
    }

    /** @return array<string, array<string, mixed>> */
    private function steps(string $recipe): array
    {
        foreach ($this->calls as $c) {
            if (($c['spec']['name'] ?? '') === $recipe) {
                return array_column($c['spec']['steps'], null, 'id');
            }
        }

        return [];
    }

    private function refused(array $files, string $message, ?StaticPacker $packer = null): void
    {
        try {
            $this->pack($files, $packer);
            $this->fail('Expected a refusal containing: '.$message);
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    // ---- the packer -------------------------------------------------------------------------

    public function test_good_files_become_a_tarball_the_server_can_extract_with_its_checksum_recorded(): void
    {
        $packed = $this->pack(['index.html' => '<h1>hi</h1>', 'js/app.js' => 'console.log(1)', 'css/site.css' => 'a{}']);

        $this->assertSame([3, 11 + 14 + 3, []], [$packed['files'], $packed['size'], $packed['warnings']]);
        $this->assertSame(hash_file('sha256', $packed['path']), $packed['sha256']);

        $out = sys_get_temp_dir().'/static-test-'.uniqid();
        mkdir($out);
        exec('tar -xzf '.escapeshellarg($packed['path']).' -C '.escapeshellarg($out).' 2>&1', $lines, $code);
        $this->assertSame(0, $code, implode("\n", $lines));
        $this->assertSame('console.log(1)', file_get_contents("{$out}/js/app.js"));
        $this->assertSame('<h1>hi</h1>', file_get_contents("{$out}/index.html"));
        exec('rm -rf '.escapeshellarg($out));
    }

    public function test_the_tarball_has_only_plain_files_owned_by_root(): void
    {
        $packed = $this->pack(['index.html' => 'x', 'a/b.txt' => 'y']);

        exec('tar -tvzf '.escapeshellarg($packed['path']), $lines);
        foreach ($lines as $line) {
            $this->assertMatchesRegularExpression('/^-rw-r--r--\s+\d+ root\s+root /', $line);
        }
        $this->assertCount(2, $lines);
    }

    public function test_a_missing_index_and_a_file_that_looks_like_a_key_are_warned_about_not_refused(): void
    {
        $packed = $this->pack(['page.html' => 'x', 'notes.txt' => 'key AKIAABCDEFGHIJKLMNOP and dop_v1_'.str_repeat('a', 30)]);

        $this->assertCount(2, $packed['warnings']);
        $this->assertStringContainsString('no index.html', $packed['warnings'][0]);
        $this->assertStringContainsString('notes.txt', $packed['warnings'][1]);
    }

    /** @return array<string, array{0: array<string, string>, 1: string}> */
    public static function badPaths(): array
    {
        return [
            'parent folder' => [['../evil.html' => 'x'], '.. part'],
            'parent folder in the middle' => [['a/../../evil.html' => 'x'], '.. part'],
            'absolute path' => [['/etc/evil.html' => 'x'], 'absolute'],
            'drive letter' => [['C:/evil.html' => 'x'], 'absolute'],
            'php' => [['shell.php' => 'x'], 'cannot run PHP'],
            'phtml' => [['a/shell.PHTML' => 'x'], 'cannot run PHP'],
            'htaccess' => [['sub/.htaccess' => 'x'], 'never served'],
            'env' => [['.env' => 'x'], 'never served'],
            'env variant' => [['.env.production' => 'x'], 'never served'],
            'git folder' => [['.git/config' => 'x'], 'never served'],
            'windows reserved' => [['nul.txt' => 'x'], 'Windows reserves'],
            'backslash' => [['a\\b.html' => 'x'], 'backslash'],
            'right to left override' => [["a\u{202E}gpj.html" => 'x'], 'direction-changing'],
            'zero width' => [["a\u{200B}b.html" => 'x'], 'invisible'],
            'case collision' => [['Index.html' => 'x', 'index.html' => 'y'], 'same name once case is ignored'],
            'file and folder' => [['a' => 'x', 'a/b.html' => 'y'], 'both a file and a folder'],
            'empty' => [[], 'no files'],
        ];
    }

    /** @param array<string, string> $files */
    #[DataProvider('badPaths')]
    public function test_the_packer_refuses_a_bad_path(array $files, string $message): void
    {
        $this->refused($files, $message);
    }

    public function test_the_packer_refuses_too_many_files_a_file_too_large_and_too_much_in_all(): void
    {
        $this->refused(['a.txt' => '1', 'b.txt' => '2', 'c.txt' => '3'], 'More than 2 files', new StaticPacker(maxFiles: 2));
        $this->refused(['a.txt' => str_repeat('x', 11)], 'a.txt is larger than', new StaticPacker(maxFile: 10));
        $this->refused(['a.txt' => str_repeat('x', 8), 'b.txt' => str_repeat('x', 8)], 'in all', new StaticPacker(maxTotal: 10, maxFile: 10));
    }

    private function zip(array $entries, ?callable $with = null): string
    {
        $path = sys_get_temp_dir().'/static-test-'.uniqid().'.zip';
        $this->cleanup[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        foreach ($entries as $name => $body) {
            $zip->addFromString($name, $body);
        }
        if ($with !== null) {
            $with($zip);
        }
        $zip->close();

        return $path;
    }

    public function test_a_zip_is_unpacked_and_rebuilt(): void
    {
        $packed = (new StaticPacker)->packZip($this->zip(['index.html' => 'hello', 'img/' => '', 'img/a.svg' => '<svg/>']));
        $this->cleanup[] = $packed['path'];

        $this->assertSame([2, []], [$packed['files'], $packed['warnings']]);
    }

    public function test_a_zip_bomb_is_refused_by_ratio(): void
    {
        $path = $this->zip(['index.html' => str_repeat('0', 5_000_000)]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('zip bomb');
        (new StaticPacker)->packZip($path);
    }

    public function test_a_zip_that_unpacks_past_the_limit_is_refused_before_anything_is_read(): void
    {
        $path = $this->zip(['a.txt' => str_repeat('a', 4000), 'b.txt' => str_repeat('b', 4000)]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('once unpacked');
        (new StaticPacker(maxTotal: 5000, maxRatio: 1000))->packZip($path);
    }

    public function test_a_symlink_in_a_zip_is_refused(): void
    {
        $path = $this->zip(['index.html' => 'x', 'link.html' => '/etc/passwd'], function (ZipArchive $zip) {
            $zip->setExternalAttributesName('link.html', ZipArchive::OPSYS_UNIX, 0120777 << 16);
        });

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('link');
        (new StaticPacker)->packZip($path);
    }

    public function test_a_zip_entry_with_a_bad_name_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new StaticPacker)->packZip($this->zip(['index.html' => 'x', '../up.html' => 'y']));
    }

    public function test_a_directory_with_a_symlink_is_refused_and_a_plain_one_is_packed(): void
    {
        $dir = sys_get_temp_dir().'/static-dir-'.uniqid();
        mkdir("{$dir}/js", 0777, true);
        file_put_contents("{$dir}/index.html", 'x');
        file_put_contents("{$dir}/js/a.js", 'y');

        $packed = (new StaticPacker)->packDirectory($dir);
        $this->cleanup[] = $packed['path'];
        $this->assertSame(2, $packed['files']);

        symlink('/etc/passwd', "{$dir}/passwd.txt");
        try {
            (new StaticPacker)->packDirectory($dir);
            $this->fail('A symbolic link must be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('symbolic link', $e->getMessage());
        } finally {
            exec('rm -rf '.escapeshellarg($dir));
        }
    }

    // ---- saving and deploying a version ----------------------------------------------------

    public function test_saving_a_version_numbers_it_keeps_it_on_the_control_plane_and_audits_it(): void
    {
        $site = $this->uploadSite();
        $versions = $this->app->make(StaticVersions::class);

        $one = $versions->save($site, $this->pack(['index.html' => 'one']), 'first');
        $two = $versions->save($site, $this->pack(['index.html' => 'two']), null);

        $this->assertSame([1, 2, 'server', 'first'], [$one->number, $two->number, $one->storage, $one->label]);
        Storage::disk('local')->assertExists("static-uploads/{$site->id}/2.tar.gz");
        $this->assertSame(2, DB::table('audit_records')->where('action', 'site.version_saved')->count());
    }

    public function test_a_site_from_a_repository_cannot_be_given_versions(): void
    {
        $site = $this->sites()->create('org-1', 'web-1.org-1', 'shop', 'shop.example.com', 'https://github.com/acme/shop.git');

        $this->expectException(InvalidArgumentException::class);
        $this->app->make(StaticVersions::class)->save($site, $this->pack(['index.html' => 'x']), null);
    }

    public function test_a_version_with_a_bucket_goes_to_the_bucket_with_a_presigned_put(): void
    {
        $site = $this->uploadSite();
        DB::table('sites')->where('id', $site->id)->update(['bucket_id' => 1]);
        $this->sites()->setEnv($site, "AWS_ENDPOINT=https://nyc3.example.com\nAWS_BUCKET=files\nAWS_ACCESS_KEY_ID=k\nAWS_SECRET_ACCESS_KEY=s\n");
        Http::fake(['nyc3.example.com/*' => Http::response('', 200)]);

        $version = $this->app->make(StaticVersions::class)->save(DB::table('sites')->find($site->id), $this->pack(['index.html' => 'x']), null);

        $this->assertSame('bucket', $version->storage);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), 'nyc3.example.com') && str_contains($r->url(), 'static-1.tar.gz') && str_contains($r->url(), 'X-Amz-Signature'));
        Storage::disk('local')->assertMissing("static-uploads/{$site->id}/1.tar.gz");
    }

    public function test_deploying_a_version_fetches_checks_and_extracts_it_with_no_clone_and_no_build(): void
    {
        $site = $this->uploadSite();
        $version = $this->app->make(StaticVersions::class)->save($site, $this->pack(['index.html' => 'x']), null);

        $result = $this->deployer()->deploy($site, now: '20261111T000000Z');

        $this->assertSame(['release' => '20261111T000000Z-v1', 'commit' => 'v1'], $result);
        $fetch = $this->steps('fetch-brochure');
        $this->assertSame(['fetch-version', 'extract-version'], array_keys($fetch));

        $get = $fetch['fetch-version']['args'];
        $this->assertSame('/var/lib/cloud-manager/static/brochure/1.tar.gz', $get[3]);
        $this->assertSame($version->sha256, $get[5], 'The checksum from the database goes to the server.');
        $this->assertStringContainsString('sha256sum -c', $get[1]);
        $this->assertStringContainsString('/api/static/'.$version->id.'?', $get[4]);
        $this->assertStringContainsString('signature=', $get[4]);

        $extract = $fetch['extract-version']['args'];
        $this->assertSame(['-u', 'deploy', '--'], array_slice($extract, 0, 3));
        $this->assertStringContainsString('--no-same-owner --no-same-permissions', $extract[5]);
        $this->assertStringContainsString("grep -q '[lh]'", $extract[5]);
        $this->assertSame('/home/deploy/brochure/releases/20261111T000000Z-v1', $extract[8]);

        $names = array_column(array_column($this->calls, 'spec'), 'name');
        $this->assertNotContains('build', $names);
        $this->assertStringNotContainsString('git', json_encode($fetch));
        $this->assertStringNotContainsString('composer', json_encode($this->calls));

        $row = DB::table('site_versions')->find($version->id);
        $this->assertSame('20261111T000000Z-v1', $row->release_id);
        Storage::disk('local')->assertMissing("static-uploads/{$site->id}/1.tar.gz");
        $this->assertSame('20261111T000000Z-v1', DB::table('sites')->find($site->id)->current_release);
    }

    public function test_the_newest_version_is_deployed_unless_one_is_chosen(): void
    {
        $site = $this->uploadSite();
        $versions = $this->app->make(StaticVersions::class);
        $first = $versions->save($site, $this->pack(['index.html' => 'one']), null);
        $versions->save($site, $this->pack(['index.html' => 'two']), null);

        $this->assertSame('20261111T000000Z-v2', $this->deployer()->deploy($site, now: '20261111T000000Z')['release']);
        $this->assertSame('20261111T000001Z-v1', $this->deployer()->withVersion($first)->deploy($site, now: '20261111T000001Z')['release']);
    }

    public function test_once_the_control_plane_has_dropped_its_copy_the_server_checks_its_own(): void
    {
        $site = $this->uploadSite();
        $versions = $this->app->make(StaticVersions::class);
        $version = $versions->save($site, $this->pack(['index.html' => 'x']), null);
        $this->deployer()->deploy($site, now: '20261111T000000Z');
        $this->calls = [];

        $this->deployer()->withVersion($version)->deploy($site, now: '20261111T000001Z');

        $this->assertSame('', $this->steps('fetch-brochure')['fetch-version']['args'][4], 'No address: nothing to download, only the checksum.');
    }

    public function test_deploying_a_version_is_audited_and_the_live_one_cannot_be_deleted(): void
    {
        $site = $this->uploadSite();
        $this->app->instance(Deployer::class, $this->deployer());
        $versions = $this->app->make(StaticVersions::class);
        $first = $versions->save($site, $this->pack(['index.html' => 'one']), null);
        $versions->save($site, $this->pack(['index.html' => 'two']), null);
        $this->deployer()->withVersion($first)->deploy($site, now: '20261111T000000Z');
        $site = DB::table('sites')->find($site->id);

        $this->assertSame(1, DB::table('audit_records')->where('action', 'site.version_deployed')->count());
        $this->assertSame([true, false], array_map(fn ($v) => $v->live, array_reverse($versions->list($site))));
        try {
            $versions->delete($site, 1);
            $this->fail('The live version was deleted.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('is live', $e->getMessage());
        }
        $this->assertNotNull($versions->find($site, 1));
    }

    public function test_deleting_a_version_removes_its_record_and_its_copy_on_the_server_and_is_audited(): void
    {
        $site = $this->uploadSite();
        $this->app->instance(Deployer::class, $this->deployer());
        $versions = $this->app->make(StaticVersions::class);
        $versions->save($site, $this->pack(['index.html' => 'one']), null);

        $versions->delete($site, 1);

        $this->assertNull($versions->find($site, 1));
        Storage::disk('local')->assertMissing("static-uploads/{$site->id}/1.tar.gz");
        $this->assertSame('/var/lib/cloud-manager/static/brochure/1.tar.gz', $this->steps('static-drop-brochure')['drop-version']['path']);
        $this->assertSame(1, DB::table('audit_records')->where('action', 'site.version_deleted')->count());
    }

    public function test_only_the_newest_twenty_versions_are_kept_and_the_live_one_stays(): void
    {
        $site = $this->uploadSite();
        $this->app->instance(Deployer::class, $this->deployer());
        $versions = $this->app->make(StaticVersions::class);
        $versions->save($site, $this->pack(['index.html' => '1']), null);
        $this->deployer()->deploy($site, now: '20261111T000000Z');
        $site = DB::table('sites')->find($site->id);
        for ($i = 2; $i <= 22; $i++) {
            $versions->save($site, $this->pack(['index.html' => (string) $i]), null);
        }

        $numbers = array_map(fn ($v) => (int) $v->number, $versions->list($site));

        $this->assertCount(21, $numbers);
        $this->assertContains(1, $numbers, 'The live version outlives retention.');
        $this->assertNotContains(2, $numbers);
        $this->assertContains(22, $numbers);
    }

    public function test_choosing_a_version_to_deploy_is_kept_on_the_operation(): void
    {
        $site = $this->uploadSite();
        $this->app->make(StaticVersions::class)->save($site, $this->pack(['index.html' => 'one']), null);
        $runner = $this->app->make(OperationRunner::class);

        $id = $runner->recordDeploy($site->id, 'console', 'a@b.c', null, 1);

        $this->assertSame(1, json_decode((string) DB::table('operations')->find($id)->meta, true)['version']);
        $this->expectException(InvalidArgumentException::class);
        $runner->recordDeploy($site->id, 'console', 'a@b.c', null, 9);
    }

    public function test_a_server_copy_that_matches_is_used_without_downloading_so_a_rollback_survives_a_bucket_outage(): void
    {
        $site = $this->uploadSite();
        $version = $this->app->make(StaticVersions::class)->save($site, $this->pack(['index.html' => 'x']), null);
        $this->deployer()->deploy($site, now: '20261111T000000Z');

        $this->deployer()->withVersion($version)->deploy($site, now: '20261111T000001Z');

        $script = $this->steps('fetch-brochure')['fetch-version']['args'][1];
        $this->assertStringContainsString('if [ -f "$f" ] && echo "$sum  $f" | sha256sum -c -', $script);
    }

    public function test_an_upload_site_is_served_with_no_links_followed_and_no_type_guessing_while_a_git_site_is_not_changed(): void
    {
        $upload = $this->uploadSite();
        $git = $this->sites()->create('org-1', 'web-1.org-1', 'docs', 'docs.example.com', 'https://github.com/acme/docs.git');
        $git = $this->sites()->setRuntime($git, 'static', []);

        $uploaded = Runtimes::server($upload, 'listen 80;', '', '', '', '');
        $cloned = Runtimes::server($git, 'listen 80;', '', '', '', '');

        $this->assertStringContainsString('disable_symlinks on from=$document_root;', $uploaded);
        $this->assertStringContainsString('X-Content-Type-Options nosniff always;', $uploaded);
        $this->assertStringContainsString('autoindex off;', $uploaded);
        $this->assertStringContainsString('location ~ /\.(?!well-known)', $uploaded, 'Dotfiles stay denied.');
        $this->assertStringNotContainsString('disable_symlinks', $cloned);
    }

    public function test_a_site_with_no_saved_version_has_nothing_to_deploy(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no saved version');
        $this->deployer()->deploy($this->uploadSite(), now: '20261111T000000Z');
    }

    public function test_the_signed_address_serves_the_tarball_and_nothing_else(): void
    {
        $site = $this->uploadSite();
        $versions = $this->app->make(StaticVersions::class);
        $version = $versions->save($site, $this->pack(['index.html' => 'x']), null);

        $url = $versions->address($site, $version);
        $this->assertSame(hash_file('sha256', Storage::disk('local')->path("static-uploads/{$site->id}/1.tar.gz")), $version->sha256);
        $this->get($url)->assertOk();
        $this->get("/api/static/{$version->id}")->assertForbidden();
        $this->get(str_replace("static/{$version->id}", 'static/'.($version->id + 1), $url))->assertForbidden();
    }

    // ---- git paths leave upload sites alone ------------------------------------------------

    public function test_the_git_poller_skips_an_upload_site(): void
    {
        $site = $this->uploadSite();
        DB::table('sites')->where('id', $site->id)->update(['git_source' => 'https', 'repository' => 'https://git.example.com/team/app.git',
            'push_to_deploy' => true, 'current_release' => 'r1', 'git_seen_sha' => str_repeat('9', 40)]);
        Http::preventStrayRequests();

        $this->artisan('sites:poll-git')->assertSuccessful();

        $this->assertSame(0, DB::table('operations')->count());
    }

    public function test_a_push_webhook_for_an_upload_site_is_ignored(): void
    {
        $site = $this->uploadSite();
        DB::table('sites')->where('id', $site->id)->update(['push_to_deploy' => true, 'branch' => 'main']);
        $secret = $this->sites()->webhookSecret(DB::table('sites')->find($site->id));

        $body = json_encode(['ref' => 'refs/heads/main', 'after' => str_repeat('a', 40), 'repository' => ['full_name' => 'a/b']]);
        $this->call('POST', "/api/git/hook/{$site->id}/{$secret}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_GITHUB_EVENT' => 'push'], $body);

        $this->assertSame(0, DB::table('operations')->count());
    }
}
