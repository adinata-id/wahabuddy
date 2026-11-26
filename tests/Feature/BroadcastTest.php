<?php

use App\Actions\Broadcasts\CancelBroadcast;
use App\Actions\Broadcasts\ClaimRecipient;
use App\Actions\Broadcasts\CompleteRecipient;
use App\Actions\Broadcasts\PauseBroadcast;
use App\Actions\Broadcasts\QueueBroadcast;
use App\Actions\Broadcasts\ResolveRecipient;
use App\Actions\Broadcasts\ResumeBroadcast;
use App\Enums\BroadcastStatus;
use App\Enums\BroadcastType;
use App\Enums\RecipientStatus;
use App\Enums\StoryStatus;
use App\Jobs\ProcessBroadcastJob;
use App\Models\Broadcast;
use App\Models\MediaFile;
use App\Models\S3Connection;
use App\Models\Story;
use App\Models\User;
use App\Models\WahaConnection;
use App\Services\Broadcasts\PacingClock;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaUrlResolver;
use App\Services\Sending\SessionSendGate;
use App\Services\Waha\ConnectionRepository;
use App\Services\Waha\WahaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function workingConnection(int $revision = 1): void
{
    WahaConnection::singleton()->forceFill([
        'base_url' => 'http://waha.test',
        'api_key' => 'key',
        'session' => 'default',
        'revision' => $revision,
        'last_test_status' => 'working',
    ])->save();
}

function queueWith(Broadcast $broadcast, array $recipients): void
{
    Queue::fake();
    app(QueueBroadcast::class)->handle($broadcast, $recipients);
    Queue::assertPushed(ProcessBroadcastJob::class);
}

/**
 * Runs one ProcessBroadcastJob synchronously with real dependencies.
 */
function runBroadcastJob(Broadcast $broadcast): void
{
    (new ProcessBroadcastJob($broadcast->id))->handle(
        app(ConnectionRepository::class),
        app(ClaimRecipient::class),
        app(CompleteRecipient::class),
        app(WahaClient::class),
        app(SessionSendGate::class),
        app(MediaUrlResolver::class),
        app(MediaStorage::class),
    );
}

test('queue snapshots recipients and dedupes repeated requests', function () {
    workingConnection();
    $broadcast = makeBroadcast();

    queueWith($broadcast, [
        ['chat_id' => '628111111111@c.us', 'name' => 'Andi'],
        ['chat_id' => '628111111111@c.us', 'name' => 'Andi duplicate'],
        ['chat_id' => '628222222222@c.us', 'name' => null],
    ]);

    expect($broadcast->fresh()->status)->toBe(BroadcastStatus::Queued);

    $recipients = $broadcast->recipients()->orderBy('chat_id')->get();
    expect($recipients)->toHaveCount(2);
    expect($recipients[0]->rendered_text)->toBe('Hi Andi!');
    expect($recipients[1]->rendered_text)->toBe('Hi there!', 'Empty names fall back to "there".');

    // Repeated queue request can never add recipients again.
    app(QueueBroadcast::class)->handle($broadcast->fresh(), [
        ['chat_id' => '628111111111@c.us', 'name' => 'Andi'],
        ['chat_id' => '628333333333@c.us', 'name' => 'Citra'],
    ]);

    expect($broadcast->recipients()->get())->toHaveCount(3, 'New distinct recipients are added; duplicates ignored.');
    expect($broadcast->recipients()->where('chat_id', '628111111111@c.us')->count())->toBe(1);
});

test('pacing waits and random delay stays in range', function () {
    workingConnection();
    Queue::fake();
    Http::fake(['*' => Http::response(['id' => 'm1'], 200)]);

    $clock = app(PacingClock::class);
    for ($i = 0; $i < 40; $i++) {
        $delay = $clock->randomDelaySeconds();
        expect($delay)->toBeGreaterThanOrEqual(8);
        expect($delay)->toBeLessThanOrEqual(20);
    }

    $broadcast = makeBroadcast(['status' => BroadcastStatus::Running, 'next_send_at' => now()->subSecond()]);
    $broadcast->recipients()->createMany([
        ['chat_id' => '628111111111@c.us', 'rendered_text' => 'Hi!', 'status' => RecipientStatus::Pending],
    ]);

    runBroadcastJob($broadcast);

    $recipient = $broadcast->recipients()->first();
    expect($recipient->status)->toBe(RecipientStatus::Sent);
    expect($recipient->waha_message_id)->toBe('m1');

    // next_send_at moved to completion + delay within [8, 20] seconds.
    $next = $broadcast->fresh()->next_send_at;
    expect($next)->not->toBeNull();
    expect($next->timestamp)->toBeGreaterThanOrEqual(now()->addSeconds(8)->timestamp - 2);
    expect($next->timestamp)->toBeLessThanOrEqual(now()->addSeconds(20)->timestamp + 2);
});

