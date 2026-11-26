<?php

use App\Actions\Stories\ClaimStory;
use App\Actions\Stories\CompleteStory;
use App\Actions\Stories\ResolveStory;
use App\Enums\SendAttemptOutcome;
use App\Enums\SendAttemptSubject;
use App\Enums\StoryStatus;
use App\Jobs\SendStoryJob;
use App\Models\MediaFile;
use App\Models\S3Connection;
use App\Models\SchedulerRun;
use App\Models\SendAttempt;
use App\Models\Story;
use App\Models\User;
use App\Models\WahaConnection;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaUrlResolver;
use App\Services\Sending\SessionSendGate;
use App\Services\Waha\ConnectionRepository;
use App\Services\Waha\DTO\ConnectionSnapshot;
use App\Services\Waha\DTO\SendResult;
use App\Services\Waha\WahaClient;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

afterEach(function () {
    Carbon::setTestNow();

});

/**
 * Configured connection whose last test passed WORKING at revision 1.
 */
function makeWorkingConnection(int $revision = 1): WahaConnection
{
    return WahaConnection::singleton()->forceFill([
        'base_url' => 'http://waha.test',
        'api_key' => 'key',
        'session' => 'default',
        'revision' => $revision,
        'last_test_status' => 'working',
        'last_test_at' => now(),
    ])->save() ? WahaConnection::singleton() : WahaConnection::singleton();
}

function makeScheduledStory(array $overrides = []): Story
{
    $story = new Story;
    $story->forceFill(array_merge([
        'type' => 'text',
        'text' => 'Hello',
        'scheduled_at' => now()->subMinute(),
        'status' => StoryStatus::Pending,
        'attempts' => 0,
        'connection_revision' => 1,
    ], $overrides));
    $story->save();

    return $story;
}

function runStoryJob(Story $story): void
{
    (new SendStoryJob($story->id))->handle(
        app(ConnectionRepository::class),
        app(ClaimStory::class),
        app(CompleteStory::class),
        app(WahaClient::class),
        app(SessionSendGate::class),
        app(MediaUrlResolver::class),
        app(MediaStorage::class),
    );
}

test('dispatcher selects due marks boundary and expires', function () {
    Carbon::setTestNow('2026-11-01 12:00:00');
    Queue::fake();

    $due = makeScheduledStory(['scheduled_at' => now()->subMinute()]);
    $future = makeScheduledStory(['scheduled_at' => now()->addHour()]);

    // Exact 7-day boundary is still sendable; one second older is expired.
    $boundary = makeScheduledStory(['scheduled_at' => now()->subDays(7)]);
    $tooOld = makeScheduledStory(['scheduled_at' => now()->subDays(7)->subSecond()]);

    $this->artisan('waha:send-stories')->assertSuccessful();

    Queue::assertPushed(SendStoryJob::class, 2);
    Queue::assertPushed(SendStoryJob::class, fn (SendStoryJob $job) => $job->storyId === $due->id);
    Queue::assertPushed(SendStoryJob::class, fn (SendStoryJob $job) => $job->storyId === $boundary->id);
    Queue::assertNotPushed(SendStoryJob::class, fn (SendStoryJob $job) => $job->storyId === $future->id);

    expect($tooOld->fresh()->status)->toBe(StoryStatus::Expired);
    expect($future->fresh()->status)->toBe(StoryStatus::Pending);

    $run = SchedulerRun::latest('id')->first();
    expect($run)->not->toBeNull();
    expect($run->status->value)->toBe('succeeded');
    expect($run->processed_count)->toBe(3);
});

test('dispatcher is quiet when nothing due', function () {
    Queue::fake();
    $this->artisan('waha:send-stories')->assertSuccessful();
    Queue::assertNothingPushed();

    expect(SchedulerRun::latest('id')->firstOrFail()->status->value === 'succeeded')->toBeTrue();
});

test('successful send persists ids', function () {
    makeWorkingConnection();
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['id' => 'msg-1', 'key' => ['id' => 'key-1']], 200)]);

    $story = makeScheduledStory();
    runStoryJob($story);

    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Sent);
    expect($story->waha_message_id)->toBe('msg-1');
    expect($story->waha_key_id)->toBe('key-1');
    expect($story->attempts)->toBe(1);
    expect($story->sent_at)->not->toBeNull();

    $attempt = SendAttempt::firstOrFail();
    expect($attempt->outcome)->toBe(SendAttemptOutcome::Sent);
    expect($attempt->message_id)->toBe('msg-1');
    expect($attempt->finished_at)->not->toBeNull();
});

