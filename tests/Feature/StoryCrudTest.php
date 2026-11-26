<?php

use App\Enums\StoryStatus;
use App\Models\MediaFile;
use App\Models\Story;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('guest cannot manage stories', function () {
    $this->get(route('stories.index'))->assertRedirect('/login');
    $this->post(route('stories.store'), [])->assertRedirect('/login');
});

test('store validates input', function () {
    $this->actingAs(admin());

    $this->post(route('stories.store'), [
        'type' => 'text',
        'text' => str_repeat('x', 701),
        'background_color' => 'not-a-color',
        'font' => 99,
        'scheduled_at' => '2026-11-01 09:00',
    ])->assertInvalid(['text', 'background_color', 'font', 'scheduled_at']);

    $this->post(route('stories.store'), [
        'type' => 'banana',
        'scheduled_at' => '2026-11-01T09:00:00+07:00',
    ])->assertInvalid(['type']);

    // Caption limit for media stories.
    Storage::fake('public');
    $media = MediaFile::create([
        'disk' => 'public',
        'path' => 'stories/2026/10/a.jpg',
        'original_name' => 'a.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 1,
        'created_by' => admin()->id,
    ]);

    $this->post(route('stories.store'), [
        'type' => 'image',
        'media_file_id' => $media->id,
        'text' => str_repeat('c', 501),
        'scheduled_at' => '2026-11-01T09:00:00+07:00',
    ])->assertInvalid(['text']);

    // Image stories require media with a matching image MIME type.
    $video = MediaFile::create([
        'disk' => 'public',
        'path' => 'stories/2026/10/a.mp4',
        'original_name' => 'a.mp4',
        'mime_type' => 'video/mp4',
        'size_bytes' => 1,
        'created_by' => admin()->id,
    ]);

    $this->post(route('stories.store'), [
        'type' => 'image',
        'media_file_id' => $video->id,
        'scheduled_at' => '2026-11-01T09:00:00+07:00',
    ])->assertInvalid(['media_file_id']);

    $this->post(route('stories.store'), [
        'type' => 'image',
        'scheduled_at' => '2026-11-01T09:00:00+07:00',
    ])->assertInvalid(['media_file_id']);

    $this->assertDatabaseCount('stories', 0);
});

test('stores schedule in utc and renders in display timezone', function () {
    // Pin now before the hardcoded schedule dates so they stay in the future.
    $this->travelTo(Carbon::parse('2026-10-15 12:00', 'UTC'));

    $this->actingAs(admin());

    $response = $this->post(route('stories.store'), [
        'type' => 'text',
        'text' => 'Good morning',
        'background_color' => '#38b42f',
        'font' => 1,
        'scheduled_at' => '2026-11-01T09:00:00+07:00',
    ]);

    $response->assertRedirect();

    $story = Story::first();
    expect($story->scheduled_at->format('Y-m-d H:i:s'))->toBe('2026-11-01 02:00:00');
    expect($story->scheduled_at->timezoneName)->toEqual('UTC');

    // Default display timezone Asia/Jakarta renders it back as 09:00.
    $page = $this->get(route('stories.show', $story));
    $page->assertOk();

    $props = json_decode(json_encode($page->inertiaPage()['props']), true);
    expect($props['story']['scheduled_at'])->toBe('2026-11-01T02:00:00+00:00');
    expect($props['story']['scheduled_at_display'])->toBe('2026-11-01 09:00');
    expect($props['story']['display_timezone'])->toBe('Asia/Jakarta');
});

test('edit is limited to unsent stories', function () {
    // Pin now before the hardcoded schedule dates so they stay in the future.
    $this->travelTo(Carbon::parse('2026-10-15 12:00', 'UTC'));

    $this->actingAs(admin());

    $sent = Story::create([
        'type' => 'text',
        'text' => 'already out',
        'scheduled_at' => now()->subHour(),
        'status' => StoryStatus::Sent,
        'sent_at' => now()->subHour(),
        'connection_revision' => 1,
    ]);

    $this->put(route('stories.update', $sent), [
        'type' => 'text',
        'text' => 'tampered',
        'scheduled_at' => '2026-11-01T09:00:00+07:00',
    ])->assertForbidden();

    expect($sent->fresh()->text)->toBe('already out');

    $pending = Story::create([
        'type' => 'text',
        'text' => 'planned',
        'scheduled_at' => now()->addDay(),
        'connection_revision' => 1,
    ]);

    $this->put(route('stories.update', $pending), [
        'type' => 'text',
        'text' => 'planned better',
        'scheduled_at' => '2026-11-02T10:30:00+07:00',
    ])->assertRedirect();

    $pending = $pending->fresh();
    expect($pending->text)->toBe('planned better');
    expect($pending->scheduled_at->format('Y-m-d H:i:s'))->toBe('2026-11-02 03:30:00');
});

test('index paginates and filters', function () {
    $this->actingAs(admin());

    $base = ['connection_revision' => 1];

    Story::create($base + ['type' => 'text', 'text' => 'a', 'scheduled_at' => '2026-11-01T02:00:00+00:00', 'status' => StoryStatus::Pending]);
    Story::create($base + ['type' => 'image', 'scheduled_at' => '2026-11-02T02:00:00+00:00', 'status' => StoryStatus::Sent]);
    Story::create($base + ['type' => 'text', 'text' => 'b', 'scheduled_at' => '2026-12-01T02:00:00+00:00', 'status' => StoryStatus::Failed]);

    $page = $this->get(route('stories.index', ['status' => 'pending']));
    $page->assertOk();
    $props = json_decode(json_encode($page->inertiaPage()['props']), true);
    expect($props['stories']['data'])->toHaveCount(1);
    expect($props['stories']['data'][0]['status'])->toBe('pending');

    $page = $this->get(route('stories.index', ['type' => 'text']));
    $props = json_decode(json_encode($page->inertiaPage()['props']), true);
    expect($props['stories']['data'])->toHaveCount(2);

    $page = $this->get(route('stories.index', ['from' => '2026-11-01', 'to' => '2026-11-30']));
    $props = json_decode(json_encode($page->inertiaPage()['props']), true);
    expect($props['stories']['data'])->toHaveCount(2);
});
