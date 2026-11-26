<?php

use App\Enums\StoryStatus;
use App\Models\MediaFile;
use App\Models\Story;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function purgedMedia(): MediaFile
{
    Storage::fake('public');

    return MediaFile::create([
        'disk' => 'public',
        'path' => 'stories/2026/10/purged.jpg',
        'original_name' => 'purged.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 100,
        'created_by' => admin()->id,
        'purged_at' => now(),
    ]);
}

test('story store rejects purged media with 422', function () {
    $this->actingAs(admin());
    $media = purgedMedia();

    $this->post(route('stories.store'), [
        'type' => 'image',
        'media_file_id' => $media->id,
        'text' => 'caption',
        'scheduled_at' => '2026-11-01T09:00:00+07:00',
    ])->assertInvalid(['media_file_id']);

    $this->assertDatabaseCount('stories', 0);
});

test('broadcast store rejects purged media with 422', function () {
    $this->actingAs(admin());
    $media = purgedMedia();

    $this->post(route('broadcasts.store'), [
        'name' => 'Campaign',
        'type' => 'image',
        'template_text' => 'Hello!',
        'media_file_id' => $media->id,
    ])->assertInvalid(['media_file_id']);

    $this->assertDatabaseCount('broadcasts', 0);
});

test('story retry blocked when media is purged', function () {
    $this->actingAs(admin());
    $media = purgedMedia();

    $story = Story::create([
        'type' => 'image',
        'media_file_id' => $media->id,
        'scheduled_at' => now()->subDays(10),
        'status' => StoryStatus::FailedMax,
        'connection_revision' => 1,
    ]);

    $this->post(route('stories.retry', $story))
        ->assertSessionHasErrors('story');

    expect($story->refresh()->status->value)->toBe(StoryStatus::FailedMax->value);
});

test('bulk retry and set pending skip stories with purged media', function () {
    $this->actingAs(admin());
    $media = purgedMedia();

    $story = Story::create([
        'type' => 'image',
        'media_file_id' => $media->id,
        'scheduled_at' => now()->subDays(10),
        'status' => StoryStatus::FailedMax,
        'connection_revision' => 1,
    ]);

    $this->postJson(route('stories.bulk'), [
        'action' => 'retry',
        'ids' => [$story->id],
    ])->assertOk()->assertJsonPath('updated', 0)->assertJsonPath('skipped', 1);

    $this->postJson(route('stories.bulk'), [
        'action' => 'set_status',
        'status' => 'pending',
        'ids' => [$story->id],
    ])->assertOk()->assertJsonPath('updated', 0)->assertJsonPath('skipped', 1);

    expect($story->refresh()->status->value)->toBe(StoryStatus::FailedMax->value);
});

test('recent media pickers exclude purged files', function () {
    $this->actingAs(admin());
    $purged = purgedMedia();

    Storage::disk('public')->put('stories/2026/10/live.jpg', 'x');
    $live = MediaFile::create([
        'disk' => 'public',
        'path' => 'stories/2026/10/live.jpg',
        'original_name' => 'live.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 100,
        'created_by' => $purged->created_by,
    ]);

    $this->get(route('stories.create'))->assertInertia(fn ($page) => $page
        ->where('recent_media', fn ($media) => collect($media)->pluck('id')->all() === [$live->id]));

    $this->get(route('broadcasts.create'))->assertInertia(fn ($page) => $page
        ->where('recent_media', fn ($media) => collect($media)->pluck('id')->all() === [$live->id]));
});
