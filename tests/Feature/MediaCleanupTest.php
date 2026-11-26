<?php

use App\Enums\BroadcastStatus;
use App\Enums\StoryStatus;
use App\Models\AppSetting;
use App\Models\Broadcast;
use App\Models\MediaCleanupRun;
use App\Models\MediaFile;
use App\Models\S3Connection;
use App\Models\Story;
use App\Services\Media\MediaUrlResolver;
use App\Services\Media\SentMediaCleanup;
use Carbon\CarbonInterface;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function makeMedia(string $path, int $bytes = 100): MediaFile
{
    Storage::disk('public')->put($path, 'x');

    return MediaFile::create([
        'disk' => 'public',
        'path' => $path,
        'original_name' => basename($path),
        'mime_type' => 'image/jpeg',
        'size_bytes' => $bytes,
        'created_by' => admin()->id,
    ]);
}

function makeStoryForMedia(MediaFile $media, StoryStatus $status, ?CarbonInterface $updatedAt = null): Story
{
    $story = Story::create([
        'type' => 'image',
        'media_file_id' => $media->id,
        'scheduled_at' => now()->subDays(10),
        'status' => $status,
        'sent_at' => $status === StoryStatus::Sent ? now()->subDays(10) : null,
        'connection_revision' => 1,
    ]);

    if ($updatedAt !== null) {
        $story->forceFill(['updated_at' => $updatedAt])->save();
    }

    return $story;
}

function makeBroadcastForMedia(MediaFile $media, BroadcastStatus $status, ?CarbonInterface $updatedAt = null): Broadcast
{
    $broadcast = Broadcast::create([
        'name' => 'Campaign',
        'type' => 'image',
        'media_file_id' => $media->id,
        'template_text' => 'Hello!',
        'status' => $status,
        'connection_revision' => 1,
    ]);

    if ($updatedAt !== null) {
        $broadcast->forceFill(['updated_at' => $updatedAt])->save();
    }

    return $broadcast;
}

/**
 * A purge-eligible media row on the given disk with real fake-disk bytes.
 */
function eligibleMediaOnDisk(string $disk): MediaFile
{
    Storage::fake($disk);
    Storage::disk($disk)->put("stories/2026/11/{$disk}.jpg", 'x');

    $media = MediaFile::create([
        'disk' => $disk,
        'path' => "stories/2026/11/{$disk}.jpg",
        'original_name' => "{$disk}.jpg",
        'mime_type' => 'image/jpeg',
        'size_bytes' => 1,
        'created_by' => admin()->id,
    ]);

    $story = Story::create([
        'type' => 'image',
        'media_file_id' => $media->id,
        'scheduled_at' => now()->subDays(10),
        'status' => StoryStatus::Sent,
        'sent_at' => now()->subDays(10),
        'connection_revision' => 1,
    ]);
    $story->forceFill(['updated_at' => now()->subDays(4)])->save();

    return $media;
}

test('purges storage of sent media past retention and keeps records', function () {
    $this->freezeTime();
    Storage::fake('public');
    $media = makeMedia('stories/2026/10/sent.jpg', 500);
    $story = makeStoryForMedia($media, StoryStatus::Sent, now()->subDays(4));

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true])->assertSuccessful();

    Storage::disk('public')->assertMissing('stories/2026/10/sent.jpg');

    $media->refresh();
    expect($media->purged_at)->not->toBeNull();
    $this->assertDatabaseHas('stories', ['id' => $story->id, 'media_file_id' => $media->id]);
});

test('keeps media of pending and recently sent stories', function () {
    Storage::fake('public');
    $pending = makeMedia('stories/2026/10/pending.jpg');
    makeStoryForMedia($pending, StoryStatus::Pending);

    $freshlySent = makeMedia('stories/2026/10/fresh.jpg');
    makeStoryForMedia($freshlySent, StoryStatus::Sent, now()->subDay());

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true])->assertSuccessful();

    Storage::disk('public')->assertExists('stories/2026/10/pending.jpg');
    Storage::disk('public')->assertExists('stories/2026/10/fresh.jpg');

    $this->assertDatabaseHas('media_files', ['id' => $pending->id, 'purged_at' => null]);
    $this->assertDatabaseHas('media_files', ['id' => $freshlySent->id, 'purged_at' => null]);
});

test('keeps unreferenced uploads for orphan prune', function () {
    Storage::fake('public');
    $orphan = makeMedia('stories/2026/10/orphan.jpg');

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true])->assertSuccessful();

    Storage::disk('public')->assertExists('stories/2026/10/orphan.jpg');
    $this->assertDatabaseHas('media_files', ['id' => $orphan->id, 'purged_at' => null]);
});

