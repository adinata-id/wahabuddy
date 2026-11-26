<?php

use App\Models\MediaFile;
use App\Models\S3Connection;
use App\Models\Story;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaUrlResolver;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

const TINY_JPEG = '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwcJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAQAAAAAAAAAAAAAAAAAAAAn/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFAEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAA/AKgA/9k=';

const TINY_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

function jpeg(string $name = 'photo.jpg'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, base64_decode(TINY_JPEG));
}

test('rejects mime mismatch and oversize', function () {
    $this->actingAs(admin());

    // Text content disguised with a .jpg extension must be rejected by
    // server-side content detection, not by trusting the client.
    $disguised = UploadedFile::fake()->createWithContent('evil.jpg', 'this is actually plain text');

    $this->postJson(route('media.store'), ['file' => $disguised])
        ->assertStatus(422)->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'Unsupported media type'));

    $this->assertDatabaseCount('media_files', 0);

    $oversize = UploadedFile::fake()->create('big.jpg', 51201);

    // KiB > 50 MiB
    $this->postJson(route('media.store'), ['file' => $oversize])
        ->assertStatus(422)->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'greater than'));

    $this->assertDatabaseCount('media_files', 0);
});

test('rejects unsupported formats', function () {
    $this->actingAs(admin());

    foreach (['photo.gif' => 'GIF89a'.str_repeat('a', 32), 'doc.pdf' => '%PDF-1.4 test'] as $name => $content) {
        $this->postJson(route('media.store'), ['file' => UploadedFile::fake()->createWithContent($name, $content)])
            ->assertStatus(422)->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'Unsupported media type'));
    }

    $this->assertDatabaseCount('media_files', 0);
});

/**
 * Enabled storage row + swapped fake adapter — the upload gate, the
 * resolver, and destroy all speak to this. Credentials are distinctive
 * so tests can assert they never leak into URLs or responses.
 */
function enableS3Storage(): void
{
    S3Connection::singleton()->forceFill([
        'enabled' => true,
        'key' => 'AKIA-PROBE-KEY-1234',
        'secret' => 'probe-secret-value-5678',
        'bucket' => 'probe-bucket',
    ])->save();
    swapMediaStorageWithFake();
}

test('accepts supported images with detected mime', function () {
    enableS3Storage();
    $this->actingAs(admin());

    $response = $this->postJson(route('media.store'), ['file' => jpeg()]);

    $response->assertOk()->assertJsonPath('mime_type', 'image/jpeg');

    $media = MediaFile::first();
    expect($media->disk)->toBe('s3');
    expect($media->original_name)->toBe('photo.jpg');
    expect($media->path)->toMatch('#^stories/\d{4}/\d{2}/[0-9a-f-]{36}\.jpg$#');

    Storage::disk('s3')->assertExists($media->path);

    // The response URL must never embed the storage credentials.
    $url = $response->json('url');
    expect($url)->toBeString();
    $this->assertStringNotContainsString('AKIA-PROBE-KEY-1234', $url);
    $this->assertStringNotContainsString('probe-secret-value-5678', $url);
});

test('upload returns 422 when s3 is not configured', function () {
    // Pin the env seed empty AND swap a fake adapter so no real
    // adapter is ever built (the dev .env may carry live credentials
    // into the testing config despite the phpunit.xml neutralization).
    config(['filesystems.disks.s3' => ['driver' => 's3']]);
    swapMediaStorageWithFake();
    $this->actingAs(admin());

    $this->postJson(route('media.store'), ['file' => jpeg()])
        ->assertStatus(422)
        ->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'disabled or not configured'));

    $this->assertDatabaseCount('media_files', 0);
});

test('upload returns 422 when s3 is disabled but configured', function () {
    S3Connection::singleton()->forceFill([
        'enabled' => false, 'key' => 'k', 'secret' => 's', 'bucket' => 'b',
    ])->save();
    $this->actingAs(admin());

    $this->postJson(route('media.store'), ['file' => jpeg()])
        ->assertStatus(422)
        ->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'disabled or not configured'));

    $this->assertDatabaseCount('media_files', 0);
});