test('send fails with explicit cause when media is no longer sendable', function () {
    makeWorkingConnection();
    Http::preventStrayRequests();

    // Legacy local-disk row: previews still work, but there is no URL a
    // remote WAHA could fetch, so the story must fail explicitly instead
    // of WAHA being handed a dead URL.
    $media = MediaFile::create([
        'disk' => 'public',
        'path' => 'stories/2026/10/legacy.jpg',
        'original_name' => 'legacy.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 100,
        'created_by' => User::factory()->create()->id,
    ]);

    $story = makeScheduledStory(['type' => 'image', 'media_file_id' => $media->id]);
    runStoryJob($story);

    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Failed);
    expect($story->last_error_code)->toBe('media_unavailable');
    $this->assertStringContainsString('no longer available', (string) $story->last_error);
    expect($story->next_attempt_at)->toBeNull();
    expect($story->attempts)->toBe(0, 'A missing URL must not burn a send attempt.');
    Http::assertNothingSent();

    $this->assertDatabaseHas('story_logs', [
        'story_id' => $story->id,
        'event' => 'failed_held',
    ]);
});

test('send fails with disabled storage variant message', function () {
    makeWorkingConnection();
    Http::preventStrayRequests();
    swapMediaStorageWithFake();
    S3Connection::singleton()->forceFill([
        'enabled' => false, 'key' => 'k', 'secret' => 's', 'bucket' => 'b',
    ])->save();

    $media = MediaFile::create([
        'disk' => 's3', 'path' => 'stories/2026/11/x.jpg', 'original_name' => 'x.jpg',
        'mime_type' => 'image/jpeg', 'size_bytes' => 1, 'created_by' => User::factory()->create()->id,
    ]);

    $story = makeScheduledStory(['type' => 'image', 'media_file_id' => $media->id]);
    runStoryJob($story);

    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Failed);
    expect($story->last_error_code)->toBe('media_unavailable');
    $this->assertStringContainsString('disabled or not configured', (string) $story->last_error);
});

test('dispatcher does not redispatch stories held for admin', function () {
    Queue::fake();

    // Held rows are Failed with no retry scheduled (deterministic
    // rejections, media no longer sendable): they wait for an explicit
    // admin retry and must leave the due set — otherwise every tick
    // re-queues a no-op job forever.
    makeScheduledStory([
        'status' => StoryStatus::Failed,
        'next_attempt_at' => null,
        'last_error' => 'held for admin',
    ]);

    $this->artisan('waha:send-stories')->assertSuccessful();
    Queue::assertNotPushed(SendStoryJob::class);

    // A retryable failure whose backoff has elapsed is due again.
    $retryable = makeScheduledStory([
        'status' => StoryStatus::Failed,
        'next_attempt_at' => now()->subMinute(),
    ]);

    $this->artisan('waha:send-stories')->assertSuccessful();
    Queue::assertPushed(SendStoryJob::class, fn (SendStoryJob $job) => $job->storyId === $retryable->id);
    Queue::assertPushed(SendStoryJob::class, 1);
});

test('media unavailable failure writes the log once', function () {
    makeWorkingConnection();
    Http::preventStrayRequests();

    $media = MediaFile::create([
        'disk' => 'public',
        'path' => 'stories/2026/10/legacy.jpg',
        'original_name' => 'legacy.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 100,
        'created_by' => User::factory()->create()->id,
    ]);

    $story = makeScheduledStory(['type' => 'image', 'media_file_id' => $media->id]);

    // A duplicate worker (e.g. queued before the first finished) must
    // not append a second failure log for the same cause.
    runStoryJob($story);
    runStoryJob($story->fresh());

    expect($story->fresh()->status)->toBe(StoryStatus::Failed);
    expect($story->logs()->where('event', 'failed_held')->count())->toBe(1);
});

test('credential failure holds without burning attempts', function () {
    // Last connection test failed: sends are held, attempts not burned.
    $connection = WahaConnection::singleton();
    $connection->forceFill([
        'base_url' => 'http://waha.test',
        'api_key' => 'key',
        'last_test_status' => 'failing',
    ])->save();

    Http::preventStrayRequests();

    $story = makeScheduledStory();
    runStoryJob($story);

    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Pending);
    expect($story->attempts)->toBe(0);
    Http::assertNothingSent();

    $this->assertDatabaseHas('story_logs', [
        'story_id' => $story->id,
        'event' => 'held',
    ]);
});

