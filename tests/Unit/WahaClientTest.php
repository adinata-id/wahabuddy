<?php

use App\Enums\BroadcastType;
use App\Enums\StoryType;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\MediaFile;
use App\Models\Story;
use App\Services\Waha\DTO\ConnectionSnapshot;
use App\Services\Waha\Exceptions\WahaRequestException;
use App\Services\Waha\WahaClient;
use Illuminate\Support\Facades\Http;

function snapshot(array $overrides = []): ConnectionSnapshot
{
    return new ConnectionSnapshot(
        baseUrl: $overrides['baseUrl'] ?? 'http://waha.test',
        apiKey: $overrides['apiKey'] ?? 'sekrit-key',
        basicUsername: $overrides['basicUsername'] ?? 'proxyuser',
        basicPassword: $overrides['basicPassword'] ?? 'proxypass',
        session: $overrides['session'] ?? 'default',
        revision: $overrides['revision'] ?? 1,
        capabilities: $overrides['capabilities'] ?? [],
    );
}

function story(StoryType $type, ?MediaFile $media = null): Story
{
    $story = new Story;
    $story->forceFill([
        'type' => $type,
        'text' => 'Hello status',
        'background_color' => '#38b42f',
        'font' => 2,
    ]);
    if ($media !== null) {
        $story->media_file_id = 1;
        $story->setRelation('mediaFile', $media);
    }

    return $story;
}

function media(string $mime, string $originalName = 'media.jpg'): MediaFile
{
    $file = new MediaFile;
    $file->forceFill([
        'mime_type' => $mime,
        'original_name' => $originalName,
    ]);

    return $file;
}

