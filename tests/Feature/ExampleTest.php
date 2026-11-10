<?php

/**
 * Prueba de humo del enrutado público.
 *
 * El test más pequeño del suite de `Feature`: verifica que la ruta de entrada
 * de la aplicación existe y responde, sin comprobar lógica de negocio. Ese es
 * justamente su valor — si un cambio rompe el arranque de Laravel, el arnés de
 * pruebas o el enrutado base, este test lo detecta antes que cualquier prueba
 * de dominio, y el diagnóstico es más barato que el de un fallo en el centro
 * de la suite.
 *
 * Invariantes que este archivo fija:
 *   1. La ruta nombrada `home` existe en el enrutado web y responde 200.
 *   2. La vista de esa ruta se renderiza sin assets compilados de Vite,
 *      porque el arnés sustituye Vite antes de cada test.
 */

// Prueba de humo del enrutado: basta con que la ruta exista y responda 200.
// El detalle se deja deliberadamente fuera del alcance — la ruta es una
// página de Inertia, y las aserciones sobre el componente y sus props
// (`assertInertia`) corresponden a los tests de dominio que dependen de ese
// contenido. Un fallo aquí apunta al arnés o al arranque, no al producto.
test('returns a successful response', function () {
    $response = $this->get(route('home'));

    $response->assertOk();
});