test('keeps shared media while any reference is active', function () {
    Storage::fake('public');
    $shared = makeMedia('stories/2026/10/shared.jpg');
    makeStoryForMedia($shared, StoryStatus::Sent, now()->subDays(4));
    makeBroadcastForMedia($shared, BroadcastStatus::Queued, now()->subDays(4));

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true])->assertSuccessful();

    Storage::disk('public')->assertExists('stories/2026/10/shared.jpg');
    $this->assertDatabaseHas('media_files', ['id' => $shared->id, 'purged_at' => null]);
});

test('purges completed broadcast media after retention', function () {
    Storage::fake('public');
    $media = makeMedia('stories/2026/10/broadcast.jpg');
    makeBroadcastForMedia($media, BroadcastStatus::Completed, now()->subDays(5));

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true])->assertSuccessful();

    Storage::disk('public')->assertMissing('stories/2026/10/broadcast.jpg');
    expect($media->refresh()->purged_at)->not->toBeNull();
});

test('includes canceled and expired media only when enabled', function () {
    Storage::fake('public');
    $canceled = makeMedia('stories/2026/10/canceled.jpg');
    makeStoryForMedia($canceled, StoryStatus::Canceled, now()->subDays(6));

    $expired = makeMedia('stories/2026/10/expired.jpg');
    makeStoryForMedia($expired, StoryStatus::Expired, now()->subDays(6));

    $unknown = makeMedia('stories/2026/10/unknown.jpg');
    makeStoryForMedia($unknown, StoryStatus::Unknown, now()->subDays(90));

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true])->assertSuccessful();

    Storage::disk('public')->assertExists('stories/2026/10/canceled.jpg');
    Storage::disk('public')->assertExists('stories/2026/10/expired.jpg');
    Storage::disk('public')->assertExists('stories/2026/10/unknown.jpg');

    AppSetting::singleton()->forceFill(['media_cleanup_include_terminal' => true])->save();

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true])->assertSuccessful();

    Storage::disk('public')->assertMissing('stories/2026/10/canceled.jpg');
    Storage::disk('public')->assertMissing('stories/2026/10/expired.jpg');

    // Unknown outcomes can still heal to sent; their media is never purged.
    Storage::disk('public')->assertExists('stories/2026/10/unknown.jpg');
});

test('dry run deletes nothing but reports', function () {
    Storage::fake('public');
    $media = makeMedia('stories/2026/10/dry.jpg');
    makeStoryForMedia($media, StoryStatus::Sent, now()->subDays(4));

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true, '--dry-run' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('1 file(s), 100 bytes eligible');

    Storage::disk('public')->assertExists('stories/2026/10/dry.jpg');
    $this->assertDatabaseHas('media_files', ['id' => $media->id, 'purged_at' => null]);
    $this->assertDatabaseCount('media_cleanup_runs', 0);
});

test('does nothing when cleanup is disabled', function () {
    Storage::fake('public');
    AppSetting::singleton()->forceFill(['media_cleanup_enabled' => false])->save();

    $media = makeMedia('stories/2026/10/off.jpg');
    makeStoryForMedia($media, StoryStatus::Sent, now()->subDays(4));

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true])->assertSuccessful();

    Storage::disk('public')->assertExists('stories/2026/10/off.jpg');
    $this->assertDatabaseHas('media_files', ['id' => $media->id, 'purged_at' => null]);
});

test('sent media purge skips s3 rows but keeps purging public rows when storage is disabled', function () {
    swapMediaStorageWithFake();
    S3Connection::singleton()->forceFill([
        'enabled' => false, 'key' => 'k', 'secret' => 's', 'bucket' => 'b',
    ])->save();

    $s3Media = eligibleMediaOnDisk('s3');
    $publicMedia = eligibleMediaOnDisk('public');

    expect(app(SentMediaCleanup::class)->purge($s3Media))->toBeFalse();
    expect($s3Media->refresh()->purged_at)->toBeNull('Toggle never deletes or tombstones S3 files (spec D3).');
    Storage::disk('s3')->assertExists('stories/2026/11/s3.jpg');
    expect(app(SentMediaCleanup::class)->purge($publicMedia))->toBeTrue();
    expect($publicMedia->refresh()->purged_at)->not->toBeNull('Legacy public rows keep purging while storage is disabled.');
});

