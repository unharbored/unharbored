<?php

declare(strict_types=1);

namespace Tests\Feature\Servers;

use App\Lib\Servers\Firewall;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class FirewallTest extends TestCase
{
    use RefreshDatabase;

    public function test_addresses_and_networks_are_read_one_per_line_and_checked(): void
    {
        $this->assertSame(['203.0.113.7', '198.51.100.0/24', '2001:db8::/32'], Firewall::parse("203.0.113.7\n# office\n198.51.100.0/24, 2001:DB8::/32\n203.0.113.7", 'SSH'));
        $this->assertSame([], Firewall::parse("  \n", 'SSH'));

        foreach (['not an ip', '203.0.113.7/33', '2001:db8::/129', '300.1.1.1', '10.0.0.0/abc'] as $bad) {
            try {
                Firewall::parse($bad, 'Web');
                $this->fail("{$bad} was accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Web', $e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        Firewall::parse(implode(' ', array_map(fn ($i) => "10.0.{$i}.1", range(1, 51))), 'SSH');
    }

    public function test_off_does_nothing_but_turn_ufw_off_and_never_installs_it(): void
    {
        $steps = Firewall::recipe(['enabled' => false, 'ssh' => [], 'web' => []])['steps'];

        $this->assertCount(1, $steps);
        $this->assertStringContainsString('ufw --force disable', $steps[0]['args'][1]);
        $this->assertSame([], array_filter($steps, fn ($s) => ($s['type'] ?? '') === 'package'));
    }

    public function test_on_with_no_lists_denies_by_default_but_leaves_ssh_and_web_open_to_everyone(): void
    {
        $steps = Firewall::recipe(['enabled' => true, 'ssh' => [], 'web' => []])['steps'];
        $commands = array_map(fn ($s) => $s['type'] === 'package' ? 'package '.$s['name'] : implode(' ', $s['args']), $steps);

        $this->assertSame(['package ufw', '-c '.self::IPV6_SCRIPT, '--force reset', 'default deny incoming', 'default allow outgoing', 'allow 22/tcp', 'allow 80/tcp', 'allow 443/tcp', '--force enable'], $commands);
    }

    private const IPV6_SCRIPT = "f=/etc/default/ufw; if grep -q '^IPV6=' \$f; then sed -i 's/^IPV6=.*/IPV6=yes/' \$f; else echo 'IPV6=yes' >> \$f; fi";

    public function test_ufw_is_told_to_filter_ipv6_before_the_rules_and_the_enable(): void
    {
        $ids = array_column(Firewall::recipe(['enabled' => true, 'ssh' => [], 'web' => []])['steps'], 'id');

        $this->assertSame('ufw-ipv6', $ids[1], 'After the package is there, before reset and enable.');
        $this->assertLessThan(array_search('ufw-enable', $ids, true), array_search('ufw-ipv6', $ids, true));

        // The step is a plain edit that can run twice: replace the line if it is there, add it if not.
        $step = Firewall::recipe(['enabled' => true, 'ssh' => [], 'web' => []])['steps'][1];
        $this->assertSame(self::IPV6_SCRIPT, $step['args'][1]);
        $this->assertStringContainsString('IPV6=yes', $step['args'][1]);
    }

    public function test_ipv4_allow_lists_never_open_ipv6_and_an_ipv6_list_stays_ipv6(): void
    {
        $steps = Firewall::recipe(['enabled' => true, 'ssh' => ['203.0.113.7', '2001:db8::/32'], 'web' => ['198.51.100.0/24']])['steps'];
        $commands = array_map(fn ($s) => $s['type'] === 'package' ? '' : implode(' ', $s['args']), $steps);

        // With a list there is no bare "allow 22/tcp", the only rule that opens a port on both IPv4 and IPv6.
        foreach ([22, 80, 443] as $port) {
            $this->assertNotContains("allow {$port}/tcp", $commands);
        }
        $this->assertContains('allow from 203.0.113.7 to any port 22 proto tcp', $commands);
        $this->assertContains('allow from 2001:db8::/32 to any port 22 proto tcp', $commands);
        $this->assertContains('default deny incoming', $commands, 'ufw denies IPv6 incoming by the same default.');
    }

    public function test_what_is_open_comes_from_the_same_rules_the_recipe_applies(): void
    {
        $s = ['enabled' => true, 'ssh' => ['203.0.113.7'], 'web' => [], 'web_private' => true, 'extra' => [['port' => 2222, 'proto' => 'tcp', 'label' => 'Git over SSH']], 'ingress' => null,
            'database' => ['port' => 5432, 'sources' => ['10.1.2.3']]];

        $open = Firewall::open($s);

        $this->assertSame([
            ['port' => 22, 'proto' => 'tcp', 'from' => '203.0.113.7', 'reason' => 'SSH'],
            ['port' => 80, 'proto' => 'tcp', 'from' => 'tailnet', 'reason' => 'web'],
            ['port' => 443, 'proto' => 'tcp', 'from' => 'tailnet', 'reason' => 'web'],
            ['port' => 80, 'proto' => 'tcp', 'from' => '10.0.0.0/8', 'reason' => 'web, from the private network'],
            ['port' => 443, 'proto' => 'tcp', 'from' => '10.0.0.0/8', 'reason' => 'web, from the private network'],
            ['port' => 5432, 'proto' => 'tcp', 'from' => '10.1.2.3', 'reason' => 'database, from an admitted server'],
            ['port' => 2222, 'proto' => 'tcp', 'from' => null, 'reason' => 'extra service port (Git over SSH)'],
        ], $open);
        // One rule per recipe step between the base rules and the enable: the two cannot drift apart.
        $this->assertCount(count($open), array_filter(Firewall::recipe($s)['steps'], fn ($st) => str_starts_with($st['id'], 'ufw-ssh') || str_starts_with($st['id'], 'ufw-web') || str_starts_with($st['id'], 'ufw-private') || str_starts_with($st['id'], 'ufw-database') || str_starts_with($st['id'], 'ufw-extra')));
        $this->assertSame([], Firewall::open(['enabled' => false, 'ssh' => [], 'web' => []]));
    }

    public function test_the_console_gets_what_is_open_for_a_saved_firewall(): void
    {
        DB::table('organizations')->insert(['id' => 'org-1', 'name' => 'Acme', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('nodes')->insert(['node_id' => 'web-1.org-1', 'organization_id' => 'org-1', 'created_at' => now(), 'updated_at' => now()]);
        Firewall::save('web-1.org-1', true, ['203.0.113.7'], []);

        $page = Firewall::forConsole('org-1', 'web-1.org-1');

        $this->assertTrue($page['enabled']);
        $this->assertSame(['203.0.113.7'], $page['ssh']);
        $this->assertContains(['port' => 22, 'proto' => 'tcp', 'from' => '203.0.113.7', 'reason' => 'SSH'], $page['open']);
        $this->assertContains(['port' => 443, 'proto' => 'tcp', 'from' => null, 'reason' => 'web'], $page['open']);
    }

    public function test_lists_limit_who_reaches_each_port_and_the_private_network_stays_open_to_the_web_ports(): void
    {
        $steps = Firewall::recipe(['enabled' => true, 'ssh' => ['203.0.113.7'], 'web' => ['198.51.100.0/24']])['steps'];
        $commands = array_map(fn ($s) => $s['type'] === 'package' ? 'package '.$s['name'] : implode(' ', $s['args']), $steps);

        $this->assertContains('allow from 203.0.113.7 to any port 22 proto tcp', $commands);
        $this->assertContains('allow from 198.51.100.0/24 to any port 443 proto tcp', $commands);
        $this->assertContains('allow from 10.0.0.0/8 to any port 80 proto tcp', $commands);
        $this->assertNotContains('allow 22/tcp', $commands, 'A list means not anyone.');
        $this->assertSame('--force enable', end($commands), 'Rules first, then on.');
    }

    public function test_a_developer_cannot_change_a_firewall_and_a_manager_can(): void
    {
        DB::table('organizations')->insert(['id' => 'org-1', 'name' => 'Acme', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('nodes')->insert(['node_id' => 'web-1.org-1', 'organization_id' => 'org-1', 'created_at' => now(), 'updated_at' => now()]);
        $call = fn () => $this->postJson('/servers/web-1.org-1/firewall', ['enabled' => true, 'ssh' => 'not an ip', 'web' => '']);

        $dev = User::factory()->create();
        DB::table('memberships')->insert(['user_id' => $dev->id, 'organization_id' => 'org-1', 'role' => 'developer', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($dev);
        $this->assertSame(403, $call()->status());

        $manager = User::factory()->create();
        DB::table('memberships')->insert(['user_id' => $manager->id, 'organization_id' => 'org-1', 'role' => 'manager', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($manager);
        // Past the permission, a bad address is a validation message and nothing is saved.
        $this->assertSame(422, $call()->status());
        $this->assertNull(DB::table('nodes')->where('node_id', 'web-1.org-1')->value('firewall'));
    }
}
