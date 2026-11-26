<?php

use App\Enums\BroadcastStatus;
use App\Enums\BroadcastType;
use App\Enums\RecipientStatus;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\WahaConnection;
use App\Services\Sending\SessionSendGate;
use App\Services\Waha\ConnectionRepository;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Symfony\Component\Process\Process;

uses(DatabaseMigrations::class);

/**
 * @return array<string, string>
 */
function spawn(string ...$args): Process
{
    $process = new Process(
        [PHP_BINARY, 'artisan', 'waha:test-claim-recipient', ...$args],
        base_path(),
        workerEnv(),
        null,
        60,
    );
    $process->start();

    return $process;
}

test('two workers claim one recipient once and pacing holds', function () {
    // The shared session pacing must live in a store both processes see;
    // the test env uses the database cache so the array driver never
    // fakes cross-process visibility.
    config(['cache.default' => 'database']);
    $this->app['cache']->forgetDriver('database');

    WahaConnection::singleton()->forceFill([
        'base_url' => 'http://waha.test',
        'session' => 'default',
        'revision' => 1,
        'last_test_status' => 'working',
    ])->save();

    $broadcast = new Broadcast;
    $broadcast->forceFill([
        'name' => 'race',
        'type' => BroadcastType::Text,
        'template_text' => 'Hi!',
        'status' => BroadcastStatus::Running,
        'connection_revision' => 1,
        'batch_count' => 0,
        'next_send_at' => now()->subSecond(),
    ]);
    $broadcast->save();

    $broadcast->recipients()->create([
        'chat_id' => '628111111111@c.us',
        'rendered_text' => 'Hi!',
        'status' => RecipientStatus::Pending,
    ]);

    $workers = collect([
        spawn((string) $broadcast->id, '--delay=0.05'),
        spawn((string) $broadcast->id, '--delay=0.08'),
    ]);

    $outputs = $workers->map(function (Process $process) {
        $process->wait();

        return trim($process->getOutput());
    });

    $wins = $outputs->filter(fn ($out) => $out !== 'NONE')->values();
    $losses = $outputs->filter(fn ($out) => $out === 'NONE');

    expect($wins)->toHaveCount(1, 'Exactly one worker may claim the recipient; got: '.$wins->implode(','));
    expect($losses)->toHaveCount(1);

    [$token, $recipientId] = explode(':', $wins->first(), 2);

    $recipient = BroadcastRecipient::findOrFail($recipientId);
    expect($recipient->status)->toBe(RecipientStatus::Sending);
    expect($recipient->attempts)->toBe(1);

    // The winner's pacing write moved the campaign and session forward:
    // a follow-up claim attempt must NOT fire early.
    expect($broadcast->fresh()->next_send_at->isFuture())->toBeTrue();

    $gate = app(SessionSendGate::class);
    $next = $gate->nextAllowedAt(app(ConnectionRepository::class)->snapshot());
    expect($next)->not->toBeNull();
    expect($next->isFuture())->toBeTrue();

    // Only the token owner completes; a forged token is rejected.
    $complete = fn (string $spec) => tap(spawn((string) $broadcast->id, '--complete='.$spec), fn ($p) => $p->wait())->getOutput();

    expect(trim($complete('forged:'.$recipientId)))->toBe('REJECTED');
    expect(trim($complete($token.':'.$recipientId)))->toBe('COMPLETED');

    expect($recipient->fresh()->status)->toBe(RecipientStatus::Sent);
    expect($recipient->fresh()->waha_message_id)->toBe('bc-msg');
});
