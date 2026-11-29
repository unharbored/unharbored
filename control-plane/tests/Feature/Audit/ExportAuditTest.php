<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Lib\Audit\Actor;
use App\Lib\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Tests\TestCase;

/** audit:export sends each record once, chained, to a place the box cannot rewrite. */
final class ExportAuditTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir().'/audit-export-'.bin2hex(random_bytes(4));
        @unlink(storage_path('app/audit-export.json'));
        config(['control_plane.audit_export_file' => $this->file, 'control_plane.audit_export_url' => null]);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        @unlink(storage_path('app/audit-export.json'));
        parent::tearDown();
    }

    private function record(string $action, string $org = 'org-1'): void
    {
        (new AuditLog)->record($org, Actor::user('1', 'matt@example.com'), $action, metadata: ['password' => 'hunter2']);
    }

    public function test_only_new_records_are_appended_and_the_file_verifies(): void
    {
        $this->record('site.deployed');
        $this->record('ssh_key.added', 'org-2');
        $this->artisan('audit:export')->assertSuccessful();
        $this->artisan('audit:export')->assertSuccessful();
        $this->record('site.rolled_back');
        $this->artisan('audit:export')->assertSuccessful();

        $lines = file($this->file, FILE_IGNORE_NEW_LINES);
        $this->assertCount(3, $lines);
        $this->assertSame('site.rolled_back', json_decode($lines[2], true)['action']);
        $this->assertStringNotContainsString('hunter2', (string) file_get_contents($this->file));
        $this->artisan('audit:export', ['--verify' => $this->file])->assertSuccessful();
    }

    public function test_an_edited_removed_or_reordered_line_is_found(): void
    {
        foreach (['a.one', 'a.two', 'a.three'] as $action) {
            $this->record($action);
        }
        $this->artisan('audit:export')->assertSuccessful();
        $l = file($this->file, FILE_IGNORE_NEW_LINES);

        foreach ([
            [$l[0], str_replace('a.two', 'a.2', $l[1]), $l[2]],
            [$l[0], $l[2]],
            [$l[1], $l[0], $l[2]],
        ] as $tampered) {
            file_put_contents($this->file, implode("\n", $tampered)."\n");
            $this->artisan('audit:export', ['--verify' => $this->file])->assertFailed();
        }
    }

    public function test_a_failed_send_marks_nothing_as_sent(): void
    {
        $http = new HttpFactory;
        $http->fake(['*' => $http->sequence()->push('no', 500)->push('ok', 200)]);
        $this->app->instance(HttpFactory::class, $http);
        config(['control_plane.audit_export_file' => null, 'control_plane.audit_export_url' => 'https://logs.example.com/in']);
        $this->record('site.deployed');

        $this->artisan('audit:export')->assertFailed();
        $this->artisan('audit:export')->assertSuccessful();

        $http->assertSent(fn (Request $r) => count($r['lines']) === 1 && str_contains($r['lines'][0], 'site.deployed'));
    }
}
