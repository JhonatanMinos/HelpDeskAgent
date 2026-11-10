<?php

use App\Models\User;
use Illuminate\Foundation\Vite;

/**
 * Contrato del entorno en el que corre el suite.
 *
 * La suite puede estar verde y aun así estar mintiendo: si la base de datos no
 * se limpia entre tests, un test que depende del orden de ejecución sigue
 * verde durante meses y después falla de otra forma en CI. Si el entorno exige
 * assets compilados, el síntoma es un "Vite manifest not found" que se confunde
 * con un problema de frontend en lugar de con un problema del andamiaje.
 *
 * Estos tests vigilan el andamiaje, no el producto: son la defensa contra que
 * el propio suite se degrade. La idea que debe llevarse un lector es que el
 * aislamiento del entorno de pruebas es un contrato que hay que verificar
 * explícitamente, no una consecuencia gratis de usar `RefreshDatabase`.
 *
 * Invariantes que este archivo fija:
 *   1. Cada test de Feature arranca con la base de datos vacía.
 *   2. Los datos escritos por un test no sobreviven al test siguiente.
 *   3. Las vistas se renderizan sin necesidad de assets de Vite generados.
 */

// Verifica el punto de partida de un test de Feature: la tabla `users` está
// vacía antes de escribir nada. Si este conteo no fuera cero, el resto de la
// suite estaría operando sobre datos heredados de otro test.
test('feature tests start with an isolated database', function () {
    // `phpunit.xml` define el entorno del suite: `DB_CONNECTION=sqlite` con
    // `DB_DATABASE=:memory:` (la base vive en la memoria del proceso),
    // `QUEUE_CONNECTION=sync` (los jobs se ejecutan en línea, sin worker) y
    // caché, sesión y correo en `array`. `RefreshDatabase` migra una sola vez
    // por proceso y envuelve cada test en una transacción.
    $this->assertDatabaseCount('users', 0);

    User::factory()->create();

    $this->assertDatabaseCount('users', 1);
});

// Este test solo tiene sentido junto al anterior: repite los mismos conteos
// para demostrar que el usuario creado en el test previo no sobrevivió. El
// aislamiento entre tests no depende de borrar filas, sino de que la
// transacción que envuelve a cada test se revierta al terminar. Si fallara,
// la causa no sería "el test anterior no limpió", sino una reversión rota.
test('feature tests do not inherit data from another test', function () {
    $this->assertDatabaseCount('users', 0);

    User::factory()->create();

    $this->assertDatabaseCount('users', 1);
});

// Las vistas se renderizan sin el manifiesto de Vite: el suite no puede
// depender de `npm run build`. `withoutVite()`, invocado en el `setUp()` de
// `Tests\TestCase`, sustituye la instancia de Vite por una que devuelve un
// `HtmlString` vacío, así el HTML llega sin etiquetas `<script>`. El cast a
// string es necesario porque el valor devuelto es un objeto `Htmlable`.
test('feature views do not require generated Vite assets', function () {
    expect((string) app(Vite::class)(['resources/js/app.tsx']))->toBe('');
});
