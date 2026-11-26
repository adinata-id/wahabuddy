<?php

use App\Enums\StoryStatus;
use App\Models\Story;
use App\Services\Waha\ConnectionRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeStoryWithStatus(StoryStatus $status): Story
{
    $story = new Story;
    $story->forceFill([
        'type' => 'text',
        'text' => 'x',
        'scheduled_at' => now()->addDay(),
        'status' => $status,
        'attempts' => $status === StoryStatus::Failed ? 2 : 0,
        'connection_revision' => 1,
    ]);
    $story->save();

    return $story;
}

test('guests cannot bulk update', function () {
    $this->post(route('stories.bulk'), ['action' => 'cancel', 'ids' => [1]])
        ->assertRedirect('/login');

    $this->postJson(route('stories.bulk'), ['action' => 'cancel', 'ids' => [1]])
        ->assertUnauthorized();
});

test('bulk cancel applies only to eligible stories', function () {
    $this->actingAs(admin());

    $pending = makeStoryWithStatus(StoryStatus::Pending);
    $failed = makeStoryWithStatus(StoryStatus::Failed);
    $sent = makeStoryWithStatus(StoryStatus::Sent);
    $sending = makeStoryWithStatus(StoryStatus::Sending);

    $response = $this->postJson(route('stories.bulk'), [
        'action' => 'cancel',
        'ids' => [$pending->id, $failed->id, $sent->id, $sending->id],
    ]);

    $response->assertOk()->assertJson(['updated' => 2, 'skipped' => 2]);

    expect($pending->fresh()->status)->toBe(StoryStatus::Canceled);
    expect($failed->fresh()->status)->toBe(StoryStatus::Canceled);
    expect($pending->fresh()->next_attempt_at)->toBeNull();

    // Ineligible rows are untouched.
    expect($sent->fresh()->status)->toBe(StoryStatus::Sent);
    expect($sending->fresh()->status)->toBe(StoryStatus::Sending);

    // Every applied change is audited.
    $this->assertDatabaseHas('story_logs', ['story_id' => $pending->id, 'event' => 'canceled']);
    $this->assertDatabaseHas('story_logs', ['story_id' => $failed->id, 'event' => 'canceled']);
});

test('bulk retry opens new cycles', function () {
    $this->actingAs(admin());

    $failedMax = makeStoryWithStatus(StoryStatus::FailedMax);
    $canceled = makeStoryWithStatus(StoryStatus::Canceled);
    $unknown = makeStoryWithStatus(StoryStatus::Unknown);

    $response = $this->postJson(route('stories.bulk'), [
        'action' => 'retry',
        'ids' => [$failedMax->id, $canceled->id, $unknown->id],
    ]);

    $response->assertOk()->assertJson(['updated' => 2, 'skipped' => 1]);

    expect($failedMax->fresh()->status)->toBe(StoryStatus::Pending);
    expect($failedMax->fresh()->attempts)->toBe(0);
    expect($canceled->fresh()->status)->toBe(StoryStatus::Pending);
    expect($unknown->fresh()->status)->toBe(StoryStatus::Unknown, 'Unknown must be resolved explicitly, never bulk-retried.');
});

test('bulk delete skips sending and unknown', function () {
    $this->actingAs(admin());

    $pending = makeStoryWithStatus(StoryStatus::Pending);
    $unknown = makeStoryWithStatus(StoryStatus::Unknown);
    $sending = makeStoryWithStatus(StoryStatus::Sending);

    $response = $this->postJson(route('stories.bulk'), [
        'action' => 'delete',
        'ids' => [$pending->id, $unknown->id, $sending->id],
    ]);

    $response->assertOk()->assertJson(['updated' => 1, 'skipped' => 2]);

    $this->assertDatabaseMissing('stories', ['id' => $pending->id]);
    $this->assertDatabaseHas('stories', ['id' => $unknown->id]);
    $this->assertDatabaseHas('stories', ['id' => $sending->id]);
});

test('bulk validates action and ids', function () {
    $this->actingAs(admin());

    $this->postJson(route('stories.bulk'), ['action' => 'explode', 'ids' => [1]])
        ->assertStatus(422)->assertInvalid(['action']);

    $this->postJson(route('stories.bulk'), ['action' => 'cancel', 'ids' => []])
        ->assertStatus(422)->assertInvalid(['ids']);
});