test('exact requests for story and broadcast endpoints', function () {
    Http::preventStrayRequests();
    Http::fake([
        'waha.test/api/default/status/text' => Http::response(json_decode(file_get_contents(base_path('tests/Fixtures/waha/send-result-webjs.json')), true), 200),
        'waha.test/api/default/status/image' => Http::response(['id' => 'image-id'], 200),
        'waha.test/api/default/status/video' => Http::response(['id' => 'video-id'], 200),
        'waha.test/api/default/status/delete' => Http::response(['success' => true], 200),
        'waha.test/api/sendText' => Http::response(['id' => 'text-msg-id'], 200),
        'waha.test/api/sendImage' => Http::response(['id' => 'image-msg-id'], 200),
        'waha.test/api/contacts/all*' => Http::response([['chatId' => '6281@c.us']], 200),
        'waha.test/api/default/chats' => Http::response([['id' => '6281@c.us']], 200),
    ]);

    $client = new WahaClient;
    $connection = snapshot();

    // --- Text story: exact payload per D2.
    $result = $client->sendStory($connection, story(StoryType::Text), null);
    expect($result->messageId)->toBe('false_6281234567891@c.us_3EB0844D5C1F6060173767');

    Http::assertSent(function ($request) {
        return $request->url() === 'http://waha.test/api/default/status/text'
            && $request->method() === 'POST'
            && $request['text'] === 'Hello status'
            && $request['backgroundColor'] === '#38b42f'
            && $request['font'] === 2
            && ! array_key_exists('caption', $request->data())
            && $request->hasHeader('X-Api-Key', 'sekrit-key')
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('proxyuser:proxypass'));
    });

    // --- Image story: file object with mimetype + url, caption from text.
    $imageStory = story(StoryType::Image, media('image/jpeg', 'photo.jpg'));
    $result = $client->sendStory($connection, $imageStory, 'http://app.test/storage/stories/2026/10/x.jpg');
    expect($result->messageId)->toBe('image-id');

    Http::assertSent(function ($request) {
        return $request->url() === 'http://waha.test/api/default/status/image'
            && $request->method() === 'POST'
            && $request->data()['file']['mimetype'] === 'image/jpeg'
            && $request->data()['file']['url'] === 'http://app.test/storage/stories/2026/10/x.jpg'
            && $request['caption'] === 'Hello status'
            && ! array_key_exists('text', $request->data());
    });

    // --- Video story: filename included and `convert` sent explicitly.
    $videoStory = story(StoryType::Video, media('video/mp4', 'clip.mp4'));
    $videoStory->text = null;
    $result = $client->sendStory($connection, $videoStory, 'http://app.test/storage/stories/2026/10/x.mp4');
    expect($result->messageId)->toBe('video-id');

    Http::assertSent(function ($request) {
        $data = $request->data();

        return $request->url() === 'http://waha.test/api/default/status/video'
            && $request->method() === 'POST'
            && $data['file']['mimetype'] === 'video/mp4'
            && $data['file']['filename'] === 'clip.mp4'
            && $data['file']['url'] === 'http://app.test/storage/stories/2026/10/x.mp4'
            && array_key_exists('convert', $data)
            && $data['convert'] === false
            && ! array_key_exists('caption', $data);
    });

    // --- Delete uses the key id as documented.
    $client->deleteStatus($connection, '3EB0A8B2C9D7E1F3');
    Http::assertSent(fn ($request) => $request->url() === 'http://waha.test/api/default/status/delete'
        && $request->method() === 'POST'
        && $request['id'] === '3EB0A8B2C9D7E1F3');

    // --- Broadcast text and image.
    $broadcast = new Broadcast;
    $broadcast->forceFill(['type' => BroadcastType::Text, 'template_text' => 'Hi {name}']);

    $recipient = new BroadcastRecipient;
    $recipient->forceFill([
        'chat_id' => '6281234567891@c.us',
        'rendered_text' => 'Hi Andi',
    ]);

    $result = $client->sendBroadcast($connection, $recipient, $broadcast, null);
    expect($result->messageId)->toBe('text-msg-id');

    Http::assertSent(fn ($request) => $request->url() === 'http://waha.test/api/sendText'
        && $request->method() === 'POST'
        && $request['session'] === 'default'
        && $request['chatId'] === '6281234567891@c.us'
        && $request['text'] === 'Hi Andi');

    $imageBroadcast = new Broadcast;
    $imageBroadcast->forceFill(['type' => BroadcastType::Image, 'template_text' => 'Hi {name}']);
    $imageBroadcast->setRelation('mediaFile', media('image/png', 'promo.png'));

    $result = $client->sendBroadcast($connection, $recipient, $imageBroadcast, 'http://app.test/storage/stories/2026/10/x.png');
    expect($result->messageId)->toBe('image-msg-id');

    Http::assertSent(fn ($request) => $request->url() === 'http://waha.test/api/sendImage'
        && $request->method() === 'POST'
        && $request['session'] === 'default'
        && $request['chatId'] === '6281234567891@c.us'
        && $request->data()['file']['mimetype'] === 'image/png'
        && $request->data()['file']['url'] === 'http://app.test/storage/stories/2026/10/x.png'
        && $request['caption'] === 'Hi Andi');

    // --- Contacts use the query param; chats use the session path.
    $client->listContacts($connection);
    Http::assertSent(fn ($request) => $request->url() === 'http://waha.test/api/contacts/all?session=default'
        && $request->method() === 'GET');

    $client->listChats($connection);
    Http::assertSent(fn ($request) => $request->url() === 'http://waha.test/api/default/chats'
        && $request->method() === 'GET');
});

test('accepts top level id or key id', function () {
    Http::preventStrayRequests();
    Http::fakeSequence('*')
        ->push(json_decode(file_get_contents(base_path('tests/Fixtures/waha/send-result-webjs.json')), true), 200)
        ->push(json_decode(file_get_contents(base_path('tests/Fixtures/waha/send-result-key-id.json')), true), 200)
        ->push(json_decode(file_get_contents(base_path('tests/Fixtures/waha/send-result-object-id.json')), true), 200);

    $client = new WahaClient;
    $connection = snapshot();

    // Engine returning a string top-level id (webjs shape).
    $result = $client->sendStory($connection, story(StoryType::Text), null);
    expect($result->messageId)->not->toBeNull();
    expect($result->keyId)->toBeNull();

    // Engine returning only key.id.
    $result = $client->sendStory($connection, story(StoryType::Text), null);
    expect($result->keyId)->toBe('3EB0A8B2C9D7E1F2');
    expect($result->messageId)->toBeNull();

    // Engine returning an object id: serialized form + key id both kept.
    $result = $client->sendStory($connection, story(StoryType::Text), null);
    expect($result->messageId)->toBe('true_status@broadcast_3EB0A8B2C9D7E1F3');
    expect($result->keyId)->toBe('3EB0A8B2C9D7E1F3');
});

