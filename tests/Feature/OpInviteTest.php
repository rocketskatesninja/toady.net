<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Op;
use App\Models\OpInvite;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OpInviteTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $nyx;

    private Op $op;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lead = $this->mkUser(['callsign' => 'Lead', 'faction' => 'ENL']);
        $this->nyx = $this->mkUser(['callsign' => 'Nyx', 'faction' => 'ENL']);
        $this->op = Op::createFor($this->lead, ['name' => 'Harbor', 'type' => 'any_order']);
    }

    private function invite(string $callsign, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->lead)->from("/ops/{$this->op->public_id}")
            ->post("/ops/{$this->op->public_id}/invites", ['callsign' => $callsign]);
    }

    private function pending(): OpInvite
    {
        $this->invite('Nyx')->assertSessionHasNoErrors();

        return OpInvite::firstOrFail();
    }

    private function onRoster(User $user): bool
    {
        return $this->op->participants()->where('user_id', $user->id)->exists();
    }

    public function test_operator_invites_by_callsign_ignoring_case_and_the_agent_is_alerted(): void
    {
        $this->invite(' nYx ')->assertSessionHasNoErrors();

        $invite = OpInvite::firstOrFail();
        $this->assertSame([$this->nyx->id, $this->lead->id, 'pending'], [$invite->user_id, $invite->invited_by, $invite->status]);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->nyx->id, 'type' => 'invite', 'url' => "/invites/{$invite->id}"]);
        $this->assertFalse($this->onRoster($this->nyx)); // an invitation never adds anyone by itself
    }

    public function test_the_agent_sees_it_and_joins_only_by_accepting(): void
    {
        $invite = $this->pending();

        $this->actingAs($this->nyx)->get('/dashboard')->assertInertia(fn ($p) => $p->has('invites', 1)
            ->where('invites.0.name', 'Harbor')->where('invites.0.from', 'Lead'));
        $this->actingAs($this->nyx)->get("/invites/{$invite->id}")->assertInertia(fn ($p) => $p->component('Ops/Join', false)
            ->where('invite', $invite->id)->where('owner', 'Lead'));
        $this->assertFalse($this->onRoster($this->nyx));

        $this->actingAs($this->nyx)->post("/invites/{$invite->id}")->assertRedirect("/ops/{$this->op->public_id}");

        $this->assertTrue($this->onRoster($this->nyx));
        $this->assertSame(0, OpInvite::count());
        $this->assertSame(0, Notification::where('type', 'invite')->count());
        $this->assertDatabaseHas('notifications', ['user_id' => $this->lead->id, 'type' => 'join']);
    }

    public function test_declining_is_final_for_that_op(): void
    {
        $invite = $this->pending();

        $this->actingAs($this->nyx)->delete("/invites/{$invite->id}")->assertRedirect('/dashboard');
        $this->assertSame('declined', $invite->fresh()->status);
        $this->assertSame(0, Notification::where('type', 'invite')->count());

        $this->invite('Nyx')->assertSessionHasErrors(['callsign' => 'Nyx declined this op. They can still join with the link.']);
        // …and an operator can't clear the "no" by cancelling it
        $this->actingAs($this->lead)->delete("/ops/{$this->op->public_id}/invites/{$invite->id}")->assertNotFound();
        $this->actingAs($this->nyx)->post("/invites/{$invite->id}")->assertNotFound();

        $this->actingAs($this->nyx)->post("/j/{$this->op->join_token}")->assertRedirect(); // their own change of mind
        $this->assertTrue($this->onRoster($this->nyx));
        $this->assertSame(0, OpInvite::count());
    }

    public function test_operator_cancels_a_pending_invitation(): void
    {
        $invite = $this->pending();

        $this->actingAs($this->lead)->delete("/ops/{$this->op->public_id}/invites/{$invite->id}")->assertRedirect();

        $this->assertSame(0, OpInvite::count());
        $this->assertSame(0, Notification::where('type', 'invite')->count());
        $this->actingAs($this->nyx)->post("/invites/{$invite->id}")->assertNotFound();
    }

    public function test_agents_and_outsiders_cannot_invite_or_cancel(): void
    {
        $invite = $this->pending();
        $agent = $this->mkUser(['callsign' => 'Vector', 'faction' => 'ENL']);
        $this->op->addAgent($agent);
        $outsider = $this->mkUser(['callsign' => 'Ghost', 'faction' => 'RES']);

        foreach ([$agent, $outsider] as $user) {
            $this->invite('Ghost', $user)->assertForbidden();
            $this->actingAs($user)->delete("/ops/{$this->op->public_id}/invites/{$invite->id}")->assertForbidden();
            $this->actingAs($user)->post("/ops/{$this->op->public_id}/join-token")->assertForbidden();
        }
        $this->op->update(['status' => 'active']); // a draft shows agents only the standing-by screen
        $this->actingAs($agent)->get("/ops/{$this->op->public_id}")->assertInertia(fn ($p) => $p->where('invites', []));
    }

    public function test_an_invitation_belongs_to_one_agent_and_one_op(): void
    {
        $invite = $this->pending();
        $other = $this->mkUser(['callsign' => 'Ghost', 'faction' => 'RES']);

        $this->actingAs($other)->get("/invites/{$invite->id}")->assertNotFound();
        $this->actingAs($other)->post("/invites/{$invite->id}")->assertNotFound();
        $this->actingAs($other)->delete("/invites/{$invite->id}")->assertNotFound();
        // an operator of a different op can't cancel it through their own op's URL
        $theirs = Op::createFor($other, ['name' => 'Other', 'type' => 'any_order']);
        $this->actingAs($other)->delete("/ops/{$theirs->public_id}/invites/{$invite->id}")->assertNotFound();
        $this->assertSame('pending', $invite->fresh()->status);
        $this->assertFalse($this->onRoster($other));
    }

    public function test_unknown_opted_out_suspended_and_unverified_callsigns_get_the_same_answer(): void
    {
        $this->nyx->update(['accepts_invites' => false]);
        $suspended = $this->mkUser(['callsign' => 'Frozen', 'faction' => 'ENL']);
        $suspended->forceFill(['suspended_at' => now()])->save();
        $this->mkUser(['callsign' => 'Unproven', 'faction' => 'ENL', 'email_verified_at' => null]);

        foreach (['Nobody', 'Nyx', 'Frozen', 'Unproven'] as $callsign) {
            $this->invite($callsign)->assertSessionHasErrors(['callsign' => 'No agent with that callsign can be invited.']);
        }
        $this->assertSame(0, OpInvite::count());
    }

    public function test_members_banned_agents_and_duplicates_are_refused(): void
    {
        $this->invite('Lead')->assertSessionHasErrors(['callsign' => 'Lead is already on this op.']);

        $this->pending();
        $this->invite('Nyx')->assertSessionHasErrors(['callsign' => 'Nyx is already invited.']);

        $banned = $this->mkUser(['callsign' => 'Vector', 'faction' => 'ENL']);
        $this->op->bans()->create(['user_id' => $banned->id, 'banned_by' => $this->lead->id]);
        $this->invite('Vector')->assertSessionHasErrors(['callsign' => 'Vector is banned from this op — unban them first.']);
        $this->assertSame(1, OpInvite::count());
    }

    public function test_a_ban_after_the_invitation_still_keeps_them_out(): void
    {
        $invite = $this->pending();
        $this->op->bans()->create(['user_id' => $this->nyx->id, 'banned_by' => $this->lead->id]);

        $this->actingAs($this->nyx)->post("/invites/{$invite->id}")->assertRedirect('/dashboard');

        $this->assertFalse($this->onRoster($this->nyx));
        $this->assertSame(0, OpInvite::count());
    }

    public function test_pending_invitations_are_capped_per_op(): void
    {
        foreach (range(1, OpInvite::MAX_PENDING) as $n) {
            $this->op->invites()->create(['user_id' => $this->mkUser(['callsign' => "Agent{$n}", 'faction' => 'ENL'])->id]);
        }

        $this->invite('Nyx')->assertSessionHasErrors('callsign');
        $this->assertSame(OpInvite::MAX_PENDING, OpInvite::count());
    }

    public function test_closing_the_op_removes_its_invitations_and_alerts(): void
    {
        $this->pending();

        $this->actingAs($this->lead)->delete("/ops/{$this->op->public_id}")->assertRedirect();

        $this->assertSame(0, OpInvite::count());
        $this->assertSame(0, Notification::where('type', 'invite')->count());
    }

    public function test_muting_the_alert_still_shows_the_invitation(): void
    {
        $this->nyx->update(['notify_prefs' => ['invite' => false]]);

        $this->pending();

        $this->assertSame(0, Notification::where('type', 'invite')->count());
        $this->actingAs($this->nyx)->get('/dashboard')->assertInertia(fn ($p) => $p->has('invites', 1));
    }

    public function test_a_new_join_link_kills_the_old_one(): void
    {
        $old = $this->op->join_token;

        $this->actingAs($this->lead)->post("/ops/{$this->op->public_id}/join-token")->assertRedirect();
        $new = $this->op->fresh()->join_token;

        $this->assertNotSame($old, $new);
        $this->actingAs($this->nyx)->post("/j/{$old}")->assertRedirect('/dashboard');
        $this->assertFalse($this->onRoster($this->nyx));
        $this->actingAs($this->nyx)->post("/j/{$new}")->assertRedirect("/ops/{$this->op->public_id}");
        $this->assertTrue($this->onRoster($this->nyx));
    }

    public function test_the_profile_switch_saves(): void
    {
        $this->actingAs($this->nyx)->put('/profile', ['accepts_invites' => false])->assertRedirect();

        $this->assertFalse($this->nyx->fresh()->accepts_invites);
    }
}