test('bulk set status updates eligible stories', function () {
    $this->actingAs(admin());

    $sent = makeStoryWithStatus(StoryStatus::Sent);
    $pending = makeStoryWithStatus(StoryStatus::Pending);
    $alreadyCanceled = makeStoryWithStatus(StoryStatus::Canceled);
    $sending = makeStoryWithStatus(StoryStatus::Sending);
    $unknown = makeStoryWithStatus(StoryStatus::Unknown);

    $response = $this->postJson(route('stories.bulk'), [
        'action' => 'set_status',
        'status' => 'canceled',
        'ids' => [$sent->id, $pending->id, $alreadyCanceled->id, $sending->id, $unknown->id],
    ]);

    $response->assertOk()->assertJson(['updated' => 2, 'skipped' => 3]);

    expect($sent->fresh()->status)->toBe(StoryStatus::Canceled);
    expect($pending->fresh()->status)->toBe(StoryStatus::Canceled);

    // Already-target, in-flight, and unknown rows are untouched.
    expect($alreadyCanceled->fresh()->status)->toBe(StoryStatus::Canceled);
    expect($sending->fresh()->status)->toBe(StoryStatus::Sending);
    expect($unknown->fresh()->status)->toBe(StoryStatus::Unknown);

    // Every override is audited with the transition.
    $log = $sent->logs()->where('event', 'status_overridden')->first();
    expect($log)->not->toBeNull();
    expect($log->context['from'])->toBe('sent');
    expect($log->context['to'])->toBe('canceled');
    $this->assertDatabaseHas('story_logs', ['story_id' => $pending->id, 'event' => 'status_overridden']);
});

test('bulk set status pending resets attempt cycle', function () {
    $this->actingAs(admin());

    $failed = makeStoryWithStatus(StoryStatus::Failed);
    $failed->forceFill([
        'last_error' => 'connection refused',
        'last_error_code' => 'ECONNREFUSED',
        'next_attempt_at' => now()->addMinutes(5),
    ])->save();

    $this->postJson(route('stories.bulk'), [
        'action' => 'set_status',
        'status' => 'pending',
        'ids' => [$failed->id],
    ])->assertOk()->assertJson(['updated' => 1, 'skipped' => 0]);

    $fresh = $failed->fresh();
    expect($fresh->status)->toBe(StoryStatus::Pending);
    expect($fresh->attempts)->toBe(0);
    expect($fresh->next_attempt_at)->toBeNull();
    expect($fresh->last_error)->toBeNull();
    expect($fresh->last_error_code)->toBeNull();
    expect($fresh->connection_revision)->toBe(app(ConnectionRepository::class)->current()->revision);
});

test('bulk set status sent sets sent at without fabricating ids', function () {
    $this->actingAs(admin());

    $pending = makeStoryWithStatus(StoryStatus::Pending);

    $this->postJson(route('stories.bulk'), [
        'action' => 'set_status',
        'status' => 'sent',
        'ids' => [$pending->id],
    ])->assertOk()->assertJson(['updated' => 1, 'skipped' => 0]);

    $fresh = $pending->fresh();
    expect($fresh->status)->toBe(StoryStatus::Sent);
    expect($fresh->sent_at)->not->toBeNull();
    expect($fresh->waha_message_id)->toBeNull('A WAHA id is never fabricated.');
    expect($fresh->waha_key_id)->toBeNull('A WAHA key id is never fabricated.');
});

test('bulk set status validates target status', function () {
    $this->actingAs(admin());

    // Manual override may never target the job-owned or resolve-only states.
    $this->postJson(route('stories.bulk'), ['action' => 'set_status', 'status' => 'sending', 'ids' => [1]])
        ->assertStatus(422)->assertInvalid(['status']);

    $this->postJson(route('stories.bulk'), ['action' => 'set_status', 'status' => 'unknown', 'ids' => [1]])
        ->assertStatus(422)->assertInvalid(['status']);

    // The target status is required for the set_status action.
    $this->postJson(route('stories.bulk'), ['action' => 'set_status', 'ids' => [1]])
        ->assertStatus(422)->assertInvalid(['status']);
});
