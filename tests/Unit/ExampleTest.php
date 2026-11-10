<?php

/**
 * Prueba de humo del runner de pruebas.
 *
 * El test más pequeño posible: no toca la aplicación, la base de datos ni el
 * sistema de archivos. Su valor es detectar que el runner de Pest está roto
 * (autenticación, configuración, permisos) antes de que un fallo de esos se
 * confunda con un fallo de dominio en el resto del suite.
 *
 * Invariantes que este archivo fija:
 *   1. El runner de Pest puede declarar y ejecutar un test en `tests/Unit`.
 *   2. Los tests de `Unit` corren sin aplicación de Laravel: `tests/Pest.php`
 *      solo engancha `Tests\TestCase` al directorio `Feature`.
 */

// Prueba de humo mínima: verifica que el runner declara, ejecuta y reporta
// el test. Un fallo acá apunta al andamiaje de pruebas, no al producto.
test('that true is true', function () {
    expect(true)->toBeTrue();
});
