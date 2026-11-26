<?php

use App\Enums\SendAttemptOutcome;
use App\Enums\SendAttemptSubject;
use App\Enums\StoryStatus;
use App\Models\SendAttempt;
use App\Models\Story;
use App\Models\WahaConnection;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Symfony\Component\Process\Process;

uses(DatabaseMigrations::class);

/**
 * Environment for worker subprocesses so they hit the same database as
 * this test run (phpdotenv is immutable: real env wins over .env).
 *
 * @return array<string, string>
 */
function spawnClaim(int $storyId, float $delay): Process
{
    $process = new Process(
        [PHP_BINARY, 'artisan', 'waha:test-claim', (string) $storyId, '--delay='.$delay],
        base_path(),
        workerEnv('array'),
        null,
        60,
    );
    $process->start();

    return $process;
}

function runComplete(int $storyId, string $token): string
{
    $process = new Process(
        [PHP_BINARY, 'artisan', 'waha:test-claim', (string) $storyId, '--complete='.$token],
        base_path(),
        workerEnv('array'),
        null,
        60,
    );
    $process->mustRun();

    return trim($process->getOutput());
}

test('only one of two parallel workers claims and sends', function () {
    WahaConnection::singleton()->forceFill([
        'base_url' => 'http://waha.test',
        'session' => 'default',
        'revision' => 1,
        'last_test_status' => 'working',
    ])->save();

    $story = new Story;
    $story->forceFill([
        'type' => 'text',
        'text' => 'race',
        'scheduled_at' => now()->subMinute(),
        'status' => StoryStatus::Pending,
        'attempts' => 0,
        'connection_revision' => 1,
    ]);
    $story->save();

    // Two workers race with jittered starts so their claims genuinely
    // overlap in time; the CAS must still admit exactly one.
    $workers = collect([
        spawnClaim($story->id, 0.05),
        spawnClaim($story->id, 0.08),
    ]);

    $outputs = $workers->map(fn (Process $process) => [
        'exit' => tap($process)->wait()->getExitCode(),
        'out' => trim($process->getOutput()),
    ]);

    $tokens = $outputs->pluck('out')->filter(fn ($out) => $out !== 'NONE')->values();

    expect($outputs->where('exit', 0)->values())->toHaveCount(2, 'Both workers must exit cleanly.');
    expect($tokens)->toHaveCount(1, 'Exactly one worker may win the claim; got: '.$tokens->implode(','));
    expect($outputs->pluck('out')->filter(fn ($out) => $out === 'NONE')->count())->toBe(1);

    $winnerToken = $tokens->first();

    // Winner records a started attempt before HTTP; only winner sends.
    $this->assertDatabaseHas('send_attempts', [
        'attempt_token' => $winnerToken,
        'subject_type' => SendAttemptSubject::Story->value,
        'subject_id' => $story->id,
    ]);

    expect($story->fresh()->attempts)->toBe(1, 'Exactly one send attempt started.');
    expect($story->fresh()->status)->toBe(StoryStatus::Sending);

    // Only the token owner can complete the row.
    expect(runComplete($story->id, $winnerToken))->toBe('COMPLETED');
    expect(runComplete($story->id, 'forged-token'))->toBe('REJECTED');

    $story = $story->fresh();
    expect($story->status)->toBe(StoryStatus::Sent);
    expect($story->waha_message_id)->toBe('concurrency-msg');

    $attempt = SendAttempt::where('attempt_token', $winnerToken)->firstOrFail();
    expect($attempt->outcome)->toBe(SendAttemptOutcome::Sent);
});