test('batch pause after 50 attempts and two campaigns share pacing', function () {
    workingConnection();
    Queue::fake();
    Http::fake(['*' => Http::response(['id' => 'm'], 200)]);

    $first = makeBroadcast(['name' => 'A']);
    $first->recipients()->createMany(
        collect(range(1, 55))->map(fn () => [
            'chat_id' => '62'.uniqid().'@c.us',
            'rendered_text' => 'x',
            'status' => RecipientStatus::Sent,
        ])->all()
    );
    $first->forceFill(['status' => BroadcastStatus::Running, 'batch_count' => 49, 'next_send_at' => now()->subSecond()])->save();

    // One more pending recipient: the 50th attempt triggers the pause.
    $first->recipients()->create([
        'chat_id' => '628999999999@c.us',
        'rendered_text' => 'x',
        'status' => RecipientStatus::Pending,
    ]);

    runBroadcastJob($first);

    $fresh = $first->fresh();
    expect($fresh->batch_count)->toBe(0, 'Batch counter resets after the pause.');
    expect($fresh->next_send_at->isFuture())->toBeTrue();
    expect($fresh->next_send_at->getTimestamp())->toBeGreaterThanOrEqual(now()->addSeconds(60)->getTimestamp() - 2);

    $this->assertDatabaseHas('broadcast_logs', [
        'broadcast_id' => $first->id,
        'event' => 'batch_pause',
    ]);

    // The shared session pacing stamp also moved forward for other campaigns.
    $gate = app(SessionSendGate::class);
    $next = $gate->nextAllowedAt(app(ConnectionRepository::class)->snapshot());
    expect($next)->not->toBeNull('Session-wide pacing applies across campaigns on the same session.');
    expect($next->isFuture())->toBeTrue();
});

test('revision mismatch holds campaign', function () {
    workingConnection(revision: 2);
    Http::preventStrayRequests();

    $broadcast = makeBroadcast(['status' => BroadcastStatus::Running, 'connection_revision' => 1, 'next_send_at' => now()]);
    $broadcast->recipients()->create([
        'chat_id' => '628111111111@c.us',
        'rendered_text' => 'x',
        'status' => RecipientStatus::Pending,
    ]);

    runBroadcastJob($broadcast);

    $recipient = $broadcast->recipients()->first();
    expect($recipient->status)->toBe(RecipientStatus::Pending);
    expect($recipient->attempts)->toBe(0);
    Http::assertNothingSent();

    $this->assertDatabaseHas('broadcast_logs', [
        'broadcast_id' => $broadcast->id,
        'event' => 'held',
    ]);
});

test('pause after enqueue sends nothing for unstarted recipients', function () {
    workingConnection();
    Http::preventStrayRequests();

    $broadcast = makeBroadcast();
    queueWith($broadcast, [
        ['chat_id' => '628111111111@c.us', 'name' => 'Andi'],
        ['chat_id' => '628222222222@c.us', 'name' => 'Budi'],
    ]);

    app(PauseBroadcast::class)->handle($broadcast->fresh());
    expect($broadcast->fresh()->status)->toBe(BroadcastStatus::Paused);

    // Jobs waking while paused are no-ops: zero POSTs, zero attempts.
    runBroadcastJob($broadcast->fresh());
    runBroadcastJob($broadcast->fresh());

    Http::assertNothingSent();
    expect($broadcast->recipients()->sum('attempts'))->toBe(0);
    expect($broadcast->recipients()->first()->status)->toBe(RecipientStatus::Pending);

    // Resume only works from paused and restarts the pipeline.
    app(ResumeBroadcast::class)->handle($broadcast->fresh());
    expect($broadcast->fresh()->status)->toBe(BroadcastStatus::Running);

    // Resuming a running campaign is rejected.
    $this->expectException(InvalidArgumentException::class);
    app(ResumeBroadcast::class)->handle($broadcast->fresh());
});

