<?php

use App\Enums\StoryStatus;
use App\Jobs\RecordWorkerHeartbeatJob;
use App\Models\AppSetting;
use App\Models\Story;
use Carbon\Carbon;
use Illuminate\Foundation\Console\QueuedCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

afterEach(function () {
    Carbon::setTestNow();

});

function makeStory(array $overrides = []): Story
{
    $story = new Story;
    $story->forceFill(array_merge([
        'type' => 'text',
        'text' => 'x',
        'scheduled_at' => now(),
        'status' => StoryStatus::Pending,
        'attempts' => 0,
        'connection_revision' => 1,
    ], $overrides));
    $story->save();

    return $story;
}

test('counts respect display timezone and unknown is separate', function () {
    Carbon::setTestNow('2026-11-01 10:00:00');
    // 17:00 Jakarta
    AppSetting::singleton()->forceFill(['display_timezone' => 'Asia/Jakarta'])->save();

    // "Today" in Asia/Jakarta spans 2026-11-01 00:00..23:59 +07.
    $todaySent = makeStory([
        'status' => StoryStatus::Sent,
        'sent_at' => Carbon::rawParse('2026-11-01 08:00:00', 'Asia/Jakarta')->utc(),
        'scheduled_at' => Carbon::rawParse('2026-11-01 07:00:00', 'Asia/Jakarta')->utc(),
    ]);

    // 20:00 Jakarta on Nov 1 is still Nov 1 in the display timezone.
    makeStory(['scheduled_at' => Carbon::rawParse('2026-11-01 20:00:00', 'Asia/Jakarta')->utc()]);

    $pendingFuture = makeStory(['scheduled_at' => now()->addHour()]);
    $failed = makeStory(['status' => StoryStatus::Failed, 'scheduled_at' => now()->subDays(2)]);
    $failedMax = makeStory(['status' => StoryStatus::FailedMax, 'scheduled_at' => now()->subDays(2)]);
    $unknown = makeStory(['status' => StoryStatus::Unknown, 'scheduled_at' => now()->subDays(2)]);
    $sentMonth = makeStory([
        'status' => StoryStatus::Sent,
        'scheduled_at' => now()->subDays(2),
        'sent_at' => Carbon::rawParse('2026-10-20 09:00:00', 'Asia/Jakarta')->utc(),
    ]);

    $this->actingAs(admin());

    $page = $this->get(route('dashboard'));
    $page->assertOk();

    $props = json_decode(json_encode($page->inertiaPage()['props']), true);

    expect($props['counts']['today_total'])->toBe(3);
    expect($props['counts']['sent_today'])->toBe(1);
    expect($props['counts']['pending'])->toBe(2);
    expect($props['counts']['failed'])->toBe(2);
    expect($props['counts']['failed_max'])->toBe(1);

    // Unknown must never be folded into failed.
    expect($props['counts']['unknown'])->toBe(1);

    // Current display month (November Jakarta) excludes the Oct 20 send.
    expect($props['counts']['sent_month'])->toBe(1);

    // Upcoming is ordered by scheduled time ascending: the failed retry
    // (scheduled two days ago) comes first; all pending rows are listed.
    expect($props['upcoming'][0]['id'])->toBe($failed->id);
    $upcomingIds = array_column($props['upcoming'], 'id');
    expect($upcomingIds)->toContain($pendingFuture->id);
});

test('stale worker heartbeat is visible', function () {
    $this->actingAs(admin());

    // Fresh heartbeat.
    Cache::put(RecordWorkerHeartbeatJob::CACHE_KEY, now()->toAtomString(), now()->addDay());
    $props = json_decode(json_encode($this->get(route('dashboard'))->inertiaPage()['props']), true);
    expect($props['worker']['stale'])->toBeFalse();

    // Heartbeat older than the interval means no worker is consuming.
    Cache::put(RecordWorkerHeartbeatJob::CACHE_KEY, now()->subMinutes(15)->toAtomString(), now()->addDay());
    $props = json_decode(json_encode($this->get(route('dashboard'))->inertiaPage()['props']), true);
    expect($props['worker']['stale'])->toBeTrue();
});

test('manual scheduler trigger auth and queued dispatch', function () {
    // Guests cannot trigger the scheduler.
    $this->post(route('scheduler.run'))->assertRedirect('/login');

    Queue::fake();

    // Authorized: dispatches the same dispatcher as a queued command —
    // never executing HTTP work inside the UI request.
    $this->actingAs(admin());
    $this->post(route('scheduler.run'))->assertRedirect();

    Queue::assertPushed(QueuedCommand::class, function ($job): bool {
        $data = (fn () => $this->data)->call($job);

        return ($data[0] ?? null) === 'waha:send-stories';
    });
});
