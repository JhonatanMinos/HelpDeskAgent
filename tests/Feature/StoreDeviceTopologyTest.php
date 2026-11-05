<?php

use App\Enums\StoreDevice;
use App\Models\Store;

test('store topology and enum preserve device keys octets and order', function () {
    $expected = [
        'vpn' => 1,
        'checador' => 107,
        'servidor' => 100,
        'caja_1' => 101,
        'caja_2' => 102,
    ];
    $store = new Store(['base_ip' => '192.0.2.100']);
    $enumOctets = [];
    $expectedIps = [];

    foreach (StoreDevice::cases() as $device) {
        $enumOctets[$device->value] = $device->octet();
    }
    foreach ($expected as $key => $octet) {
        $expectedIps[$key] = '192.0.2.'.$octet;
        expect($store->ipForDevice($key))->toBe($expectedIps[$key]);
    }

    expect($enumOctets)->toBe($expected)
        ->and($store->device_ips)->toBe($expectedIps)
        ->and($store->printFlow())->toBe([
            'servidor' => '192.0.2.100',
            'cajas' => ['192.0.2.101', '192.0.2.102'],
        ]);
});

test('device addresses replace the final base segment without validating it', function (string $baseIp, string $expected) {
    $store = new Store(['base_ip' => $baseIp]);

    expect($store->ipForDevice('vpn'))->toBe($expected);
})->with([
    ['198.51.100.42', '198.51.100.1'],
    ['hostname', '.1'],
    ['192.0.2.', '192.0.2.1'],
]);

test('unknown device keys retain their exception', function () {
    $store = new Store(['base_ip' => '192.0.2.100']);

    $store->ipForDevice('VPN');
})->throws(InvalidArgumentException::class, 'Dispositivo desconocido: VPN');