test('orphan prune skips s3 rows entirely when storage is disabled', function () {
    swapMediaStorageWithFake();
    S3Connection::singleton()->forceFill([
        'enabled' => false, 'key' => 'k', 'secret' => 's', 'bucket' => 'b',
    ])->save();

    Storage::disk('s3')->put('stories/2026/11/orphan.jpg', 'x');

    $orphan = MediaFile::create([
        'disk' => 's3', 'path' => 'stories/2026/11/orphan.jpg', 'original_name' => 'orphan.jpg',
        'mime_type' => 'image/jpeg', 'size_bytes' => 1, 'created_by' => admin()->id,
    ]);
    $orphan->forceFill(['created_at' => now()->subDays(2)])->save();

    $this->artisan('wahabuddy:prune-orphan-media')
        ->assertSuccessful()
        ->expectsOutputToContain('Removed 0 orphaned media file(s).');

    // Row and bytes both survive for the next weekly run (spec D3).
    $this->assertDatabaseHas('media_files', ['id' => $orphan->id]);
    Storage::disk('s3')->assertExists('stories/2026/11/orphan.jpg');
});

test('skips when next run is in the future', function () {
    Storage::fake('public');
    AppSetting::singleton()->forceFill(['media_cleanup_next_run_at' => now()->addDay()])->save();

    $media = makeMedia('stories/2026/10/future.jpg');
    makeStoryForMedia($media, StoryStatus::Sent, now()->subDays(4));

    $this->artisan('wahabuddy:prune-sent-media')->assertSuccessful();

    Storage::disk('public')->assertExists('stories/2026/10/future.jpg');
    $this->assertDatabaseHas('media_files', ['id' => $media->id, 'purged_at' => null]);
});

test('initializes next run on first tick without purging', function () {
    Storage::fake('public');
    $settings = AppSetting::singleton();
    expect($settings->media_cleanup_next_run_at)->toBeNull();

    $media = makeMedia('stories/2026/10/first.jpg');
    makeStoryForMedia($media, StoryStatus::Sent, now()->subDays(30));

    $this->artisan('wahabuddy:prune-sent-media')->assertSuccessful();

    // The operator gets one maintenance window to review before the
    // first purge fires.
    Storage::disk('public')->assertExists('stories/2026/10/first.jpg');
    $this->assertDatabaseHas('media_files', ['id' => $media->id, 'purged_at' => null]);

    $settings->refresh();
    expect($settings->media_cleanup_next_run_at)->not->toBeNull();
    expect($settings->media_cleanup_next_run_at->isFuture())->toBeTrue();
});

test('reruns skip media marked purged', function () {
    Storage::fake('public');
    $media = makeMedia('stories/2026/10/once.jpg');
    makeStoryForMedia($media, StoryStatus::Sent, now()->subDays(4));

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true])->assertSuccessful();
    $purgedAt = $media->refresh()->purged_at;

    $this->travel(1)->hours();

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true])->assertSuccessful();

    expect($media->refresh()->purged_at?->toDateTimeString())->toBe($purgedAt->toDateTimeString());
});

test('marks purged when file is already missing', function () {
    Storage::fake('public');
    $media = makeMedia('stories/2026/10/vanished.jpg');
    makeStoryForMedia($media, StoryStatus::Sent, now()->subDays(4));
    Storage::disk('public')->delete('stories/2026/10/vanished.jpg');

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true])->assertSuccessful();

    expect($media->refresh()->purged_at)->not->toBeNull('Already-missing files must still be tombstoned so usage stats converge.');
});

test('leaves purged at null when delete fails', function () {
    Storage::fake('public');
    $media = makeMedia('stories/2026/10/stuck.jpg');
    makeStoryForMedia($media, StoryStatus::Sent, now()->subDays(4));

    $disk = $this->mock(FilesystemAdapter::class);
    $disk->shouldReceive('delete')->with('stories/2026/10/stuck.jpg')->andReturn(false);
    $disk->shouldReceive('exists')->with('stories/2026/10/stuck.jpg')->andReturn(true);
    Storage::shouldReceive('disk')->with('public')->andReturn($disk);

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true])->assertSuccessful();

    expect($media->refresh()->purged_at)->toBeNull();
});

