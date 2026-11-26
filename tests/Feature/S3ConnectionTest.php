<?php

use App\Models\S3Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('seeds singleton from env config and enables when complete', function () {
    config(['filesystems.disks.s3' => [
        'driver' => 's3',
        'key' => 'env-key',
        'secret' => 'env-secret',
        'bucket' => 'env-bucket',
        'region' => null, // AWS_DEFAULT_REGION absent in many installs
        'endpoint' => 'https://acct.r2.cloudflarestorage.com',
        'use_path_style_endpoint' => true,
    ]]);

    $row = S3Connection::singleton();

    expect($row->enabled)->toBeTrue();
    expect($row->key)->toBe('env-key');
    expect($row->secret)->toBe('env-secret');
    expect($row->bucket)->toBe('env-bucket');
    expect($row->region)->toBe('auto', 'Empty region must seed as auto (R2).');
    expect($row->endpoint)->toBe('https://acct.r2.cloudflarestorage.com');
    expect((bool) $row->use_path_style_endpoint)->toBeTrue();
});

test('seeds disabled when env credentials incomplete', function () {
    config(['filesystems.disks.s3' => ['driver' => 's3', 'key' => 'env-key']]);

    $row = S3Connection::singleton();

    expect($row->enabled)->toBeFalse();
    expect($row->isConfigured())->toBeFalse();
});

test('blank env values seed as null not empty strings', function () {
    config(['filesystems.disks.s3' => [
        'driver' => 's3',
        'key' => '',
        'secret' => '',
        'bucket' => '',
        'region' => '',
        'endpoint' => '',
        'use_path_style_endpoint' => true,
    ]]);

    $row = S3Connection::singleton();

    expect($row->key)->toBeNull();
    expect($row->secret)->toBeNull();
    expect($row->bucket)->toBeNull();
    expect($row->endpoint)->toBeNull();
    expect($row->region)->toBe('auto');
    expect($row->enabled)->toBeFalse();
});

test('existing row is never reseeded from env', function () {
    $row = S3Connection::singleton();
    $row->forceFill(['key' => null, 'secret' => null, 'bucket' => null])->save();

    config(['filesystems.disks.s3.key' => 'later-env-key']);
    $row = S3Connection::singleton();

    expect($row->key)->toBeNull('DB wins once the row exists — env must not refill cleared values (spec D1).');
});

test('credentials are encrypted at rest', function () {
    $row = S3Connection::singleton();
    $row->forceFill(['key' => 'plain-key', 'secret' => 'plain-secret'])->save();

    expect($row->refresh()->key)->toBe('plain-key');
    expect($row->refresh()->secret)->toBe('plain-secret');

    $raw = DB::table('s3_connections')->first();
    $this->assertStringNotContainsString('plain-key', (string) $raw->key);
    $this->assertStringNotContainsString('plain-secret', (string) $raw->secret);
});

test('config hash covers connection fields only', function () {
    $a = S3Connection::configHashFor(['driver' => 's3', 'key' => 'k', 'secret' => 's', 'bucket' => 'b', 'region' => 'auto', 'endpoint' => null, 'use_path_style_endpoint' => true, 'throw' => false]);
    $sameDifferentOrder = S3Connection::configHashFor(['throw' => false, 'endpoint' => null, 'use_path_style_endpoint' => true, 'region' => 'auto', 'bucket' => 'b', 'secret' => 's', 'key' => 'k', 'driver' => 's3']);
    $newSecret = S3Connection::configHashFor(['driver' => 's3', 'key' => 'k', 'secret' => 'OTHER', 'bucket' => 'b', 'region' => 'auto', 'endpoint' => null, 'use_path_style_endpoint' => true, 'throw' => false]);

    expect($sameDifferentOrder)->toBe($a, 'driver/throw and key order must not matter.');
    $this->assertNotSame($a, $newSecret, 'A changed secret must change the hash.');
});

test('singleton guard rejects a second row', function () {
    S3Connection::singleton();

    $this->expectException(UniqueConstraintViolationException::class);
    S3Connection::create(['enabled' => true]);
});
