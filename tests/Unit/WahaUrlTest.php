<?php

use App\Services\Waha\WahaUrl;

/**
 * @return array<string, array{0: string, 1: string}>
 */
dataset('acceptedProvider', function () {
    return [
        'plain https' => ['https://waha.example.com', 'https://waha.example.com'],
        'trailing slash stripped once' => ['https://waha.example.com/', 'https://waha.example.com'],
        'path prefix preserved' => ['https://example.com/waha/', 'https://example.com/waha'],
        'port kept' => ['http://192.168.1.10:3000/', 'http://192.168.1.10:3000'],
        'localhost allowed' => ['http://localhost:3333', 'http://localhost:3333'],
    ];
});

/**
 * @return array<string, array{0: string}>
 */
dataset('rejectedProvider', function () {
    return [
        'empty' => [''],
        'not a url' => ['waha.example.com'],
        'bad scheme ftp' => ['ftp://waha.example.com'],
        'userinfo rejected' => ['http://user:pass@waha.example.com'],
        'query rejected' => ['http://waha.example.com?x=1'],
        'fragment rejected' => ['http://waha.example.com#top'],
        'cloud metadata ipv4' => ['http://169.254.169.254/latest'],
        'cloud metadata ipv6 link local' => ['http://[fe80::1]/'],
        'aws metadata name' => ['http://instance-data.ec2.internal/'],
        'gce metadata name' => ['http://metadata.google.internal/'],
        'ipv6 zone id' => ['http://[fe80::1%eth0]/'],
    ];
});

test('accepts and normalizes', function (string $input, string $expected) {
    expect(WahaUrl::normalize($input))->toBe($expected);
})->with('acceptedProvider');

test('rejects unsafe urls', function (string $input) {
    expect(WahaUrl::normalize($input))->toBeNull();
})->with('rejectedProvider');

test('private ranges depend on configuration', function () {
    $private = 'http://10.0.0.5:3333/';

    expect(WahaUrl::normalize($private, allowPrivateNetworks: true))->not->toBeNull();
    expect(WahaUrl::normalize($private, allowPrivateNetworks: false))->toBeNull();
});

test('encodes session path segment', function () {
    expect(WahaUrl::sessionSegment('my session'))->toBe('my%20session');
    expect(WahaUrl::sessionSegment('default'))->toBe('default');
    expect(WahaUrl::sessionSegment('a/b'))->toBe('a%2Fb', 'Slash must never become a second path segment.');
});
