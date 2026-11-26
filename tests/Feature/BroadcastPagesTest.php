<?php

use App\Enums\BroadcastStatus;
use App\Enums\RecipientStatus;
use App\Models\User;
use App\Models\WahaConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

test('guests cannot manage broadcasts', function () {
    $this->get(route('broadcasts.index'))->assertRedirect('/login');
    $this->post(route('broadcasts.store'), [])->assertRedirect('/login');
});

test('store validates draft', function () {
    $this->actingAs(admin());

    // Unsupported placeholder rejected at validation time.
    $this->post(route('broadcasts.store'), [
        'name' => 'X',
        'type' => 'text',
        'template_text' => 'Hi {firstname}!',
    ])->assertInvalid(['template_text']);

    // Image broadcasts require valid image media.
    $this->post(route('broadcasts.store'), [
        'name' => 'X',
        'type' => 'image',
        'template_text' => 'promo',
        'media_file_id' => 999999,
    ])->assertInvalid(['media_file_id']);

    $this->assertDatabaseCount('broadcasts', 0);
});

test('queue requires valid draft and pauses recipients check', function () {
    $this->actingAs(admin());
    Queue::fake();

    // A draft without recipients cannot be queued.
    $empty = makeBroadcast();
    $this->post(route('broadcasts.queue', $empty), [
        'recipients' => [['chat_id' => 'not-valid']],
    ])->assertInvalid(['recipients']);

    // Local numbers are rejected with an explanation at queue time.
    $this->post(route('broadcasts.queue', $empty), [
        'recipients' => [['chat_id' => '081234567890']],
    ])->assertInvalid(['recipients.0.chat_id']);

    $this->assertDatabaseHas('broadcasts', ['id' => $empty->id, 'status' => 'draft']);
});

test('queued campaign payload is immutable', function () {
    $this->actingAs(admin());
    Queue::fake();

    WahaConnection::singleton()->forceFill(['base_url' => 'http://waha.test', 'session' => 'default', 'revision' => 1, 'last_test_status' => 'working'])->save();

    $broadcast = makeBroadcast();
    $this->post(route('broadcasts.queue', $broadcast), [
        'recipients' => [
            ['chat_id' => '628111111111@c.us', 'name' => 'Andi'],
            ['chat_id' => '120363021234567890@g.us', 'name' => 'Team'],
        ],
    ])->assertRedirect();

    // (debug block removed)
    expect($broadcast->fresh()->status->value)->toBe('queued');

    // Editing a queued campaign is refused.
    $this->put(route('broadcasts.update', $broadcast), [
        'name' => 'Tampered',
        'type' => 'text',
        'template_text' => 'changed',
    ])->assertForbidden();

    expect($broadcast->fresh()->template_text)->toBe('Hi {name}!');
});

test('unauthorized action and pause resume cancel routes', function () {
    $user = User::factory()->unverified()->create();
    $this->actingAs($user);

    $broadcast = makeBroadcast(['status' => BroadcastStatus::Running]);
    $this->post(route('broadcasts.pause', $broadcast))->assertRedirect('/email/verify');
});

test('show renders progress and recipient states', function () {
    $this->actingAs(admin());

    $broadcast = makeBroadcast(['status' => BroadcastStatus::Running]);
    $broadcast->recipients()->createMany([
        ['chat_id' => '1@c.us', 'rendered_text' => 'Hi Andi!', 'status' => RecipientStatus::Sent, 'sent_at' => now()],
        ['chat_id' => '2@c.us', 'rendered_text' => 'Hi there!', 'status' => RecipientStatus::Pending],
        ['chat_id' => '3@c.us', 'rendered_text' => 'Hi Budi!', 'status' => RecipientStatus::Unknown],
        ['chat_id' => '4@c.us', 'rendered_text' => 'Hi Citra!', 'status' => RecipientStatus::Failed],
    ]);

    $page = $this->get(route('broadcasts.show', $broadcast));
    $page->assertOk();

    $props = json_decode(json_encode($page->inertiaPage()['props']), true);

    expect($props['broadcast']['counts']['sent'])->toBe(1);
    expect($props['broadcast']['counts']['pending'])->toBe(1);
    expect($props['broadcast']['counts']['unknown'])->toBe(1);
    expect($props['broadcast']['counts']['failed'])->toBe(1);
    expect($props['recipients']['data'][0]['rendered_text'] ?? $props['recipients']['data']['0']['rendered_text'] ?? null)->toBe('Hi Andi!');
});

test('resolve recipient does not auto resume campaign', function () {
    $this->actingAs(admin());

    $broadcast = makeBroadcast(['status' => BroadcastStatus::Paused]);
    $recipient = $broadcast->recipients()->create([
        'chat_id' => '1@c.us',
        'rendered_text' => 'x',
        'status' => RecipientStatus::Unknown,
    ]);

    $this->post(route('broadcasts.recipients.resolve', [$broadcast, $recipient]), [
        'decision' => 'mark_sent',
        'note' => 'Verified on the phone.',
    ])->assertRedirect();

    expect($recipient->fresh()->status->value)->toBe('sent');
    expect($broadcast->fresh()->status->value)->toBe('paused', 'Resolution must not auto-resume the campaign.');

    // A note is mandatory.
    $other = $broadcast->recipients()->create([
        'chat_id' => '2@c.us',
        'rendered_text' => 'x',
        'status' => RecipientStatus::Unknown,
    ]);

    $this->post(route('broadcasts.recipients.resolve', [$broadcast, $other]), [
        'decision' => 'mark_sent',
        'note' => '',
    ])->assertInvalid(['note']);

    expect($other->fresh()->status->value)->toBe('unknown');
});
