<?php

use App\Enums\StoryStatus;
use App\Models\AppSetting;
use App\Models\MediaFile;
use App\Models\S3Connection;
use App\Models\Story;
use App\Models\User;
use App\Services\Media\MediaStorage;
use Carbon\Carbon;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * The preferences endpoint is throttled 10/min per user and the cache
 * store survives across tests in one process; step the window forward
 * between bursts of saves.
 */
function advanceThrottleWindow(): void
{
    Carbon::setTestNow(now()->addSeconds(61));
}

function eligibleMedia(int $bytes = 100): MediaFile
{
    Storage::fake('public');
    Storage::disk('public')->put('stories/2026/10/eligible.jpg', 'x');

    $media = MediaFile::create([
        'disk' => 'public',
        'path' => 'stories/2026/10/eligible.jpg',
        'original_name' => 'eligible.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => $bytes,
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

/**
 * Form payload for the storage probe endpoint (spec D2): possibly
 * unsaved values exactly as the settings form submits them.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function s3FormPayload(array $overrides = []): array
{
    return array_merge([
        'key' => 'form-key',
        'secret' => 'form-secret',
        'bucket' => 'form-bucket',
        'region' => 'auto',
        'endpoint' => '',
        'use_path_style_endpoint' => true,
    ], $overrides);
}

test('save updates cleanup settings and reschedules next run', function () {
    $this->actingAs(admin());
    AppSetting::singleton()->forceFill(['media_cleanup_next_run_at' => now()->subDay()])->save();

    $this->put(route('settings.preferences.update'), [
        'media_cleanup_enabled' => true,
        'media_cleanup_frequency' => 'daily',
        'media_cleanup_retention_days' => 3,
        'media_cleanup_include_terminal' => false,
    ])->assertRedirect();

    $settings = AppSetting::singleton()->refresh();
    expect($settings->media_cleanup_frequency)->toBe('daily');
    expect($settings->media_cleanup_next_run_at)->not->toBeNull();
    expect($settings->media_cleanup_next_run_at->isFuture())->toBeTrue('Saving the schedule must reschedule immediately.');
});

test('save ignores the removed disk and public base url fields', function () {
    $this->actingAs(admin());

    $this->from(route('settings.index'))
        ->put(route('settings.preferences.update'), [
            'media_disk' => 's3',
            'media_public_base_url' => 'ftp://not-a-web-url',
            'media_cleanup_enabled' => true,
            'media_cleanup_frequency' => 'daily',
            'media_cleanup_retention_days' => 3,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(AppSetting::singleton()->refresh()->media_cleanup_frequency)->toBe('daily');
});

test('check public url endpoint is removed', function () {
    $this->actingAs(admin());

    $this->post('/settings/storage/check-public-url', ['base_url' => 'https://tunnel.example.com'])
        ->assertNotFound();
});

test('save validates cadence shape', function () {
    $this->actingAs(admin());
    advanceThrottleWindow();

    $base = [
        'media_cleanup_enabled' => true,
        'media_cleanup_frequency' => 'weekly',
        'media_cleanup_retention_days' => 3,
    ];

    $this->put(route('settings.preferences.update'), $base)
        ->assertSessionHasErrors('media_cleanup_day');

    $this->put(route('settings.preferences.update'), $base + ['media_cleanup_day' => 7])
        ->assertSessionHasErrors('media_cleanup_day');

    $this->put(route('settings.preferences.update'), ['media_cleanup_frequency' => 'monthly', 'media_cleanup_day' => 29, 'media_cleanup_retention_days' => 3])
        ->assertSessionHasErrors('media_cleanup_day');

    $this->put(route('settings.preferences.update'), ['media_cleanup_frequency' => 'custom', 'media_cleanup_retention_days' => 3])
        ->assertSessionHasErrors('media_cleanup_interval_days');

    $this->put(route('settings.preferences.update'), ['media_cleanup_frequency' => 'weekly', 'media_cleanup_day' => 1, 'media_cleanup_retention_days' => 0])
        ->assertSessionHasErrors('media_cleanup_retention_days');

    $this->put(route('settings.preferences.update'), ['media_cleanup_frequency' => 'hourly', 'media_cleanup_retention_days' => 3])
        ->assertSessionHasErrors('media_cleanup_frequency');
});

test('settings page exposes storage summary', function () {
    $this->actingAs(admin());
    $media = eligibleMedia(250);

    $this->get(route('settings.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('settings/index')
            ->where('storage.cleanup.enabled', true)
            ->where('storage.cleanup.frequency', 'weekly')
            ->where('storage.cleanup.retention_days', 3)
            ->where('storage.estimate.files', 1)
            ->where('storage.estimate.bytes', 250)
            ->where('storage', fn ($storage) => collect($storage)->keys()
                ->doesntContain('capabilities')
                && collect($storage)->keys()->contains('connection'))
            ->where('storage.disk_usage', fn ($usage) => collect($usage)->contains(
                fn ($row) => $row['disk'] === 'public' && (int) $row['files'] === 1 && (int) $row['bytes'] === 250,
            ))
            ->where('storage.recent_runs', [])
        );

    expect(MediaFile::first()->id)->toBe($media->id);
});

test('run cleanup endpoint purges eligible media now', function () {
    $this->actingAs(admin());
    $media = eligibleMedia();

    $this->post(route('settings.storage.cleanup-run'))
        ->assertRedirect();

    Storage::disk('public')->assertMissing('stories/2026/10/eligible.jpg');
    expect($media->refresh()->purged_at)->not->toBeNull();

    $this->assertDatabaseHas('media_cleanup_runs', [
        'trigger' => 'manual',
        'status' => 'completed',
        'files_purged' => 1,
    ]);
});

test('run cleanup endpoint refuses when cleanup is disabled', function () {
    $this->actingAs(admin());
    $media = eligibleMedia();
    AppSetting::singleton()->forceFill(['media_cleanup_enabled' => false])->save();

    $this->post(route('settings.storage.cleanup-run'))
        ->assertSessionHasErrors('storage');

    Storage::disk('public')->assertExists('stories/2026/10/eligible.jpg');
    expect($media->refresh()->purged_at)->toBeNull();
});

test('partial pacing update cannot break min max order', function () {
    $this->actingAs(admin());
    advanceThrottleWindow();
    AppSetting::singleton()->forceFill([
        'broadcast_delay_min' => 30,
        'broadcast_delay_max' => 60,
    ])->save();

    // Only min is submitted; the invariant must still be checked against
    // the stored max, not just against fields present in the request.
    $this->put(route('settings.preferences.update'), ['broadcast_delay_min' => 500])
        ->assertSessionHasErrors('broadcast_delay_max');

    expect(AppSetting::singleton()->refresh()->broadcast_delay_min)->toBe(30);

    // A consistent partial update goes through.
    $this->put(route('settings.preferences.update'), ['broadcast_delay_min' => 40])
        ->assertRedirect();
    expect(AppSetting::singleton()->refresh()->broadcast_delay_min)->toBe(40);
});

test('cadence only save reschedules next run', function () {
    $this->actingAs(admin());
    advanceThrottleWindow();
    AppSetting::singleton()->forceFill([
        'media_cleanup_frequency' => 'weekly',
        'media_cleanup_day' => 1,
        'media_cleanup_next_run_at' => now()->addDays(30),
    ])->save();

    $this->put(route('settings.preferences.update'), ['media_cleanup_frequency' => 'daily'])
        ->assertRedirect();

    $next = AppSetting::singleton()->refresh()->media_cleanup_next_run_at;

    expect($next)->not->toBeNull();
    expect($next->isFuture())->toBeTrue();
    expect($next->diffInDays(now()))->toBeLessThan(2, 'A cadence change must not wait out the old interval.');
});

test('save updates s3 connection settings', function () {
    $this->actingAs(admin());
    advanceThrottleWindow();

    $this->from(route('settings.index'))
        ->put(route('settings.storage.update'), [
            'enabled' => true,
            'key' => 'AKIA-example',
            'secret' => 'top-secret',
            'bucket' => 'media-bucket',
            'region' => 'auto',
            'endpoint' => 'https://acct.r2.cloudflarestorage.com',
            'use_path_style_endpoint' => true,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $row = S3Connection::singleton()->refresh();
    expect($row->enabled)->toBeTrue();
    expect($row->key)->toBe('AKIA-example');
    expect($row->secret)->toBe('top-secret');
    expect($row->bucket)->toBe('media-bucket');
    expect($row->endpoint)->toBe('https://acct.r2.cloudflarestorage.com');
});

test('save keeps blank secret and clears blank non secret fields', function () {
    $this->actingAs(admin());
    advanceThrottleWindow();

    S3Connection::singleton()->forceFill([
        'key' => 'old-key', 'secret' => 'old-secret', 'bucket' => 'old-bucket',
        'endpoint' => 'https://old.example.com', 'region' => 'us-east-1',
    ])->save();

    $this->put(route('settings.storage.update'), [
        'enabled' => true,
        'key' => '',
        'secret' => '',
        'bucket' => 'new-bucket',
        'region' => '',
        'endpoint' => '',
        'use_path_style_endpoint' => false,
    ])->assertRedirect();

    $row = S3Connection::singleton()->refresh();
    expect($row->secret)->toBe('old-secret', 'Blank secret keeps the stored value.');
    expect($row->key)->toBeNull('Blank key clears the stored value.');
    expect($row->endpoint)->toBeNull('Blank endpoint clears the stored value.');
    expect($row->bucket)->toBe('new-bucket');
    expect($row->region)->toBe('auto', 'Blank region falls back to auto.');
    expect((bool) $row->use_path_style_endpoint)->toBeFalse();
});

test('save rejects metadata and non http endpoints', function () {
    $this->actingAs(admin());
    advanceThrottleWindow();

    $this->put(route('settings.storage.update'), ['endpoint' => 'http://169.254.169.254/latest/meta-data'])
        ->assertSessionHasErrors('endpoint');

    advanceThrottleWindow();
    $this->put(route('settings.storage.update'), ['endpoint' => 'ftp://storage.example.com'])
        ->assertSessionHasErrors('endpoint');
});

test('save invalidates stale last test result', function () {
    $this->actingAs(admin());
    advanceThrottleWindow();

    S3Connection::singleton()->forceFill([
        'key' => 'k', 'secret' => 's', 'bucket' => 'b', 'endpoint' => null,
        'use_path_style_endpoint' => true,
        'last_test_status' => 'passed', 'last_test_at' => now(),
    ])->save();

    // Same effective config → result survives.
    $this->put(route('settings.storage.update'), [
        'enabled' => true, 'key' => 'k', 'secret' => '', 'bucket' => 'b',
        'region' => 'auto', 'endpoint' => '', 'use_path_style_endpoint' => true,
    ])->assertRedirect();
    expect(S3Connection::singleton()->refresh()->last_test_status)->toBe('passed');

    // Changed config → result cleared.
    advanceThrottleWindow();
    $this->put(route('settings.storage.update'), [
        'enabled' => true, 'key' => 'k2', 'secret' => '', 'bucket' => 'b',
        'region' => 'auto', 'endpoint' => '', 'use_path_style_endpoint' => true,
    ])->assertRedirect();
    expect(S3Connection::singleton()->refresh()->last_test_status)->toBeNull();
});

test('save clears stale test result when unreadable credentials become readable', function () {
    $this->actingAs(admin());
    advanceThrottleWindow();

    S3Connection::singleton()->forceFill([
        'enabled' => true, 'key' => 'k', 'secret' => 's', 'bucket' => 'b',
        'endpoint' => null, 'use_path_style_endpoint' => true,
        'last_test_status' => 'passed', 'last_test_at' => now(),
    ])->save();

    // Simulate APP_KEY rotation: the stored ciphertext is now garbage.
    DB::table('s3_connections')->update(['secret' => 'not-valid-ciphertext']);

    advanceThrottleWindow();
    $this->put(route('settings.storage.update'), [
        'enabled' => true, 'key' => 'k2', 'secret' => 'new-secret', 'bucket' => 'b2',
        'region' => 'auto', 'endpoint' => '', 'use_path_style_endpoint' => true,
    ])->assertRedirect();

    $row = S3Connection::singleton()->refresh();
    expect($row->last_test_status)->toBeNull();
    expect($row->last_test_at)->toBeNull();
});

test('clear secret endpoint removes only the secret', function () {
    $this->actingAs(admin());

    S3Connection::singleton()->forceFill(['key' => 'k', 'secret' => 's', 'bucket' => 'b'])->save();

    $this->delete(route('settings.storage.clear-secret'))->assertRedirect();

    $row = S3Connection::singleton()->refresh();
    expect($row->secret)->toBeNull();
    expect($row->key)->toBe('k');
});

test('probe reports reachable and persists when matching saved config', function () {
    $this->actingAs(admin());
    advanceThrottleWindow();
    swapMediaStorageWithFake();

    // Saved row carries the SAME credentials the form submits (blank
    // secret falls back to stored — spec D2).
    S3Connection::singleton()->forceFill([
        'enabled' => true, 'key' => 'form-key', 'secret' => 'form-secret', 'bucket' => 'form-bucket',
        'endpoint' => null, 'use_path_style_endpoint' => true,
    ])->save();

    Http::fake(['*' => Http::response('wahabuddy storage probe', 200)]);
    config(['filesystems.disks.public.url' => 'https://app.example.test/storage']);

    $response = $this->postJson(route('settings.storage.test'), s3FormPayload(['secret' => '']));

    $response->assertOk()->assertJsonPath('reachable', true)->assertJsonPath('persisted', true);
    $row = S3Connection::singleton()->refresh();
    expect($row->last_test_status)->toBe('passed');
    expect($row->last_test_at)->not->toBeNull();
});

test('probe falls back to stored key when form key blank', function () {
    $this->actingAs(admin());
    advanceThrottleWindow();
    swapMediaStorageWithFake();

    // The UI never receives the stored key; an untouched form (blank
    // key AND blank secret) must probe the SAVED credentials, so the
    // resolved config hash-matches the row and the result persists.
    S3Connection::singleton()->forceFill([
        'enabled' => true, 'key' => 'stored-key', 'secret' => 'stored-secret', 'bucket' => 'form-bucket',
        'endpoint' => null, 'use_path_style_endpoint' => true,
    ])->save();

    Http::fake(['*' => Http::response('wahabuddy storage probe', 200)]);

    $this->postJson(route('settings.storage.test'), s3FormPayload(['key' => null, 'secret' => '']))
        ->assertOk()
        ->assertJsonPath('reachable', true)
        ->assertJsonPath('persisted', true);

    $row = S3Connection::singleton()->refresh();
    expect($row->last_test_status)->toBe('passed');
    expect($row->last_test_at)->not->toBeNull();
});

test('probe does not persist when form differs from saved config', function () {
    $this->actingAs(admin());
    advanceThrottleWindow();
    swapMediaStorageWithFake();

    S3Connection::singleton()->forceFill([
        'enabled' => true, 'key' => 'other-key', 'secret' => 'form-secret', 'bucket' => 'form-bucket',
        'endpoint' => null, 'use_path_style_endpoint' => true,
    ])->save();

    Http::fake(['*' => Http::response('wahabuddy storage probe', 200)]);

    $this->postJson(route('settings.storage.test'), s3FormPayload())
        ->assertOk()
        ->assertJsonPath('reachable', true)
        ->assertJsonPath('persisted', false);

    expect(S3Connection::singleton()->refresh()->last_test_status)->toBeNull();
});

test('probe reports failure with static message without leaking the host', function () {
    $this->actingAs(admin());
    advanceThrottleWindow();
    swapMediaStorageWithFake();

    // Saved config identical to the form → the FAILED result must also
    // persist (hash-gated, not outcome-gated — spec 3.3 step 5).
    S3Connection::singleton()->forceFill([
        'enabled' => true, 'key' => 'form-key', 'secret' => 'form-secret', 'bucket' => 'form-bucket',
        'endpoint' => 'https://secret-account.r2.cloudflarestorage.com', 'use_path_style_endpoint' => true,
    ])->save();

    Http::fake(['*' => Http::response('gateway unreachable', 502)]);

    $response = $this->postJson(route('settings.storage.test'), s3FormPayload([
        'endpoint' => 'https://secret-account.r2.cloudflarestorage.com',
    ]));

    $response->assertOk()
        ->assertJsonPath('reachable', false)
        ->assertJsonPath('persisted', true)
        ->assertJsonPath('note', fn ($note) => str_contains((string) $note, 'fetch_failed'));
    $this->assertStringNotContainsString('cloudflarestorage', (string) $response->json('note'));

    $row = S3Connection::singleton()->refresh();
    expect($row->last_test_status)->toBe('failed');
    expect($row->last_test_error)->toBe('fetch_failed', 'Stored error is a static code, never a raw message.');
});

test('probe reports write failure before any fetch', function () {
    $this->actingAs(admin());
    advanceThrottleWindow();

    $disk = $this->mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->andReturn(false);
    $disk->shouldReceive('delete')->andReturn(true);
    $this->app->instance(
        MediaStorage::class,
        new MediaStorage(fn () => $disk),
    );
    Http::preventStrayRequests();

    S3Connection::singleton()->forceFill([
        'enabled' => true, 'key' => 'form-key', 'secret' => 'form-secret', 'bucket' => 'form-bucket',
        'endpoint' => null, 'use_path_style_endpoint' => true,
    ])->save();

    $this->postJson(route('settings.storage.test'), s3FormPayload(['secret' => '']))
        ->assertOk()
        ->assertJsonPath('reachable', false)
        ->assertJsonPath('note', fn ($note) => str_contains((string) $note, 'write_failed'));
});

test('probe tests form values even when saved row is disabled', function () {
    $this->actingAs(admin());
    advanceThrottleWindow();
    swapMediaStorageWithFake();

    // Saved row unusable — the probe must still test the FORM values.
    Http::fake(['*' => Http::response('wahabuddy storage probe', 200)]);

    $this->postJson(route('settings.storage.test'), s3FormPayload())
        ->assertOk()
        ->assertJsonPath('reachable', true);
});

test('settings page exposes connection props without secrets', function () {
    $this->actingAs(admin());

    S3Connection::singleton()->forceFill([
        'enabled' => true, 'key' => 'AKIA-abcd1234', 'secret' => 'top-secret', 'bucket' => 'b',
    ])->save();

    $this->get(route('settings.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('storage.connection.enabled', true)
            ->where('storage.connection.has_key', true)
            ->where('storage.connection.has_secret', true)
            ->where('storage.connection.configured', true)
            ->where('storage.connection.credentials_unreadable', false)
            ->where('storage.connection.key_hint', fn ($hint) => str_ends_with((string) $hint, '1234'))
            ->where('storage.connection.bucket', 'b'));

    $response = $this->get(route('settings.index'))->getContent();
    $this->assertStringNotContainsString('top-secret', $response);
    $this->assertStringNotContainsString('AKIA-abcd1234', $response);
});

test('settings page does not report an empty stored secret as configured', function () {
    $this->actingAs(admin());

    S3Connection::singleton()->forceFill([
        'enabled' => false, 'key' => 'AKIA-abcd1234', 'secret' => '', 'bucket' => 'b',
    ])->save();

    $this->get(route('settings.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('storage.connection.has_key', true)
            ->where('storage.connection.has_secret', false)
            ->where('storage.connection.configured', false));
});

test('settings page flags unreadable credentials', function () {
    $this->actingAs(admin());

    S3Connection::singleton()->forceFill([
        'enabled' => true, 'key' => 'k', 'secret' => 's', 'bucket' => 'b',
    ])->save();

    // Simulate APP_KEY rotation.
    DB::table('s3_connections')->update(['secret' => 'not-valid-ciphertext']);

    $this->get(route('settings.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('storage.connection.credentials_unreadable', true)
            ->where('storage.connection.configured', false));
});

test('storage routes redirect guests', function () {
    $this->put(route('settings.storage.update'), [])->assertRedirect('login');
    $this->delete(route('settings.storage.clear-secret'))->assertRedirect('login');
});