test('revision mismatch holds old work', function () {
    // Current target moved to revision 2; the story targets revision 1.
    makeWorkingConnection(revision: 2);
    Http::preventStrayRequests();

    $story = makeScheduledStory();
    runStoryJob($story);

    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Pending);
    expect($story->attempts)->toBe(0);
    Http::assertNothingSent();
    $this->assertDatabaseHas('story_logs', [
        'story_id' => $story->id,
        'event' => 'held',
    ]);
});

test('attempt cap and safe backoff', function () {
    makeWorkingConnection();
    Http::preventStrayRequests();

    // Rate limited without Retry-After: safe ladder 60s then 300s.
    Http::fake(['*' => Http::response(['message' => 'slow down'], 429)]);

    $story = makeScheduledStory();
    runStoryJob($story);
    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Failed);
    expect($story->attempts)->toBe(1);
    expect($story->next_attempt_at->timestamp)->toEqualWithDelta(now()->addSeconds(60)->timestamp, 1);

    $story->forceFill(['next_attempt_at' => now()->subMinute()])->save();
    runStoryJob($story);
    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Failed);
    expect($story->attempts)->toBe(2);
    expect($story->next_attempt_at->timestamp)->toEqualWithDelta(now()->addSeconds(300)->timestamp, 1);

    // Third failure hits the cap: failed_max, no fourth attempt.
    $story->forceFill(['next_attempt_at' => now()->subMinute()])->save();
    runStoryJob($story);
    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::FailedMax);
    expect($story->attempts)->toBe(3);
    expect($story->next_attempt_at)->toBeNull();

    // The claim refuses a fourth attempt even when forced due.
    runStoryJob($story);
    expect($story->fresh()->attempts)->toBe(3);
    Http::assertSentCount(3);
});

test('deterministic rejection is held without auto retry', function () {
    makeWorkingConnection();
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['message' => 'invalid font'], 422)]);

    $story = makeScheduledStory();
    runStoryJob($story);

    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Failed);
    expect($story->attempts)->toBe(1);
    expect($story->next_attempt_at)->toBeNull('Deterministic rejections must not auto-loop.');
    expect($story->last_error_code)->toBe('request_rejected');
});

test('timeout becomes unknown without auto retry', function () {
    makeWorkingConnection();
    Http::preventStrayRequests();

    // If anything retried, the second stub would succeed with an id and
    // the story would become sent — the asserts below would fail.
    Http::fakeSequence('*')
        ->pushFailedConnection('cURL error 28: timed out')
        ->push(['id' => 'would-prove-retry'], 200);

    $story = makeScheduledStory();
    runStoryJob($story);

    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Unknown);
    expect($story->last_error_code)->toBe('network_timeout');
    expect($story->next_attempt_at)->toBeNull();
    expect($story->attempts)->toBe(1);

    $attempt = SendAttempt::firstOrFail();
    expect($attempt->outcome)->toBe(SendAttemptOutcome::Unknown);
});

test('stale sending becomes unknown not pending', function () {
    Carbon::setTestNow('2026-11-01 12:00:00');

    $story = makeScheduledStory([
        'status' => StoryStatus::Sending,
        'attempts' => 1,
        'attempt_token' => 'stale-token',
        'sending_started_at' => now()->subMinutes(20),
    ]);

    SendAttempt::create([
        'attempt_token' => 'stale-token',
        'subject_type' => SendAttemptSubject::Story,
        'subject_id' => $story->id,
        'connection_revision' => 1,
        'started_at' => now()->subMinutes(20),
        'outcome' => SendAttemptOutcome::Started,
    ]);

    $this->artisan('waha:recover-stale-sends', ['--minutes' => 15])->assertSuccessful();

    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Unknown);
    expect($story->attempt_token)->toBeNull();
    expect($story->last_error_code)->toBe('stale_sending_recovered');

    $attempt = SendAttempt::where('attempt_token', 'stale-token')->firstOrFail();
    expect($attempt->outcome)->toBe(SendAttemptOutcome::Unknown);
    expect($attempt->finished_at)->not->toBeNull();
});