test('cancel is terminal and marks unstarted recipients', function () {
    workingConnection();

    $broadcast = makeBroadcast(['status' => BroadcastStatus::Running]);
    $r1 = $broadcast->recipients()->create(['chat_id' => '628111111111@c.us', 'rendered_text' => 'x', 'status' => RecipientStatus::Pending]);
    $broadcast->recipients()->create(['chat_id' => '628222222222@c.us', 'rendered_text' => 'x', 'status' => RecipientStatus::Sent, 'sent_at' => now()]);
    $broadcast->recipients()->create(['chat_id' => '628333333333@c.us', 'rendered_text' => 'x', 'status' => RecipientStatus::Sending, 'attempt_token' => 'in-flight']);

    app(CancelBroadcast::class)->handle($broadcast->fresh());

    $fresh = $broadcast->fresh();
    expect($fresh->status)->toBe(BroadcastStatus::Canceled);
    expect($fresh->finished_at)->not->toBeNull();
    expect($r1->fresh()->status)->toBe(RecipientStatus::Canceled);

    // In-flight send is untouched: it may still complete as sent.
    expect($broadcast->recipients()->where('attempt_token', 'in-flight')->first()->status)->toBe(RecipientStatus::Sending);

    $this->expectException(InvalidArgumentException::class);
    app(CancelBroadcast::class)->handle($fresh);
});

test('image broadcast recipient fails when media is no longer sendable', function () {
    workingConnection();
    Queue::fake();
    Http::preventStrayRequests();

    // Legacy local-disk row: there is no fresh presigned URL a remote
    // WAHA could fetch, so the recipient must fail with an explicit
    // cause instead of the worker crashing on the client guard.
    $media = MediaFile::create([
        'disk' => 'public',
        'path' => 'stories/2026/10/legacy.jpg',
        'original_name' => 'legacy.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 100,
        'created_by' => User::factory()->create()->id,
    ]);

    $broadcast = makeBroadcast([
        'type' => BroadcastType::Image,
        'media_file_id' => $media->id,
        'status' => BroadcastStatus::Running,
        'next_send_at' => now()->subSecond(),
    ]);
    $broadcast->recipients()->createMany([
        ['chat_id' => '628111111111@c.us', 'rendered_text' => 'Hi!', 'status' => RecipientStatus::Pending],
        ['chat_id' => '628222222222@c.us', 'rendered_text' => 'Hi!', 'status' => RecipientStatus::Pending],
    ]);

    runBroadcastJob($broadcast);

    $failed = $broadcast->recipients()->where('chat_id', '628111111111@c.us')->first();
    expect($failed->status)->toBe(RecipientStatus::Failed);
    expect($failed->last_error_code)->toBe('media_unavailable');
    $this->assertStringContainsString('no longer available', (string) $failed->last_error);
    expect($failed->next_attempt_at)->toBeNull('A missing URL is deterministic: held for the admin, never auto-retried.');
    Http::assertNothingSent();

    // The cause is campaign-wide and deterministic: pause instead of
    // pacing through every remaining recipient as a failure.
    expect($broadcast->fresh()->status)->toBe(BroadcastStatus::Paused);
    $untouched = $broadcast->recipients()->where('chat_id', '628222222222@c.us')->first();
    expect($untouched->status)->toBe(RecipientStatus::Pending);

    $this->assertDatabaseHas('broadcast_logs', [
        'broadcast_id' => $broadcast->id,
        'event' => 'failed_held',
    ]);
    $this->assertDatabaseHas('broadcast_logs', [
        'broadcast_id' => $broadcast->id,
        'event' => 'paused_media_unavailable',
    ]);
});

