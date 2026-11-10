<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Contrato de la confirmación de contraseña.
 *
 * Algunas operaciones sensibles exigen revalidar la contraseña. La pantalla de
 * confirmación es la primera mitad de ese mecanismo; la segunda es la marca
 * auth.password_confirmed_at que queda en la sesión y que el middleware
 * 'password.confirm' consulta antes de dejar pasar la operación protegida.
 *
 * Invariantes que este archivo fija:
 *
 *   1. La pantalla de confirmación solo es accesible con sesión iniciada.
 *   2. La pantalla renderiza el componente auth/confirm-password que espera
 *      el frontend.
 */

// Humo con identidad: además del 200 se afirma el componente de Inertia, para
// que un cambio accidental de nombre en el frontend rompa el test y no la app.
test('confirm password screen can be rendered', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(route('password.confirm'));

    $response->assertOk();

    $response->assertInertia(fn (Assert $page) => $page
        ->component('auth/confirm-password'),
    );
});

// Un invitado no puede llegar a la pantalla: el guard lo manda al login. Es
// la mitad visible del control; la otra es que sin sesión no existe una
// marca auth.password_confirmed_at que alguien pueda reutilizar.
test('password confirmation requires authentication', function () {
    $response = $this->get(route('password.confirm'));

    $response->assertRedirect(route('login'));
});
