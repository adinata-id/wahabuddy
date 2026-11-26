<?php

use App\Enums\BroadcastStatus;
use App\Enums\BroadcastType;
use App\Models\Broadcast;
use App\Models\User;
use App\Services\Media\MediaStorage;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Every Pest test closure is bound to a test case class. All of this
| project's suites (Feature, Integration, Unit) share the application
| TestCase, so new tests get the full Laravel test helpers everywhere.
|
*/

pest()->extend(TestCase::class)->in('Feature', 'Integration', 'Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| Project-specific expect() extensions go here.
|
*/

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| Shared test helpers used by multiple test files. Helpers that only one
| file needs stay local to that file; promote them here when a second
| file needs the same behavior.
|
*/

function admin(): User
{
    return User::factory()->create(['email_verified_at' => now()]);
}

function makeBroadcast(array $overrides = []): Broadcast
{
    $broadcast = new Broadcast;
    $broadcast->forceFill(array_merge([
        'name' => 'Promo',
        'type' => BroadcastType::Text,
        'template_text' => 'Hi {name}!',
        'status' => BroadcastStatus::Draft,
        'connection_revision' => 1,
        'batch_count' => 0,
    ], $overrides));
    $broadcast->save();

    return $broadcast;
}

function workerEnv(string $cacheStore = 'database'): array
{
    return array_merge($_ENV, array_filter([
        'DB_CONNECTION' => env('DB_CONNECTION'),
        'DB_HOST' => env('DB_HOST'),
        'DB_PORT' => env('DB_PORT'),
        'DB_DATABASE' => env('DB_DATABASE'),
        'DB_USERNAME' => env('DB_USERNAME'),
        'DB_PASSWORD' => env('DB_PASSWORD'),
        'APP_ENV' => 'testing',
        'CACHE_STORE' => $cacheStore,
    ], fn ($value) => $value !== null));
}

/**
 * Storage::fake alone does NOT intercept MediaStorage's Storage::build
 * path — swap the service with a factory-backed instance instead
 * (spec 3.2 test seam).
 */
function swapMediaStorageWithFake(string $disk = 's3'): void
{
    Storage::fake($disk);
    app()->instance(
        MediaStorage::class,
        new MediaStorage(fn () => Storage::disk($disk)),
    );
}