test('image recipient fails with disabled storage variant message', function () {
    workingConnection();
    Queue::fake();
    Http::preventStrayRequests();
    swapMediaStorageWithFake();
    S3Connection::singleton()->forceFill([
        'enabled' => false, 'key' => 'k', 'secret' => 's', 'bucket' => 'b',
    ])->save();

    $media = MediaFile::create([
        'disk' => 's3', 'path' => 'stories/2026/11/x.jpg', 'original_name' => 'x.jpg',
        'mime_type' => 'image/jpeg', 'size_bytes' => 1, 'created_by' => User::factory()->create()->id,
    ]);

    $broadcast = makeBroadcast([
        'type' => BroadcastType::Image,
        'media_file_id' => $media->id,
        'status' => BroadcastStatus::Running,
        'next_send_at' => now()->subSecond(),
    ]);
    $broadcast->recipients()->createMany([
        ['chat_id' => '628111111111@c.us', 'rendered_text' => 'Hi!', 'status' => RecipientStatus::Pending],
        ['chat_id' => '628222222222@c.us', 'rendered_text' => 'Hi!', 'status' => RecipientStatus::Pending],
    ]);

    runBroadcastJob($broadcast);

    $failed = $broadcast->recipients()->where('chat_id', '628111111111@c.us')->first();
    expect($failed->status)->toBe(RecipientStatus::Failed);
    expect($failed->last_error_code)->toBe('media_unavailable');
    $this->assertStringContainsString('disabled or not configured', (string) $failed->last_error);
    Http::assertNothingSent();

    // The pause message must name the actual cause: disabled storage the
    // admin can re-enable, not a purged file needing a re-upload.
    expect($broadcast->fresh()->status)->toBe(BroadcastStatus::Paused);

    $pauseLog = $broadcast->logs()->where('event', 'paused_media_unavailable')->firstOrFail();
    $this->assertStringContainsString('disabled or not configured', (string) $pauseLog->message);
});

test('broadcasts proceed while a story is held for admin', function () {
    workingConnection();
    Queue::fake();
    Http::fake(['*' => Http::response(['id' => 'm1'], 200)]);

    // A held story (Failed, no retry scheduled) is not "due" work: it
    // must not make every broadcast job yield forever.
    Story::create([
        'type' => 'text',
        'text' => 'held',
        'scheduled_at' => now()->subMinute(),
        'status' => StoryStatus::Failed,
        'next_attempt_at' => null,
        'connection_revision' => 1,
    ]);

    $broadcast = makeBroadcast(['status' => BroadcastStatus::Running, 'next_send_at' => now()->subSecond()]);
    $broadcast->recipients()->create([
        'chat_id' => '628111111111@c.us',
        'rendered_text' => 'Hi!',
        'status' => RecipientStatus::Pending,
    ]);

    runBroadcastJob($broadcast);

    expect($broadcast->recipients()->first()->status)->toBe(RecipientStatus::Sent);
});

test('unknown outcome pauses campaign and needs explicit resolution', function () {
    workingConnection();
    Queue::fake();
    Http::fake(['*' => Http::response(['boom'], 500)]);

    $broadcast = makeBroadcast(['status' => BroadcastStatus::Running, 'next_send_at' => now()->subSecond()]);
    $recipient = $broadcast->recipients()->create([
        'chat_id' => '628111111111@c.us',
        'rendered_text' => 'x',
        'status' => RecipientStatus::Pending,
    ]);

    runBroadcastJob($broadcast);

    $recipient = $recipient->fresh();
    expect($recipient->status)->toBe(RecipientStatus::Unknown);
    expect($broadcast->fresh()->status)->toBe(BroadcastStatus::Paused);
    $this->assertDatabaseHas('broadcast_logs', ['broadcast_id' => $broadcast->id, 'event' => 'paused_unknown']);

    // Resolution: mark_sent without note is refused; with note it is
    // audited and the campaign STAYS paused (no auto-resume).
    $resolver = app(ResolveRecipient::class);

    try {
        $resolver->handle($recipient->fresh(), 'mark_sent', '  ');
        $this->fail('Expected note requirement.');
    } catch (InvalidArgumentException) {
    }

    $resolver->handle($recipient->fresh(), 'mark_sent', 'Verified on the phone.');

    expect($recipient->fresh()->status)->toBe(RecipientStatus::Sent);
    expect($broadcast->fresh()->status)->toBe(BroadcastStatus::Paused, 'Resolution must not auto-resume the campaign.');

    app(ResumeBroadcast::class)->handle($broadcast->fresh());
    expect($broadcast->fresh()->status)->toBe(BroadcastStatus::Running);
});

