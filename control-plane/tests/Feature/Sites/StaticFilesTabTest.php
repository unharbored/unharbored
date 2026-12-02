<?php

declare(strict_types=1);

namespace Tests\Feature\Sites;

use App\Lib\Sites\Runtimes;
use App\Lib\Sites\Sites;
use App\Lib\Sites\StaticVersions;
use App\Lib\Vault\KeyManager;
use App\Lib\Vault\LocalKeyManager;
use App\Lib\Vault\Vault;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

/** The Files tab of an upload site: making the site, saving versions from pasted files, uploads and a zip, and deploying and deleting them. */
final class StaticFilesTabTest extends TestCase
{
    use RefreshDatabase;

    private int $siteId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        config(['vault.master_key' => LocalKeyManager::generateMasterKey(), 'control_plane.gateway_token' => 't', 'control_plane.gateway_url' => 'http://gw.test']);
        $this->app->forgetInstance(KeyManager::class);
        $this->app->forgetInstance(Vault::class);
        DB::table('organizations')->insert(['id' => 'org-1', 'name' => 'Acme', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('nodes')->insert(['node_id' => 'web-1.org-1', 'organization_id' => 'org-1', 'created_at' => now(), 'updated_at' => now()]);
        $user = User::factory()->create();
        DB::table('memberships')->insert(['user_id' => $user->id, 'organization_id' => 'org-1', 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($user);

        $this->post('/sites', ['source' => 'upload', 'server' => 'web-1.org-1', 'name' => 'brochure', 'domain' => 'brochure.example.com']);
        $this->siteId = (int) DB::table('sites')->where('name', 'brochure')->value('id');
    }

    private function url(string $rest = ''): string
    {
        return "/site/settings/{$this->siteId}/files{$rest}";
    }

    public function test_the_wizard_makes_a_static_site_with_no_repository_and_goes_to_its_files(): void
    {
        $site = DB::table('sites')->find($this->siteId);

        $this->assertSame(['upload', null, null, 'static'], [$site->source, $site->repository, $site->deploy_key_public, Runtimes::runtime($site)]);
        $this->assertTrue(StaticVersions::isUpload($site));
    }

    public function test_pasted_files_are_saved_as_a_version_and_listed_on_the_tab(): void
    {
        $this->post($this->url(), ['label' => 'first', 'pasted' => [['path' => 'index.html', 'content' => '<h1>Hi</h1>'], ['path' => 'css/site.css', 'content' => 'h1{}']]])
            ->assertSessionHasNoErrors();

        $this->get("/site/settings?site={$this->siteId}&tab=files")->assertInertia(fn (Assert $page) => $page
            ->where('site.upload', true)
            ->where('data.versions.0.number', 1)
            ->where('data.versions.0.label', 'first')
            ->where('data.versions.0.files', 2)
            ->where('data.versions.0.storage', 'server')
            ->where('data.hasBucket', false));
    }

    public function test_save_and_deploy_queues_a_deploy_of_that_version(): void
    {
        $response = $this->post($this->url(), ['deploy' => true, 'pasted' => [['path' => 'index.html', 'content' => 'x']]]);

        $response->assertRedirectContains('/operation?operation=');
        $op = DB::table('operations')->where('kind', 'deploy')->first();
        $this->assertSame(1, json_decode((string) $op->meta, true)['version']);
    }

    public function test_a_zip_is_unpacked_checked_and_saved(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'z');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('index.html', 'hello');
        $zip->addFromString('app.js', 'let a = 1');
        $zip->close();

        $this->post($this->url(), ['files' => [new UploadedFile($path, 'site.zip', 'application/zip', null, true)]])->assertSessionHasNoErrors();

        $this->assertSame(2, (int) DB::table('site_versions')->value('file_count'));
        @unlink($path);
    }

    public function test_uploaded_files_keep_their_folders(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'f');
        file_put_contents($path, 'body{}');

        $this->post($this->url(), ['files' => [new UploadedFile($path, 'a.css', 'text/css', null, true)], 'paths' => ['css/a.css'], 'pasted' => [['path' => 'index.html', 'content' => 'x']]])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, (int) DB::table('site_versions')->value('file_count'));
        @unlink($path);
    }

    public function test_a_refused_file_says_why_and_saves_nothing(): void
    {
        $this->post($this->url(), ['pasted' => [['path' => 'index.php', 'content' => '<?php']]])->assertSessionHasErrors('files');
        $this->post($this->url(), [])->assertSessionHasErrors('files');

        $this->assertSame(0, DB::table('site_versions')->count());
    }

    public function test_a_version_is_deployed_from_the_list_and_a_missing_one_is_refused(): void
    {
        $this->post($this->url(), ['pasted' => [['path' => 'index.html', 'content' => 'x']]]);

        $this->post($this->url('/deploy'), ['version' => 1])->assertRedirectContains('/operation?operation=');
        $this->post($this->url('/deploy'), ['version' => 7])->assertSessionHasErrors('files');
    }

    public function test_a_version_can_be_deleted_from_the_list(): void
    {
        $this->post($this->url(), ['pasted' => [['path' => 'index.html', 'content' => 'x']]]);

        $this->post($this->url('/delete'), ['version' => 1])->assertSessionHasNoErrors();

        $this->assertSame(0, DB::table('site_versions')->count());
    }

    public function test_a_repository_site_has_no_versions_to_save(): void
    {
        $site = app(Sites::class)->create('org-1', 'web-1.org-1', 'shop', 'shop.example.com', 'https://github.com/acme/shop.git');

        $this->post("/site/settings/{$site->id}/files", ['pasted' => [['path' => 'index.html', 'content' => 'x']]])->assertSessionHasErrors('files');
    }

    public function test_the_team_cannot_save_endlessly(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->post($this->url(), ['pasted' => [['path' => 'index.html', 'content' => (string) $i]]])->assertSessionHasNoErrors();
        }

        $this->post($this->url(), ['pasted' => [['path' => 'index.html', 'content' => 'one more']]])->assertSessionHasErrors('files');
    }
}