test('worker crash after acceptance heals from proof', function () {
    $story = makeScheduledStory(['status' => StoryStatus::Sending]);

    // The worker died after WAHA accepted the send but before completing
    // the story row; the attempt evidence survived.
    SendAttempt::create([
        'attempt_token' => 'crashed-token',
        'subject_type' => SendAttemptSubject::Story,
        'subject_id' => $story->id,
        'connection_revision' => 1,
        'started_at' => now()->subMinutes(30),
        'finished_at' => now()->subMinutes(29),
        'outcome' => SendAttemptOutcome::Sent,
        'message_id' => 'proof-msg',
        'key_id' => 'proof-key',
    ]);

    Http::preventStrayRequests();

    // The dispatcher's claim path heals from proof without new HTTP.
    $claim = app(ClaimStory::class);
    expect($claim->handle($story->id, app(ConnectionRepository::class)->snapshot()))->toBeNull();

    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Sent);
    expect($story->waha_message_id)->toBe('proof-msg');
    Http::assertNothingSent();
});

test('stale worker token cannot overwrite newer attempt', function () {
    $story = makeScheduledStory([
        'status' => StoryStatus::Sending,
        'attempt_token' => 'new-token',
        'attempts' => 2,
        'sending_started_at' => now(),
    ]);

    // A stale worker from attempt one tries to complete with the old token.
    $complete = app(CompleteStory::class);
    $result = new SendResult(messageId: 'stale-msg', keyId: null);

    expect($complete->handle($story->id, 'old-token', $result))->toBeFalse();

    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Sending);
    expect($story->attempt_token)->toBe('new-token');
    expect($story->waha_message_id)->toBeNull();
});

test('resolve unknown requires note and audits decisions', function () {
    $resolve = app(ResolveStory::class);

    $story = makeScheduledStory(['status' => StoryStatus::Unknown]);

    $this->expectException(InvalidArgumentException::class);
    $resolve->handle($story, 'mark_sent', '  ');
});

test('resolve mark sent uses proof or admin confirmation', function () {
    $resolve = app(ResolveStory::class);

    // With stored proof: ids restored, no fabrication.
    $story = makeScheduledStory(['status' => StoryStatus::Unknown]);

    SendAttempt::create([
        'attempt_token' => 'proof-token',
        'subject_type' => SendAttemptSubject::Story,
        'subject_id' => $story->id,
        'connection_revision' => 1,
        'started_at' => now()->subMinutes(10),
        'finished_at' => now()->subMinutes(9),
        'outcome' => SendAttemptOutcome::Sent,
        'message_id' => 'real-id',
        'key_id' => 'real-key',
    ]);

    $resolve->handle($story, 'mark_sent', 'Verified in WhatsApp by admin.');

    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Sent);
    expect($story->waha_message_id)->toBe('real-id');

    // Without proof: admin confirmation recorded, no invented WAHA id.
    $other = makeScheduledStory(['status' => StoryStatus::Unknown]);

    $resolve->handle($other, 'mark_sent', 'Checked the phone; status was posted.');

    $other = $other->fresh();
    expect($other->status)->toBe(StoryStatus::Sent);
    expect($other->waha_message_id)->toBeNull();

    $this->assertDatabaseHas('story_logs', [
        'story_id' => $other->id,
        'event' => 'resolved_mark_sent',
    ]);
});

test('resolve retry acknowledges duplication risk', function () {
    $resolve = app(ResolveStory::class);
    $story = makeScheduledStory(['status' => StoryStatus::Unknown, 'attempts' => 2]);

    $resolve->handle($story, 'retry', 'Admin accepts possible duplicate.');

    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Pending);
    expect($story->attempts)->toBe(0);
    expect($story->next_attempt_at)->toBeNull();

    $this->assertDatabaseHas('story_logs', [
        'story_id' => $story->id,
        'event' => 'resolved_retry',
    ]);
});

test('session gate serializes and pacing waits', function () {
    $snapshot = new ConnectionSnapshot('http://waha.test', null, null, null, 'default', 1, []);
    $gate = app(SessionSendGate::class);

    $first = $gate->acquire($snapshot);
    expect($first)->not->toBeNull();

    // Same session: second acquisition fails while the lease is held.
    expect($gate->acquire($snapshot))->toBeNull();

    // Release is safe and re-acquisition works.
    $first->release();
    $second = $gate->acquire($snapshot);
    expect($second)->not->toBeNull();
    $second->release();

    // Pacing timestamp: next allowed send moves into the future.
    expect($gate->nextAllowedAt($snapshot))->toBeNull();
    $gate->recordPacing($snapshot, 20);
    expect($gate->nextAllowedAt($snapshot)->isFuture())->toBeTrue();
});