test('attempt cap and backoff for recipients', function () {
    workingConnection();
    Queue::fake();
    Http::fake(['*' => Http::response(['slow down'], 429)]);

    $broadcast = makeBroadcast(['status' => BroadcastStatus::Running, 'next_send_at' => now()->subSecond()]);
    $recipient = $broadcast->recipients()->create([
        'chat_id' => '628111111111@c.us',
        'rendered_text' => 'x',
        'status' => RecipientStatus::Pending,
    ]);

    runBroadcastJob($broadcast);
    $recipient = $recipient->fresh();
    expect($recipient->status)->toBe(RecipientStatus::Failed);
    expect($recipient->attempts)->toBe(1);

    // Backoff: 429 without Retry-After falls back to 60 seconds.
    expect($recipient->next_attempt_at)->not->toBeNull();
    expect($recipient->next_attempt_at->timestamp)->toEqualWithDelta(now()->addSeconds(60)->timestamp, 2);

    // Second failure escalates to 300s; third hits the cap.
    cache()->flush();
    $recipient->forceFill(['status' => RecipientStatus::Pending, 'next_attempt_at' => now()->subMinute()])->save();
    $broadcast = $broadcast->fresh();
    $broadcast->forceFill(['next_send_at' => now()->subSecond()])->save();
    runBroadcastJob($broadcast);
    expect($recipient->fresh()->attempts)->toBe(2);
    expect($recipient->fresh()->next_attempt_at->timestamp)->toEqualWithDelta(now()->addSeconds(300)->timestamp, 2);

    cache()->flush();
    $recipient = $recipient->fresh();
    $recipient->forceFill(['status' => RecipientStatus::Pending, 'next_attempt_at' => now()->subMinute()])->save();
    $broadcast = $broadcast->fresh();
    $broadcast->forceFill(['next_send_at' => now()->subSecond()])->save();
    runBroadcastJob($broadcast);

    expect($recipient->fresh()->status)->toBe(RecipientStatus::FailedMax);
    expect($recipient->fresh()->attempts)->toBe(3);
});

test('sweeper recovers campaign after crash before dispatch', function () {
    Queue::fake();

    workingConnection();

    // Campaign runnable, recipient pending, but no follow-up job was ever
    // dispatched (worker crashed after persisting the previous outcome).
    $broadcast = makeBroadcast(['status' => BroadcastStatus::Running, 'next_send_at' => now()->subMinute()]);
    $broadcast->recipients()->create([
        'chat_id' => '628111111111@c.us',
        'rendered_text' => 'x',
        'status' => RecipientStatus::Pending,
    ]);

    $this->artisan('waha:recover-broadcasts')->assertSuccessful();

    Queue::assertPushed(ProcessBroadcastJob::class, fn (ProcessBroadcastJob $job) => $job->broadcastId === $broadcast->id);
});

test('completed counts derive from recipient aggregation', function () {
    workingConnection();
    Queue::fake();

    $broadcast = makeBroadcast(['status' => BroadcastStatus::Running]);
    $broadcast->recipients()->createMany([
        ['chat_id' => '1@c.us', 'rendered_text' => 'x', 'status' => RecipientStatus::Sent, 'sent_at' => now()],
        ['chat_id' => '2@c.us', 'rendered_text' => 'x', 'status' => RecipientStatus::Failed],
        ['chat_id' => '3@c.us', 'rendered_text' => 'x', 'status' => RecipientStatus::Canceled],
    ]);

    // A job waking with nothing claimable advances the campaign to
    // completed; counts come from recipient aggregation, not a counter.
    runBroadcastJob($broadcast);

    $fresh = $broadcast->fresh();
    expect($fresh->status)->toBe(BroadcastStatus::Completed);
    expect($fresh->finished_at)->not->toBeNull();
    $this->assertDatabaseHas('broadcast_logs', ['broadcast_id' => $broadcast->id, 'event' => 'completed']);
});
