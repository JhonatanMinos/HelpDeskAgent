<?php

use App\Contracts\PingProbe;
use App\Models\Team;
use App\Services\NetworkDiagnosticService;

test('store diagnostics delegate every device and persist critical status', function (bool $vpnOnline, bool $serverOnline, bool $otherOnline, string $status) {
    $store = Team::factory()->create()->stores()->create([
        'store_code' => 'S1', 'name' => 'Store', 'company' => 16,
        'base_ip' => '192.0.2.100', 'address' => '1 Main Street',
        'neighborhood' => 'Center', 'city' => 'Example City',
        'postal_code' => '12345', 'state' => 'Example State',
    ]);
    $probe = Mockery::mock(PingProbe::class);
    foreach ($store->device_ips as $key => $ip) {
        $online = match ($key) {
            'vpn' => $vpnOnline,
            'servidor' => $serverOnline,
            default => $otherOnline,
        };
        $probe->shouldReceive('ping')->once()->with($ip, 1500, 3)
            ->andReturn(['is_online' => $online, 'latency_ms' => $online ? 7 : null]);
    }

    $results = (new NetworkDiagnosticService(1500, 3, $probe))->pingStore($store);

    expect(array_keys($results))->toBe(array_keys($store->device_ips));
    expect($store->fresh()->status)->toBe($status);
    expect($store->fresh()->last_seen_at)->not->toBeNull();
    expect($store->pingLogs()->count())->toBe(5);
    foreach ($results as $key => $log) {
        expect($log->ip)->toBe($store->device_ips[$key]);
        expect($log->device_label)->toBe($key);
        expect($log->checked_at)->not->toBeNull();
    }
})->with([
    [true, true, false, 'online'],
    [false, true, true, 'offline'],
    [true, false, true, 'offline'],
    [false, false, true, 'offline'],
]);

test('public ping delegates configuration captured at construction', function () {
    config(['network.ping_timeout_ms' => 4200, 'network.ping_count' => 6]);
    $probe = Mockery::mock(PingProbe::class);
    $probe->shouldReceive('ping')->once()->with('192.0.2.10', 4200, 6)
        ->andReturn(['is_online' => true, 'latency_ms' => 8]);
    $service = new NetworkDiagnosticService(null, null, $probe);
    config(['network.ping_timeout_ms' => 1, 'network.ping_count' => 1]);

    expect($service->pingIp('192.0.2.10'))->toBe(['is_online' => true, 'latency_ms' => 8]);
});
