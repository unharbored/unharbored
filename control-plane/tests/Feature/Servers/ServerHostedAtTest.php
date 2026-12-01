<?php

declare(strict_types=1);

namespace Tests\Feature\Servers;

use App\Lib\Servers\Underneath;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** A server connected by hand has a label for where it is hosted, shown on its page and in what a delete leaves running. */
final class ServerHostedAtTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('organizations')->insert(['id' => 'org-1', 'name' => 'Acme', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('nodes')->insert(['node_id' => 'bsd.org-1', 'organization_id' => 'org-1', 'created_at' => now(), 'updated_at' => now()]);
        $user = User::factory()->create();
        DB::table('memberships')->insert(['user_id' => $user->id, 'organization_id' => 'org-1', 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($user);
    }

    public function test_the_label_is_saved_shown_and_named_in_what_keeps_running(): void
    {
        $this->post('/servers/bsd.org-1/hosted-at', ['hosted_at' => ' Vultr '])->assertSessionHasNoErrors();

        $this->get('/servers/bsd.org-1?tab=settings')->assertInertia(fn (Assert $page) => $page->where('node.compute.hostedAt', 'Vultr'));
        $this->assertStringContainsString('keeps running and billing at Vultr', Underneath::of('bsd.org-1')['summary']['keeps'][0]);
    }

    public function test_an_empty_label_clears_it(): void
    {
        DB::table('nodes')->where('node_id', 'bsd.org-1')->update(['hosted_at' => 'Vultr']);

        $this->post('/servers/bsd.org-1/hosted-at', ['hosted_at' => ''])->assertSessionHasNoErrors();

        $this->assertNull(DB::table('nodes')->where('node_id', 'bsd.org-1')->value('hosted_at'));
    }
}
