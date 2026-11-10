<?php

use App\Jobs\RefreshStoreStatusJob;
use App\Models\Team;
use App\Services\StoreService;
use Illuminate\Support\Facades\Queue;

/**
 * Unicidad del refresco de estado de una sucursal.
 *
 * `RefreshStoreStatusJob` implementa `ShouldBeUnique`: el framework toma un
 * candado en la caché antes de encolar el trabajo y lo libera cuando el
 * trabajo termina o cuando vence el plazo `uniqueFor`. Este archivo
 * demuestra que ese candado se comporta como se espera y, sobre todo, que
 * la unicidad es POR SUCURSAL y no global.
 *
 * Por qué hace falta probarlo: "refrescar estado" es una acción que se
 * dispara en lote desde la pantalla de sucursales. Sin candado, N personas
 * pidiendo el refresco en el mismo minuto generarían N pings a la misma
 * dirección IP y saturarían la red sin motivo. Con candado, el exceso se
 * descarta en el punto de despacho, sin encolar nada.
 *
 * Invariantes que este archivo fija:
 *
 *   1. Hay como máximo un refresco pendiente por sucursal dentro de la
 *      ventana de `uniqueFor` (60 segundos).
 *   2. La restricción es por sucursal: dos sucursales distintas generan dos
 *      trabajos, porque `uniqueId()` incluye el id de la sucursal.
 *   3. Vencido el plazo del candado, un nuevo despacho vuelve a aceptarse:
 *      la supresión amortigua ráfagas, no congela el refresco.
 */
test('refresh dispatch suppresses duplicates per store until the unique lock expires', function () {
    // La cola se fakea para poder contar los despachos sin ejecutar pings
    // reales contra la red, y la caché se cambia a `array` para que el
    // candado viva dentro del proceso del test y no dependa de un backend
    // compartido entre pruebas.
    //
    // `store_code` es una columna única en la base: las dos sucursales del
    // escenario necesitan códigos distintos por esa razón, no por casualidad.
    config(['cache.default' => 'array']);
    Queue::fake();
    $stores = collect(['First', 'Second'])->map(fn ($name) => Team::factory()->create()->stores()->create([
        'store_code' => $name, 'name' => $name, 'company' => 16,
        'base_ip' => '192.168.1.100', 'address' => '1 Main Street',
        'neighborhood' => 'Center', 'city' => 'Example City',
        'postal_code' => '12345', 'state' => 'Example State',
    ]));
    [$first, $second] = $stores->all();
    $service = app(StoreService::class);

    // El segundo despacho de la misma sucursal es el que tiene que
    // desaparecer: el candado de unicidad ya está tomado y el framework
    // descarta el trabajo antes de encolarlo.
    //
    // El de la otra sucursal sí pasa, porque el candado se indexa por
    // `uniqueId()`, que incluye el id de la sucursal. Por eso el conteo
    // esperado es 2 y no 1.
    $service->refreshStatusNow($first->id);
    $service->refreshStatusNow($first->id);
    $service->refreshStatusNow($second->id);

    // `assertPushed` con un callback inspecciona el trabajo encolado:
    // verifica que cada uno apunta a la sucursal correcta, no solo que
    // hubo dos.
    Queue::assertPushed(RefreshStoreStatusJob::class, 2);
    Queue::assertPushed(RefreshStoreStatusJob::class, fn ($job) => $job->store->is($first));
    Queue::assertPushed(RefreshStoreStatusJob::class, fn ($job) => $job->store->is($second));

    // Pasado el plazo de unicidad (`uniqueFor = 60`), el candado vence y un
    // nuevo refresco de la misma sucursal vuelve a encolarse. Es la garantía
    // de que la supresión es temporal: amortigua una ráfaga, no apaga el
    // refresco.
    //
    // Como la cola está fakeada, el trabajo nunca se ejecuta y por eso el
    // candado nunca se libera por fin de trabajo: la única salida es el
    // vencimiento del plazo.
    //
    // Son 61 segundos y no 60 a propósito: el instante exacto de la
    // expiración no debe decidir el resultado del test.
    $this->travel(61)->seconds();
    $service->refreshStatusNow($first->id);
    Queue::assertPushed(RefreshStoreStatusJob::class, 3);
});
