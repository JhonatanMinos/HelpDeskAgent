<?php

use App\Enums\StoreDevice;
use App\Models\Store;

/**
 * Topología de dispositivos por sucursal.
 *
 * Una sucursal declara una sola dirección base (`base_ip`) y de ahí se derivan
 * las direcciones de cada dispositivo: el último segmento se reemplaza por el
 * octeto que el enum asigna a ese dispositivo. Esa derivación no es un
 * detalle interno del modelo, es un contrato: el cableado real de cada
 * sucursal usa direcciones fijas, y el diagnóstico de red, el flujo de
 * impresión y la pantalla de dispositivos tienen que resolver exactamente las
 * mismas.
 *
 * Invariantes que este archivo fija:
 *
 *   1. La derivación reemplaza únicamente el último segmento de la dirección
 *      base; los tres primeros octetos se conservan textualmente.
 *   2. La correspondencia entre clave de dispositivo y octeto vive únicamente
 *      en el enum `StoreDevice`, de modo que el modelo, el flujo de impresión
 *      y las pruebas no puedan discrepar sobre ella.
 *   3. `device_ips` expone una dirección por cada caso del enum y `printFlow`
 *      devuelve exactamente el servidor y las dos cajas.
 *   4. Una clave de dispositivo desconocida falla de inmediato con una
 *      excepción que nombra la clave, en lugar de devolver una dirección
 *      inventada.
 */

// Contrato: el enum y el modelo cuentan la misma historia. El mapa esperado se
// escribe a mano a propósito: si se derivara del propio enum, la prueba
// compararía el enum contra sí mismo y no detectaría un octeto equivocado.
// `toBe` sobre arrays compara claves, valores y orden, y el orden importa:
// `device_ips` se construye recorriendo los casos del enum.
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

    // El enum es la única fuente de verdad de la correspondencia clave → octeto.
    // Se recorre completo para que un caso nuevo no pueda agregarse sin que la
    // lista de direcciones esperadas también cambie.
    foreach (StoreDevice::cases() as $device) {
        $enumOctets[$device->value] = $device->octet();
    }
    // La dirección esperada se arma con la misma red base para contrastarla
    // contra la derivación del modelo. El bucle afirma cada dispositivo por
    // separado para que un fallo apunte al dispositivo exacto que falló.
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

// Contrato: la derivación es una sustitución textual del último segmento y no
// valida la dirección base. `base_ip` se guarda como texto libre y el modelo no
// comprueba que sea una IPv4, así que el comportamiento con entradas raras
// queda fijado a propósito: evita que alguien agregue una validación "amable"
// en el modelo o cambie el algoritmo por uno que interprete la dirección.
test('device addresses replace the final base segment without validating it', function (string $baseIp, string $expected) {
    $store = new Store(['base_ip' => $baseIp]);

    expect($store->ipForDevice('vpn'))->toBe($expected);
})->with([
    // Caso normal: la red se conserva y solo cambia el último segmento.
    ['198.51.100.42', '198.51.100.1'],
    // Una base sin puntos no tiene segmentos que conservar, así que el
    // prefijo de red queda vacío.
    ['hostname', '.1'],
    // Una base terminada en punto tiene el último segmento vacío, y ese es
    // justamente el que se reemplaza.
    ['192.0.2.', '192.0.2.1'],
]);

// Contrato: una clave que no existe en el enum falla de inmediato y con un
// mensaje que nombra la clave. La comparación del enum es sensible a
// mayúsculas a propósito: 'VPN' no es 'vpn', y adivinar una dirección para una
// clave mal escrita mandaría el diagnóstico a un host equivocado.
test('unknown device keys retain their exception', function () {
    $store = new Store(['base_ip' => '192.0.2.100']);

    // La excepción se espera con su mensaje exacto: el texto es parte del
    // contrato para quien consume el error.
    $store->ipForDevice('VPN');
})->throws(InvalidArgumentException::class, 'Dispositivo desconocido: VPN');
