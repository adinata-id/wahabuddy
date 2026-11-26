<?php

use App\Models\WahaConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('secrets are encrypted and never in props', function () {
    $this->actingAs(admin());

    $this->put(route('settings.connection.update'), [
        'base_url' => 'http://waha.example.test/',
        'session' => 'default',
        'api_key' => 'waha-secret-abc123',
        'basic_username' => 'proxyuser',
        'basic_password' => 'basic-pass-xyz',
    ])->assertRedirect();

    $raw = DB::table('waha_connections')->first();

    expect($raw)->not->toBeNull();
    expect($raw->base_url)->toBe('http://waha.example.test');
    $this->assertStringNotContainsString('waha-secret-abc123', $raw->api_key);
    $this->assertStringNotContainsString('basic-pass-xyz', $raw->basic_password);

    $response = $this->get(route('settings.index'));
    $response->assertOk();

    $content = $response->getContent();
    $this->assertStringNotContainsString('waha-secret-abc123', $content);
    $this->assertStringNotContainsString('basic-pass-xyz', $content);

    $response->assertInertia(fn ($page) => $page
        ->component('settings/index')
        ->where('connection.has_api_key', true)
        ->where('connection.has_basic_password', true)
        ->where('connection.base_url', 'http://waha.example.test')
        ->where('connection.basic_username', 'proxyuser')
    );
});

test('blank secret preserves value', function () {
    $this->actingAs(admin());

    $this->put(route('settings.connection.update'), [
        'base_url' => 'http://waha.example.test',
        'session' => 'default',
        'api_key' => 'first-key',
        'basic_username' => 'u',
        'basic_password' => 'first-basic',
    ])->assertRedirect();

    $connection = WahaConnection::singleton();
    $revision = $connection->revision;

    expect($connection->api_key)->toBe('first-key');
    expect($connection->basic_password)->toBe('first-basic');

    // Blank/omitted secret fields must keep the stored value and not bump revision.
    $this->put(route('settings.connection.update'), [
        'base_url' => 'http://waha.example.test',
        'session' => 'default',
        'api_key' => '',
        'basic_username' => 'u',
        'basic_password' => '',
    ])->assertRedirect();

    $connection = $connection->fresh();
    expect($connection->api_key)->toBe('first-key');
    expect($connection->basic_password)->toBe('first-basic');
    expect($connection->revision)->toBe($revision);
});

test('connection test does not persist unsaved form', function () {
    $this->actingAs(admin());

    $this->put(route('settings.connection.update'), [
        'base_url' => 'http://saved.example.test',
        'session' => 'default',
        'api_key' => 'saved-key',
    ])->assertRedirect();

    Http::fake([
        'unsaved.example.test/api/sessions/default' => Http::response([
            'name' => 'default',
            'status' => 'WORKING',
        ], 200),
        'saved.example.test/api/sessions/default' => Http::response([
            'name' => 'default',
            'status' => 'WORKING',
        ], 200),
    ]);

    $this->postJson(route('settings.connection.test'), [
        'base_url' => 'http://unsaved.example.test',
        'session' => 'default',
        'api_key' => 'unsaved-key',
    ])->assertOk()->assertJson(['working' => true]);

    $connection = WahaConnection::singleton();
    expect($connection->base_url)->toBe('http://saved.example.test');
    expect($connection->api_key)->toBe('saved-key');
    expect($connection->last_test_at)->toBeNull('Unsaved-config test result must not be persisted.');

    // Testing the currently saved configuration persists the sanitized result.
    $this->postJson(route('settings.connection.test'), [])->assertOk();

    $connection = $connection->fresh();
    expect($connection->last_test_at)->not->toBeNull();
    expect($connection->last_test_status)->toBe('working');
    $this->assertStringNotContainsString('saved-key', (string) $connection->last_test_error);
});

test('revision changes hold old work', function () {
    $this->actingAs(admin());

    $save = fn (array $overrides) => $this->put(route('settings.connection.update'), array_merge([
        'base_url' => 'http://waha.example.test',
        'session' => 'default',
        'api_key' => 'key-one',
    ], $overrides))->assertRedirect();

    $save([]);
    expect(WahaConnection::singleton()->revision)->toBe(1);

    // Identical effective target: revision must not change.
    $save(['api_key' => 'key-one']);
    expect(WahaConnection::singleton()->revision)->toBe(1);

    // Blank key resolves to the stored key: still the same target.
    $save(['api_key' => '']);
    expect(WahaConnection::singleton()->revision)->toBe(1);

    // Session change bumps revision.
    $save(['session' => 'second']);
    expect(WahaConnection::singleton()->revision)->toBe(2);

    // Host change bumps revision.
    $save(['base_url' => 'http://other.example.test', 'session' => 'second']);
    expect(WahaConnection::singleton()->revision)->toBe(3);

    // Key change bumps revision.
    $save(['base_url' => 'http://other.example.test', 'session' => 'second', 'api_key' => 'key-two']);
    expect(WahaConnection::singleton()->revision)->toBe(4);
});

test('private http requires explicit configuration', function () {
    $this->actingAs(admin());

    $assertUrl = function (string $url, bool $expectedValid) {
        $this->put(route('settings.connection.update'), [
            'base_url' => $url,
            'session' => 'default',
        ]);

        $connection = WahaConnection::singleton();

        if ($expectedValid) {
            expect($connection->base_url)->toBe(rtrim($url, '/'), "Expected [{$url}] to be accepted.");
        } else {
            $this->assertNotSame(rtrim($url, '/'), $connection->base_url, "Expected [{$url}] to be rejected.");
        }
    };

    // Metadata and link-local targets are always rejected.
    config(['wahabuddy.allow_private_networks' => true]);
    $assertUrl('http://169.254.169.254/latest/meta-data', false);
    $assertUrl('http://[fe80::1]/', false);
    $assertUrl('gopher://waha.example.test', false);
    $assertUrl('http://user:pass@waha.example.test', false);
    $assertUrl('http://waha.example.test/?query=1', false);
    $assertUrl('http://waha.example.test/#fragment', false);

    // Private networks require explicit configuration.
    config(['wahabuddy.allow_private_networks' => false]);
    $assertUrl('http://192.168.1.10:3000/', false);

    config(['wahabuddy.allow_private_networks' => true]);
    $assertUrl('http://192.168.1.10:3000/', true);

    // Reverse proxy that also guards the API is fine.
    $assertUrl('http://waha.example.test', true);
});