test('referenced media cannot be deleted', function () {
    Storage::fake('public');
    $this->actingAs(admin());

    $media = MediaFile::create([
        'disk' => 'public',
        'path' => 'stories/2026/10/x.jpg',
        'original_name' => 'x.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 100,
        'created_by' => admin()->id,
    ]);

    Story::create([
        'type' => 'image',
        'media_file_id' => $media->id,
        'scheduled_at' => now()->addDay(),
        'connection_revision' => 1,
    ]);

    $this->deleteJson(route('media.destroy', $media))
        ->assertConflict();

    $this->assertDatabaseHas('media_files', ['id' => $media->id]);

    // Unreferenced media can be removed.
    $orphan = MediaFile::create([
        'disk' => 'public',
        'path' => 'stories/2026/10/y.jpg',
        'original_name' => 'y.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 100,
        'created_by' => admin()->id,
    ]);

    $this->deleteJson(route('media.destroy', $orphan))->assertOk();
    $this->assertDatabaseMissing('media_files', ['id' => $orphan->id]);
});

test('destroy deletes s3 media through media storage', function () {
    enableS3Storage();
    $disk = $this->mock(FilesystemAdapter::class);
    $disk->shouldReceive('delete')->once()->with('stories/2026/11/x.jpg')->andReturn(true);
    $this->app->instance(MediaStorage::class, new MediaStorage(fn () => $disk));
    $this->actingAs(admin());

    $media = MediaFile::create([
        'disk' => 's3',
        'path' => 'stories/2026/11/x.jpg',
        'original_name' => 'x.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 1,
        'created_by' => admin()->id,
    ]);

    $this->deleteJson(route('media.destroy', $media))->assertOk();
    $this->assertDatabaseMissing('media_files', ['id' => $media->id]);
});

test('destroy refuses s3 media while storage is disabled', function () {
    swapMediaStorageWithFake();
    S3Connection::singleton()->forceFill([
        'enabled' => false, 'key' => 'k', 'secret' => 's', 'bucket' => 'b',
    ])->save();
    $this->actingAs(admin());

    $media = MediaFile::create([
        'disk' => 's3', 'path' => 'stories/2026/11/x.jpg', 'original_name' => 'x.jpg',
        'mime_type' => 'image/jpeg', 'size_bytes' => 1, 'created_by' => admin()->id,
    ]);

    $this->deleteJson(route('media.destroy', $media))->assertConflict();
    $this->assertDatabaseHas('media_files', ['id' => $media->id]);
});

test('destroy refuses s3 media while storage is disabled with blank credentials', function () {
    swapMediaStorageWithFake();
    S3Connection::singleton()->forceFill([
        'enabled' => false, 'key' => null, 'secret' => null, 'bucket' => null,
    ])->save();
    $this->actingAs(admin());

    $media = MediaFile::create([
        'disk' => 's3', 'path' => 'stories/2026/11/x.jpg', 'original_name' => 'x.jpg',
        'mime_type' => 'image/jpeg', 'size_bytes' => 1, 'created_by' => admin()->id,
    ]);

    $this->deleteJson(route('media.destroy', $media))->assertConflict();
    $this->assertDatabaseHas('media_files', ['id' => $media->id]);
});

test('orphan cleanup removes only old unreferenced media', function () {
    Storage::fake('public');
    $user = admin();

    Storage::disk('public')->put('stories/2026/10/old.jpg', 'old');
    Storage::disk('public')->put('stories/2026/10/fresh.jpg', 'fresh');
    Storage::disk('public')->put('stories/2026/10/ref.jpg', 'ref');

    $make = fn (string $path) => MediaFile::create([
        'disk' => 'public',
        'path' => $path,
        'original_name' => basename($path),
        'mime_type' => 'image/jpeg',
        'size_bytes' => 10,
        'created_by' => $user->id,
    ]);

    $oldOrphan = $make('stories/2026/10/old.jpg');
    $oldOrphan->forceFill(['created_at' => now()->subDays(2)])->save();

    $freshOrphan = $make('stories/2026/10/fresh.jpg');

    $referenced = $make('stories/2026/10/ref.jpg');
    $referenced->forceFill(['created_at' => now()->subDays(2)])->save();
    Story::create([
        'type' => 'image',
        'media_file_id' => $referenced->id,
        'scheduled_at' => now()->addDay(),
        'connection_revision' => 1,
    ]);

    $this->artisan('wahabuddy:prune-orphan-media')->assertSuccessful();

    $this->assertDatabaseMissing('media_files', ['id' => $oldOrphan->id]);
    Storage::disk('public')->assertMissing('stories/2026/10/old.jpg');

    $this->assertDatabaseHas('media_files', ['id' => $freshOrphan->id]);
    $this->assertDatabaseHas('media_files', ['id' => $referenced->id]);
    Storage::disk('public')->assertExists('stories/2026/10/ref.jpg');
});

