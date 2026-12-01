<?php

declare(strict_types=1);

namespace Tests\Feature\Servers;

use App\Lib\Servers\FreebsdStack;
use App\Lib\Servers\ServerStack;
use App\Lib\Sites\Runtimes;
use App\Lib\Sites\Sites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A FreeBSD server gets the static-site stack (pkg, rc.d, pf) and refuses what needs PHP or Linux. */
final class FreebsdStackTest extends TestCase
{
    use RefreshDatabase;

    private function node(string $id, ?string $os): void
    {
        DB::table('organizations')->insertOrIgnore(['id' => 'org-1', 'name' => 'Acme', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('nodes')->insert(['node_id' => $id, 'organization_id' => 'org-1', 'os' => $os, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_site_made_on_a_freebsd_server_is_a_static_site(): void
    {
        $this->node('bsd.org-1', 'freebsd');
        $this->node('web.org-1', 'linux');
        $sites = app(Sites::class);

        $bsd = $sites->create('org-1', 'bsd.org-1', 'page', 'page.example.com', 'https://github.com/example/page.git');
        $linux = $sites->create('org-1', 'web.org-1', 'app', 'app.example.com', 'https://github.com/example/app.git');

        $this->assertSame('static', Runtimes::runtime($bsd));
        $this->assertSame(Runtimes::PHP, Runtimes::runtime($linux));
    }

    public function test_removing_a_site_from_a_freebsd_server_does_not_call_supervisor(): void
    {
        $this->node('bsd.org-1', 'freebsd');
        $this->node('web.org-1', 'linux');
        $sites = app(Sites::class);
        $bsd = $sites->create('org-1', 'bsd.org-1', 'page', 'page.example.com', 'https://github.com/example/page.git');
        $linux = $sites->create('org-1', 'web.org-1', 'app', 'app.example.com', 'https://github.com/example/app.git');

        $ids = fn ($s) => array_column($sites->removalRecipe($s)['steps'], 'id');

        $this->assertNotContains('supervisor-update', $ids($bsd));
        $this->assertContains('supervisor-update', $ids($linux));
    }

    public function test_the_recipe_installs_the_static_stack_with_pkg_names_and_no_linux_tools(): void
    {
        $spec = (new FreebsdStack)->spec();
        $steps = collect($spec['steps']);

        $this->assertSame(['nginx', 'py312-certbot', 'git-lite', 'curl'], $steps->where('type', 'package')->pluck('name')->values()->all());
        $this->assertEqualsCanonicalizing(['nginx', 'cron'], $steps->where('type', 'service')->where('state', 'running')->pluck('name')->all());
        $this->assertSame([], $steps->where('type', 'command')->whereIn('name', ['apt-get', 'systemctl', 'ufw', 'useradd'])->all());
        $this->assertStringContainsString('user www;', base64_decode($steps->firstWhere('id', 'nginx-conf')['content_b64']));
        $this->assertSame('/usr/local/etc/periodic/daily/500.certbot-renew', $steps->firstWhere('id', 'certbot-renew')['path']);
    }

    public function test_the_firewall_denies_by_default_opens_three_ports_and_is_confirmed_last(): void
    {
        $rules = FreebsdStack::pfRules();
        $this->assertStringContainsString("block in all\n", $rules);
        $this->assertStringContainsString('port 22 flags any', $rules);
        $this->assertStringContainsString('port { 80 443 } flags S/SA', $rules);
        $this->assertStringContainsString('pass out all keep state', $rules);
        $this->assertStringContainsString('inet6 proto icmp6', $rules);

        $steps = collect((new FreebsdStack)->spec()['steps']);
        $this->assertSame(['pf-rules', 'pf-check', 'pf-apply', 'pf-confirm'], $steps->pluck('id')->slice(-4)->values()->all());
        $this->assertStringContainsString('daemon -p /var/run/cm-pf-guard.pid', $steps->firstWhere('id', 'pf-apply')['args'][1]);
    }

    public function test_php_is_refused_on_freebsd_with_what_is_supported(): void
    {
        $this->node('bsd.org-1', 'freebsd');
        $this->node('lin.org-1', 'linux');

        $why = (string) ServerStack::phpRefusal('bsd.org-1', '8.4');
        $this->assertStringContainsString('PHP is not available on this server', $why);
        $this->assertStringContainsString('static sites only', $why);
        $this->assertNull(ServerStack::phpRefusal('lin.org-1', '8.4'));
        $this->assertTrue(FreebsdStack::is('bsd.org-1'));
        $this->assertFalse(FreebsdStack::is('lin.org-1'));
    }
}
