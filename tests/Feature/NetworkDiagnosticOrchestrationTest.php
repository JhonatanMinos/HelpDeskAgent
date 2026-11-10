<?php

use App\Contracts\PingProbe;
use App\Models\Team;
use App\Services\NetworkDiagnosticService;

/**
 * Orquestación del diagnóstico de red.
 *
 * A diferencia de los demás tests del proyecto, este está escrito con el estilo
 * funcional de Pest (`test(...)` + `expect(...)`) en lugar de clases. Ambos estilos
 * son válidos en el mismo suite; lo importante es saber cuál estás usando.
 *
 * Qué se prueba acá NO es el ping en sí, sino la *orquestación*: que el servicio
 * recorra todos los dispositivos, delegue cada ping en el contrato `PingProbe`,
 * guarde un log por dispositivo y derive el estado global de la sucursal. Por eso
 * el probe es un mock: si el ping real fuera el objeto de prueba, el test
 * dependería de la red.
 *
 * La dependencia entra por el constructor (`new NetworkDiagnosticService(...)`),
 * que es inyección de dependencias: el test elige qué implementación recibe el
 * servicio sin tocar el contenedor de Laravel.
 */

// Este test se ejecuta una vez por cada fila del dataset de abajo, con los
// valores de la fila inyectados como parámetros ($vpnOnline, $serverOnline,
// $otherOnline, $status). Es la forma de cubrir una tabla de combinaciones sin
// duplicar el cuerpo del test.
//
// La regla de negocio que se verifica: la sucursal está 'online' solo si los dos
// dispositivos críticos (VPN y servidor) responden. Los demás (checador, cajas)
// pueden estar caídos sin que la sucursal se marque offline — por eso la primera
// fila deja 'other' apagado y espera 'online'.
test('store diagnostics delegate every device and persist critical status', function (bool $vpnOnline, bool $serverOnline, bool $otherOnline, string $status) {
    $store = Team::factory()->create()->stores()->create([
        'store_code' => 'S1', 'name' => 'Store', 'company' => 16,
        'base_ip' => '192.0.2.100', 'address' => '1 Main Street',
        'neighborhood' => 'Center', 'city' => 'Example City',
        'postal_code' => '12345', 'state' => 'Example State',
    ]);
    $probe = Mockery::mock(PingProbe::class);
    // Un `shouldReceive('ping')->once()` por dispositivo: el mock verifica que
    // cada IP se consulte exactamente una vez, con el timeout y la cantidad de
    // intentos que espera el servicio. `once()` es lo que detecta un doble
    // recorrido de dispositivos.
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

    // Las claves del resultado son las claves del dispositivo: el consumidor
    // (la UI) busca por 'vpn', 'servidor', etc., no por posición.
    expect(array_keys($results))->toBe(array_keys($store->device_ips));
    expect($store->fresh()->status)->toBe($status);
    // last_seen_at se actualiza siempre, incluso cuando algo está caído: la
    // última comprobación es un dato de "cuándo se chequeó", no de "si anda".
    expect($store->fresh()->last_seen_at)->not->toBeNull();
    // Un log por dispositivo (5 en total), que es el historial de la comprobación.
    expect($store->pingLogs()->count())->toBe(5);
    foreach ($results as $key => $log) {
        expect($log->ip)->toBe($store->device_ips[$key]);
        expect($log->device_label)->toBe($key);
        expect($log->checked_at)->not->toBeNull();
    }
})->with([
    // [vpn online, servidor online, otros online, status esperado]
    [true, true, false, 'online'],
    [false, true, true, 'offline'],
    [true, false, true, 'offline'],
    [false, false, true, 'offline'],
]);

// La configuración se resuelve una sola vez, en el constructor. Este test lo
// demuestra: se cambia el config DESPUÉS de construir el servicio y el servicio
// sigue usando los valores originales.
//
// Por qué importa: si el timeout se leyera en cada ping, un cambio de config a
// mitad de una petición dejaría la misma operación usando dos timeouts
// distintos. Fijarlo en el constructor hace que una instancia tenga un
// comportamiento estable durante toda su vida.
test('public ping delegates configuration captured at construction', function () {
    config(['network.ping_timeout_ms' => 4200, 'network.ping_count' => 6]);
    $probe = Mockery::mock(PingProbe::class);
    $probe->shouldReceive('ping')->once()->with('192.0.2.10', 4200, 6)
        ->andReturn(['is_online' => true, 'latency_ms' => 8]);
    $service = new NetworkDiagnosticService(null, null, $probe);
    config(['network.ping_timeout_ms' => 1, 'network.ping_count' => 1]);

    expect($service->pingIp('192.0.2.10'))->toBe(['is_online' => true, 'latency_ms' => 8]);
});