test('two xx without id is unknown', function () {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(
        json_decode(file_get_contents(base_path('tests/Fixtures/waha/send-result-no-id.json')), true), 200),
    ]);

    try {
        (new WahaClient)->sendStory(snapshot(), story(StoryType::Text), null);
        $this->fail('Expected WahaRequestException for 2xx without id.');
    } catch (WahaRequestException $exception) {
        expect($exception->outcome)->toBe('unknown');
        expect($exception->retryable)->toBeFalse();
        expect($exception->httpStatus)->toBe(200);
        $this->assertStringNotContainsString('sekrit-key', $exception->safeMessage);
    }
});

test('timeout is never retried', function () {
    Http::preventStrayRequests();

    // The next stub response would succeed with an id, so if the client
    // retried, no exception would surface. One attempt only.
    Http::fakeSequence('*')
        ->pushFailedConnection('cURL error 28: Operation timed out')
        ->push(['id' => 'would-prove-retry'], 200);

    try {
        (new WahaClient)->sendStory(snapshot(), story(StoryType::Text), null);
        $this->fail('Expected WahaRequestException on timeout.');
    } catch (WahaRequestException $exception) {
        expect($exception->outcome)->toBe('unknown');
        expect($exception->retryable)->toBeFalse();
        expect($exception->errorCode)->toBe('network_timeout');
        $this->assertStringNotContainsString('sekrit-key', $exception->safeMessage);
    }
});

test('ambiguous five xx is unknown and not retried', function () {
    Http::preventStrayRequests();

    // 5xx after the send may have been processed: unknown outcome, one
    // recorded request, and a second stub success that must stay unused.
    Http::fakeSequence('*')
        ->push(['error' => 'internal'], 500)
        ->push(['id' => 'would-prove-retry'], 200);

    try {
        (new WahaClient)->sendBroadcast(
            snapshot(),
            (new BroadcastRecipient)->forceFill(['chat_id' => '6281@c.us', 'rendered_text' => 'x']),
            (new Broadcast)->forceFill(['type' => BroadcastType::Text, 'template_text' => 'x']),
            null,
        );
        $this->fail('Expected WahaRequestException on 5xx.');
    } catch (WahaRequestException $exception) {
        expect($exception->outcome)->toBe('unknown');
        expect($exception->retryable)->toBeFalse();
        expect($exception->httpStatus)->toBe(500);
    }
    Http::assertSentCount(1);
});

test('forbidden is not assumed missing session', function () {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['message' => 'access denied'], 403)]);

    try {
        (new WahaClient)->sendStory(snapshot(), story(StoryType::Text), null);
        $this->fail('Expected WahaRequestException on 403.');
    } catch (WahaRequestException $exception) {
        expect($exception->errorCode)->toBe('forbidden');
        $this->assertNotSame('not_found', $exception->errorCode);
        expect($exception->outcome)->toBe('rejected');
        expect($exception->retryable)->toBeFalse();
    }
});

test('rate limited send is rejected but safe to retry', function () {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['message' => 'too many requests'], 429, ['Retry-After' => '120'])]);

    try {
        (new WahaClient)->sendStory(snapshot(), story(StoryType::Text), null);
        $this->fail('Expected WahaRequestException on 429.');
    } catch (WahaRequestException $exception) {
        expect($exception->outcome)->toBe('rejected');
        expect($exception->retryable)->toBeTrue();
        expect($exception->retryAfterSeconds)->toBe(120);
    }
    Http::assertSentCount(1);
});

test('unsupported delete is blocked', function () {
    Http::preventStrayRequests();

    $connection = snapshot(['capabilities' => [
        'delete_status' => ['state' => 'unsupported', 'source' => 'admin'],
    ]]);

    try {
        (new WahaClient)->deleteStatus($connection, '3EB0A8B2C9D7E1F3');
        $this->fail('Expected delete to be blocked by capability.');
    } catch (WahaRequestException $exception) {
        expect($exception->errorCode)->toBe('capability_unsupported');
        expect($exception->outcome)->toBe('rejected');
    }

    Http::assertNothingSent();

    // Unknown capability (default) does not block: documented behavior.
    Http::fake(['*' => Http::response(['success' => true], 200)]);
    (new WahaClient)->deleteStatus(snapshot(), '3EB0A8B2C9D7E1F3');
    Http::assertSentCount(1);
});
