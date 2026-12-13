<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** People from the user's other teams can be reused here; nobody outside a team in common is shown or can be added. */
class InviteSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    private User $sadie;

    private User $already;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org-1', 'org-2', 'org-3'] as $id) {
            DB::table('organizations')->insert(['id' => $id, 'name' => $id, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->me = User::factory()->create();
        $this->sadie = User::factory()->create(['name' => 'Sadie Test', 'email' => 'sadie@example.com']);
        $this->already = User::factory()->create(['email' => 'already@example.com']);
        $this->stranger = User::factory()->create(['email' => 'stranger@example.com']);
        $this->member($this->me, 'org-1');
        $this->member($this->me, 'org-2');
        $this->member($this->sadie, 'org-2', 'developer');
        $this->member($this->already, 'org-1');
        $this->member($this->already, 'org-2');
        $this->member($this->stranger, 'org-3');
    }

    private function member(User $u, string $org, string $role = 'owner'): void
    {
        DB::table('memberships')->insert(['user_id' => $u->id, 'organization_id' => $org, 'role' => $role, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return list<string> */
    private function teammates(): array
    {
        return array_column($this->actingAs($this->me)->withSession(['organization_id' => 'org-1'])->get('/account?tab=people')->assertOk()->inertiaProps('people.teammates'), 'email');
    }

    public function test_lists_current_members_of_my_other_teams_only(): void
    {
        $listed = $this->teammates();

        $this->assertContains('sadie@example.com', $listed);
        $this->assertNotContains('stranger@example.com', $listed);
        $this->assertNotContains('already@example.com', $listed);
    }

    public function test_someone_who_left_the_team_in_common_is_not_listed(): void
    {
        DB::table('memberships')->where('user_id', $this->sadie->id)->where('organization_id', 'org-2')->delete();
        $this->member($this->sadie, 'org-3');

        $this->assertNotContains('sadie@example.com', $this->teammates());
    }

    public function test_adds_a_teammate_with_their_existing_account(): void
    {
        // A real mailer name, so the email is sent, but kept in memory.
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.transport' => 'array']);
        $this->actingAs($this->me)->withSession(['organization_id' => 'org-1'])
            ->post('/account/users', ['user_id' => $this->sadie->id, 'role' => 'viewer'])->assertRedirect();

        $this->assertSame('viewer', DB::table('memberships')->where('user_id', $this->sadie->id)->where('organization_id', 'org-1')->value('role'));
        $this->assertSame(1, User::where('email', 'sadie@example.com')->count());
        $sent = Mail::mailer('smtp')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('sadie@example.com', $sent[0]->getEnvelope()->getRecipients()[0]->getAddress());
        $this->assertStringContainsString('added to org-1', $sent[0]->getOriginalMessage()->getSubject());
    }

    public function test_cannot_add_someone_from_no_team_in_common(): void
    {
        $this->actingAs($this->me)->withSession(['organization_id' => 'org-1'])
            ->post('/account/users', ['user_id' => $this->stranger->id])->assertSessionHasErrors('teammate');

        $this->assertFalse(DB::table('memberships')->where('user_id', $this->stranger->id)->where('organization_id', 'org-1')->exists());
    }
}