test('caps files per run and reschedules soon', function () {
    Storage::fake('public');
    $settings = AppSetting::singleton();

    foreach (range(1, 3) as $i) {
        $media = makeMedia("stories/2026/10/cap-{$i}.jpg");
        makeStoryForMedia($media, StoryStatus::Sent, now()->subDays(4));
    }

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true, '--max' => 2])->assertSuccessful();

    expect(MediaFile::whereNotNull('purged_at')->count())->toBe(2);
    expect(MediaFile::whereNull('purged_at')->where('path', 'like', 'stories/2026/10/cap-%')->count())->toBe(1);

    $settings->refresh();
    expect($settings->media_cleanup_next_run_at)->not->toBeNull();

    // A capped run must drain the remainder soon, not at the next cadence slot.
    expect($settings->media_cleanup_next_run_at->diffInMinutes(now()))->toBeLessThan(30, 'Capped run should reschedule within minutes.');
});

test('records run history', function () {
    Storage::fake('public');
    $media = makeMedia('stories/2026/10/logged.jpg', 250);
    makeStoryForMedia($media, StoryStatus::Sent, now()->subDays(4));

    $this->artisan('wahabuddy:prune-sent-media', ['--force' => true])->assertSuccessful();

    $this->assertDatabaseHas('media_cleanup_runs', [
        'trigger' => 'manual',
        'status' => 'completed',
        'files_purged' => 1,
        'bytes_freed' => 250,
    ]);
});

test('preview url is null for purged media', function () {
    Storage::fake('public');
    config([
        'app.url' => 'https://app.example.test',
        'filesystems.disks.public.url' => 'https://app.example.test/storage',
    ]);

    $media = makeMedia('stories/2026/10/gone.jpg');
    $media->forceFill(['purged_at' => now()])->save();

    $resolver = app(MediaUrlResolver::class);

    expect($resolver->forPreview($media))->toBeNull();
    expect($resolver->forSend($media))->toBeNull();
});

test('next run at computes utc cadence slots', function () {
    // Wednesday, 2026-10-28, 10:00 UTC — today's 03:05 slot has passed.
    $this->travelTo(Carbon::parse('2026-10-28 10:00', 'UTC'));

    $settings = AppSetting::singleton();
    $cleanup = app(SentMediaCleanup::class);

    $assertSlot = function (array $fields, string $expected) use ($settings, $cleanup) {
        $settings->forceFill($fields)->save();

        expect($cleanup->nextRunAt(now(), $settings)->utc()->format('Y-m-d H:i'))->toBe($expected, json_encode($fields));
    };

    $assertSlot(['media_cleanup_frequency' => 'daily'], '2026-10-29 03:05');
    $assertSlot(['media_cleanup_frequency' => 'weekly', 'media_cleanup_day' => 4], '2026-10-29 03:05');

    // Same weekday as "now": today's slot passed, next week wins.
    $assertSlot(['media_cleanup_frequency' => 'weekly', 'media_cleanup_day' => 3], '2026-11-04 03:05');
    $assertSlot(['media_cleanup_frequency' => 'monthly', 'media_cleanup_day' => 1], '2026-11-01 03:05');
    $assertSlot(['media_cleanup_frequency' => 'custom', 'media_cleanup_interval_days' => 10], '2026-11-07 03:05');

    $this->travelBack();
});

test('next run at is independent of app timezone', function () {
    $this->travelTo(Carbon::parse('2026-10-28 10:00', 'UTC'));
    config(['app.timezone' => 'Asia/Jakarta']);

    $cleanup = app(SentMediaCleanup::class);
    $settings = AppSetting::singleton();
    $settings->forceFill(['media_cleanup_frequency' => 'monthly', 'media_cleanup_day' => 1])->save();

    // The requested calendar day must land on the UTC slot, not drift
    // across the +07:00 zone boundary.
    expect($cleanup->nextRunAt(now(), $settings)->utc()->format('Y-m-d H:i'))->toBe('2026-11-01 03:05');

    $this->travelBack();
});

test('run history is pruned to the newest 100', function () {
    foreach (range(1, 103) as $i) {
        MediaCleanupRun::start('scheduled')->finish($i, $i * 10, 0, false, "run {$i}");
    }

    // Auto-increment ids never restart inside the test transaction, so
    // compare against the ids actually created, not against 1..103.
    $firstId = (int) MediaCleanupRun::query()->min('id');
    $lastId = (int) MediaCleanupRun::query()->max('id');

    MediaCleanupRun::pruneToLimit();

    expect(MediaCleanupRun::count())->toBe(100);
    expect((int) MediaCleanupRun::query()->max('id'))->toBe($lastId);
    $this->assertDatabaseMissing('media_cleanup_runs', ['id' => $firstId]);
});
