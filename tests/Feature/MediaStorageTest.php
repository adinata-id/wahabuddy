<?php

use App\Models\S3Connection;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaStorageException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function enabledRow(): S3Connection
{
    return S3Connection::singleton()->forceFill([
        'enabled' => true,
        'key' => 'k',
        'secret' => 's',
        'bucket' => 'b',
    ])->save()
        ? S3Connection::singleton()->refresh()
        : S3Connection::singleton()->refresh();
}

test('configured requires enabled and complete credentials', function () {
    config(['filesystems.disks.s3' => ['driver' => 's3']]);

    // no env seed
    $storage = app(MediaStorage::class);

    expect($storage->configured())->toBeFalse('No row yet with empty env → not configured.');

    S3Connection::singleton()->forceFill(['key' => 'k', 'secret' => 's', 'bucket' => 'b'])->save();
    expect($storage->configured())->toBeFalse('Complete credentials but disabled → not configured.');

    enabledRow();
    expect($storage->configured())->toBeTrue();
});

test('disk for s3 reuses adapter until config changes', function () {
    $storage = app(MediaStorage::class);
    $row = enabledRow();

    $first = $storage->diskFor('s3');
    $second = $storage->diskFor('s3');
    expect($second)->toBe($first, 'Same config hash must reuse the cached adapter.');

    $row->forceFill(['secret' => 'rotated'])->save();
    $third = $storage->diskFor('s3');
    $this->assertNotSame($first, $third, 'A config change must build a fresh adapter (no worker restart).');
});

test('disk for public is a passthrough', function () {
    expect(app(MediaStorage::class)->diskFor('public'))->toBe(Storage::disk('public'));
});

test('disk for s3 throws when not configured', function () {
    config(['filesystems.disks.s3' => ['driver' => 's3']]);

    // no env seed
    $this->expectException(MediaStorageException::class);
    app(MediaStorage::class)->diskFor('s3');
});

test('undecryptable credentials degrade to not configured', function () {
    enabledRow();

    // Simulate APP_KEY rotation: ciphertext no longer decrypts.
    DB::table('s3_connections')->update(['secret' => 'not-valid-ciphertext']);

    $storage = app(MediaStorage::class);

    expect($storage->credentialsUnreadable())->toBeTrue();
    expect($storage->configured())->toBeFalse('Unreadable credentials must not 500 the hot path.');
});
