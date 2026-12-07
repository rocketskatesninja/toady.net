<?php

namespace Tests\Feature;

use App\Models\Op;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StepLinkTest extends TestCase
{
    use RefreshDatabase;

    private function opWith(): array
    {
        $operative = $this->mkUser(['callsign' => 'Op'.substr(uniqid(), -8), 'faction' => 'ENL']);
        $op = Op::create(['owner_id' => $operative->id, 'name' => 'Op', 'type' => 'any_order', 'status' => 'planning', 'join_token' => 'T'.uniqid()]);
        $op->participants()->create(['user_id' => $operative->id, 'role' => 'operative']);
        $wp = $op->waypoints()->create(['seq' => 1, 'role' => 'anchor', 'title' => 'St Marks', 'lat' => 31.15, 'lng' => -81.49]);
        $step = $op->steps()->create(['phase' => 'run', 'seq' => 1, 'text' => 'Deploy', 'op_waypoint_id' => $wp->id]);

        return [$operative, $op, $wp, $step];
    }

    public function test_a_directive_stays_on_its_portal_and_goes_with_it(): void
    {
        [$operative, $op, $wp, $step] = $this->opWith();
        $other = $op->waypoints()->create(['seq' => 2, 'role' => 'spine', 'title' => 'Elsewhere']);

        // an edit can't move it to another portal or cut it loose
        $this->actingAs($operative)->put("/ops/{$op->public_id}/steps/{$step->id}", ['text' => 'Deploy all', 'op_waypoint_id' => $other->id])->assertRedirect();
        $this->assertDatabaseHas('op_steps', ['id' => $step->id, 'text' => 'Deploy all', 'op_waypoint_id' => $wp->id]);

        // removing the portal removes its directives (the database cascades it)
        $this->actingAs($operative)->delete("/ops/{$op->public_id}/waypoints/{$wp->id}")->assertRedirect();
        $this->assertDatabaseMissing('op_steps', ['id' => $step->id]);
    }

    public function test_another_ops_directive_or_portal_is_not_found_under_this_op(): void
    {
        [$operative, $op, $wp, $step] = $this->opWith();
        [, $otherOp, $otherWp, $otherStep] = $this->opWith();
        $otherOp->participants()->create(['user_id' => $operative->id, 'role' => 'operative']); // on both rosters

        $this->actingAs($operative)->put("/ops/{$op->public_id}/steps/{$otherStep->id}", ['text' => 'hijack'])->assertNotFound();
        $this->actingAs($operative)->delete("/ops/{$op->public_id}/steps/{$otherStep->id}")->assertNotFound();
        $this->actingAs($operative)->put("/ops/{$op->public_id}/waypoints/{$otherWp->id}", ['title' => 'hijack'])->assertNotFound();
        $this->actingAs($operative)->delete("/ops/{$op->public_id}/waypoints/{$otherWp->id}")->assertNotFound();
        $this->assertDatabaseHas('op_steps', ['id' => $otherStep->id, 'text' => 'Deploy']);
        $this->assertDatabaseHas('op_waypoints', ['id' => $otherWp->id, 'title' => 'St Marks']);
    }

    public function test_add_to_every_portal_never_doubles_a_link_from_either_end(): void
    {
        [$operative, $op, $a] = $this->opWith();
        $b = $op->waypoints()->create(['seq' => 2, 'role' => 'spine', 'title' => 'B']);
        $c = $op->waypoints()->create(['seq' => 3, 'role' => 'spine', 'title' => 'C']);
        $d = $op->waypoints()->create(['seq' => 4, 'role' => 'spine', 'title' => 'D']);
        // A already throws to B (so B → A is the same link), and C is already linked to A by an assigned agent
        $op->steps()->create(['phase' => 'run', 'seq' => 2, 'action' => 'link', 'op_waypoint_id' => $a->id, 'links' => [$b->id]]);
        $op->steps()->create(['phase' => 'run', 'seq' => 3, 'action' => 'link', 'op_waypoint_id' => $c->id, 'links' => [$a->id], 'assignee_id' => $operative->id]);

        $this->actingAs($operative)->post("/ops/{$op->public_id}/steps/bulk", ['action' => 'link', 'links' => [$a->id]])->assertRedirect();

        $from = $op->steps()->where('action', 'link')->get()->filter(fn ($s) => ($s->links[0] ?? null) === $a->id)->pluck('op_waypoint_id')->sort()->values()->all();
        $this->assertSame([$c->id, $d->id], $from); // only D was new; B is already joined to A
    }
}
