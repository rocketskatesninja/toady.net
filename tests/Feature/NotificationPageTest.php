<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Op;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class NotificationPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_page_opens(): void
    {
        $this->actingAs($this->mkUser(['callsign' => 'Nyx', 'faction' => 'ENL']))->get('/notifications')
            ->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Notifications', false));
    }

    public function test_the_all_ops_feed_names_each_op_and_only_links_where_you_can_go(): void
    {
        $me = $this->mkUser(['callsign' => 'Nyx', 'faction' => 'ENL']);
        $mine = Op::createFor($me, ['name' => 'Mine', 'type' => 'any_order']);
        $other = Op::createFor($this->mkUser(['callsign' => 'Lead', 'faction' => 'ENL']), ['name' => 'Other', 'type' => 'any_order']);
        $add = fn (string $type, ?Op $op, string $url) => Notification::create([
            'user_id' => $me->id, 'op_id' => $op?->id, 'type' => $type, 'title' => $type, 'url' => $url,
        ]);
        $add('task', $mine, '/mine');
        $add('mention', $other, '/left-that-op');
        $add('invite', $other, '/invites/1');
        $add('report', null, '/admin/reports');

        $feed = $this->actingAs($me)->getJson('/notifications/feed')->assertOk()->json();
        $items = collect($feed['items'])->keyBy('type');

        $this->assertSame(4, $feed['unread']);
        $this->assertCount(4, $items);
        $this->assertSame(['Mine', '/mine'], [$items['task']['op'], $items['task']['url']]);
        $this->assertSame(['Other', null], [$items['mention']['op'], $items['mention']['url']]);
        $this->assertSame('/invites/1', $items['invite']['url']);
        $this->assertSame([null, '/admin/reports'], [$items['report']['op'], $items['report']['url']]);
    }
}
