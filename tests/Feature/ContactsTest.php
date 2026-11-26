<?php

use App\Enums\ContactType;
use App\Models\Contact;
use App\Models\User;
use App\Models\WahaConnection;
use App\Services\Broadcasts\RecipientInput;
use App\Services\Broadcasts\TemplateRenderer;
use App\Services\Contacts\ContactSyncService;
use App\Services\Waha\ConnectionRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('sync is paginated normalizes and preserves groups', function () {
    WahaConnection::singleton()->forceFill([
        'base_url' => 'http://waha.test',
        'session' => 'default',
        'revision' => 1,
    ])->save();

    Http::fake([
        'waha.test/api/contacts/all?*' => Http::sequence()
            ->push([
                ['chatId' => '6281111111111@c.us', 'name' => 'Andi'],
                ['chatId' => '6282222222222@c.us', 'pushname' => 'Budi'],
                ['chatId' => 'not-a-chat-id'],
                ['chatId' => '6283333333333@lid'],
            ], 200)
            ->push([
                ['id' => '12036302@g.us', 'subject' => 'Group A'],
            ], 200)
            ->push([], 200),
        'waha.test/api/default/chats' => Http::response([
            ['id' => '12036399@g.us', 'name' => 'Group B'],
            ['id' => '6281111111111@c.us'],
        ], 200),
    ]);

    $result = app(ContactSyncService::class)->sync(
        app(ConnectionRepository::class)->snapshot(),
        perPage: 2,
    );

    expect($result['synced'])->toBe(4);
    expect($result['skipped_invalid'])->toBe(2);
    expect($result['pages'])->toBe(2, 'Short page (fewer than perPage) ends pagination.');

    $andi = Contact::where('chat_id', '6281111111111@c.us')->firstOrFail();
    expect($andi->type)->toBe(ContactType::Contact);
    expect($andi->name)->toBe('Andi');

    $group = Contact::where('chat_id', '12036399@g.us')->firstOrFail();
    expect($group->type)->toBe(ContactType::Group);

    // Sync never opts anyone in.
    $this->assertDatabaseHas('contacts', ['chat_id' => '6281111111111@c.us', 'opted_in_at' => null]);
});

test('repeated sync upserts without duplicating', function () {
    WahaConnection::singleton()->forceFill([
        'base_url' => 'http://waha.test',
        'session' => 'default',
        'revision' => 1,
    ])->save();

    Http::fake([
        'waha.test/api/contacts/all?*' => Http::sequence()
            ->push([['chatId' => '6281111111111@c.us', 'name' => 'Andi']], 200)
            ->push([['chatId' => '6281111111111@c.us', 'name' => 'Andi Updated']], 200),
        'waha.test/api/default/chats' => Http::response([], 200),
    ]);

    $sync = app(ContactSyncService::class);
    $snapshot = app(ConnectionRepository::class)->snapshot();

    $sync->sync($snapshot, perPage: 2);
    $sync->sync($snapshot, perPage: 2);

    expect(Contact::count())->toBe(1);
    expect(Contact::first()->name)->toBe('Andi Updated');
});

test('recipient input normalizes dedupes and rejects local numbers', function () {
    $parsed = RecipientInput::parse('
            +62 811-1111-111
            628111111111
            081234567890
            12345
            120363021234567890@g.us
            user@lid
            someone@example.com
            +628111111111
        ');

    $chatIds = array_column($parsed['valid'], 'chat_id');

    // Digits normalized, + optional, duplicates collapsed.
    expect($chatIds)->toBe(['628111111111@c.us', '120363021234567890@g.us']);
    expect($parsed['valid'][0]['type'])->toBe('contact');
    expect($parsed['valid'][1]['type'])->toBe('group');

    // Local number (leading zero), too-short, @lid, and emails rejected.
    expect($parsed['invalid'])->toContain('081234567890');
    expect($parsed['invalid'])->toContain('12345');
    expect($parsed['invalid'])->toContain('user@lid');
    expect($parsed['invalid'])->toContain('someone@example.com');
});

test('template renderer only supports name', function () {
    expect(TemplateRenderer::render('Hi {name}!', 'Andi'))->toBe('Hi Andi!');
    expect(TemplateRenderer::render('Hi {name}!', null))->toBe('Hi there!');
    expect(TemplateRenderer::render('Hi {name}!', '   '))->toBe('Hi there!');

    // Single substitution pass: a name containing the placeholder is not re-expanded.
    expect(TemplateRenderer::render('Hi {name}!', '{name}'))->toBe('Hi {name}!');

    $this->expectException(InvalidArgumentException::class);
    TemplateRenderer::validate('Hello {firstname} and {name}!');
});

test('opted out contacts are excluded from recipient selection', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $this->actingAs($user);

    $optedIn = Contact::create([
        'connection_revision' => 1,
        'chat_id' => '628111111111@c.us',
        'name' => 'Andi',
        'opted_in_at' => now(),
    ]);

    $optedOut = Contact::create([
        'connection_revision' => 1,
        'chat_id' => '628222222222@c.us',
        'name' => 'Budi',
        'opted_in_at' => now()->subDay(),
        'opted_out_at' => now(),
    ]);

    // The campaign review endpoint only offers consenting recipients.
    $response = $this->getJson(route('contacts.opted-in'));
    $response->assertOk();

    $chatIds = array_column($response->json('data'), 'chat_id');
    expect($chatIds)->toContain($optedIn->chat_id);
    expect($chatIds)->not->toContain($optedOut->chat_id);
});