test('media url resolution local and signed', function () {
    config([
        'app.url' => 'https://app.example.test',
        'filesystems.disks.public.url' => 'https://app.example.test/storage',
    ]);

    // Legacy rows from the removed local-disk mode stay previewable via
    // the app URL, but are no longer sendable — a remote WAHA could not
    // fetch them, so the resolver must refuse instead of handing WAHA a
    // dead URL.
    $local = MediaFile::create([
        'disk' => 'public',
        'path' => 'stories/2026/10/pic.jpg',
        'original_name' => 'pic.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 1,
        'created_by' => admin()->id,
    ]);

    expect(app(MediaUrlResolver::class)->forSend($local))->toBeNull();
    expect(app(MediaUrlResolver::class)->forPreview($local))->toBe('https://app.example.test/storage/stories/2026/10/pic.jpg');

    // S3-style private disk resolves to a time-limited signed URL through
    // the storage row; the presigned URL never embeds credentials.
    enableS3Storage();

    $remote = MediaFile::create([
        'disk' => 's3',
        'path' => 'stories/2026/10/remote.jpg',
        'original_name' => 'remote.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 1,
        'created_by' => admin()->id,
    ]);

    $signed = app(MediaUrlResolver::class)->forSend($remote);

    // Fake disk signs via expiration; real S3/R2 SDKs use X-Amz-Signature.
    // Either way the storage credentials must never appear in the URL.
    expect(str_contains($signed, 'X-Amz-Signature') || str_contains($signed, 'expiration='))->toBeTrue('Expected a signed URL.');
    $this->assertStringNotContainsString('AKIA-PROBE-KEY-1234', $signed);
    $this->assertStringNotContainsString('probe-secret-value-5678', $signed);
});

test('send and preview urls are null when storage is disabled', function () {
    S3Connection::singleton()->forceFill([
        'enabled' => false, 'key' => 'k', 'secret' => 's', 'bucket' => 'b',
    ])->save();
    swapMediaStorageWithFake();

    $media = MediaFile::create([
        'disk' => 's3',
        'path' => 'stories/2026/11/pic.jpg',
        'original_name' => 'pic.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 1,
        'created_by' => admin()->id,
    ]);

    $resolver = app(MediaUrlResolver::class);

    expect($resolver->forSend($media))->toBeNull('Disabled storage must not hand WAHA a URL (held instead).');
    expect($resolver->forPreview($media))->toBeNull('UI renders a placeholder instead of a broken URL.');
});

test('upload returns 422 when storage write fails', function () {
    S3Connection::singleton()->forceFill([
        'enabled' => true, 'key' => 'k', 'secret' => 's', 'bucket' => 'b',
    ])->save();
    Storage::fake('s3');
    $disk = $this->mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->andReturn(false);
    $this->app->instance(
        MediaStorage::class,
        new MediaStorage(fn () => $disk),
    );
    $this->actingAs(admin());

    $this->postJson(route('media.store'), ['file' => jpeg()])
        ->assertStatus(422)
        ->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'Storing the upload failed'));

    $this->assertDatabaseCount('media_files', 0);
});

test('old storage probe route is removed', function () {
    $this->actingAs(admin());

    // No POST route answers the old probe URL anymore: the URI only
    // matches the DELETE media/{media} route, so Laravel answers 405
    // (method not allowed) — the probe endpoint itself is gone.
    $this->postJson('/media/test-storage')->assertMethodNotAllowed();
});
