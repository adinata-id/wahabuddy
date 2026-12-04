<?php

use App\Enums\StoryStatus;
use App\Jobs\SendStoryJob;
use App\Models\MediaFile;
use App\Models\Story;
use App\Services\Waha\ConnectionRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function makeSendNowStory(StoryStatus $status, array $overrides = []): Story
{
    $story = new Story;
    $story->forceFill(array_merge([
        'type' => 'text',
        'text' => 'x',
        'scheduled_at' => now()->addDay(),
        'status' => $status,
        'attempts' => 0,
        'connection_revision' => 1,
    ], $overrides));
    $story->save();

    return $story;
}

test('send now queues a future story and lifts a revision hold', function () {
    Queue::fake();
    $this->actingAs(admin());
    $this->freezeSecond();

    $connection = app(ConnectionRepository::class)->current();
    $connection->forceFill(['revision' => 3])->save();

    $story = makeSendNowStory(StoryStatus::Pending);

    $this->post(route('stories.send-now', $story))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'story-send-now');

    $fresh = $story->refresh();
    expect($fresh->status)->toBe(StoryStatus::Pending)
        ->and($fresh->scheduled_at->equalTo(now()))->toBeTrue()
        ->and($fresh->connection_revision)->toBe(3);

    Queue::assertPushed(SendStoryJob::class, fn (SendStoryJob $job) => $job->storyId === $story->id);
    $this->assertDatabaseHas('story_logs', ['story_id' => $story->id, 'event' => 'send_now']);
});

test('send now opens a fresh cycle for expired and failed max stories', function (StoryStatus $status) {
    Queue::fake();
    $this->actingAs(admin());

    $story = makeSendNowStory($status, [
        'scheduled_at' => now()->subDays(10),
        'attempts' => 3,
        'last_error' => 'boom',
    ]);

    $this->post(route('stories.send-now', $story))->assertSessionHasNoErrors();

    $fresh = $story->refresh();
    expect($fresh->status)->toBe(StoryStatus::Pending)
        ->and($fresh->attempts)->toBe(0)
        ->and($fresh->last_error)->toBeNull()
        ->and($fresh->scheduled_at->isFuture())->toBeFalse()
        ->and($fresh->scheduled_at->gt(now()->subMinute()))->toBeTrue();

    Queue::assertPushed(SendStoryJob::class);
})->with([StoryStatus::Expired, StoryStatus::FailedMax]);

test('send now refuses in flight and finished stories', function (StoryStatus $status) {
    Queue::fake();
    $this->actingAs(admin());

    $story = makeSendNowStory($status);

    $this->post(route('stories.send-now', $story))->assertSessionHasErrors('story');

    expect($story->refresh()->status)->toBe($status);
    Queue::assertNothingPushed();
})->with([StoryStatus::Sending, StoryStatus::Unknown, StoryStatus::Sent]);

test('send now refuses stories whose media was purged', function () {
    Queue::fake();
    $this->actingAs(admin());

    $media = MediaFile::create([
        'disk' => 'public',
        'path' => 'stories/2026/10/gone.jpg',
        'original_name' => 'gone.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 100,
        'created_by' => admin()->id,
        'purged_at' => now(),
    ]);
    $story = makeSendNowStory(StoryStatus::Canceled, ['type' => 'image', 'media_file_id' => $media->id]);

    $this->post(route('stories.send-now', $story))->assertSessionHasErrors('story');

    expect($story->refresh()->status)->toBe(StoryStatus::Canceled);
    Queue::assertNothingPushed();
});

test('guests cannot send now', function () {
    $story = makeSendNowStory(StoryStatus::Pending);

    $this->post(route('stories.send-now', $story))->assertRedirect('/login');
});
