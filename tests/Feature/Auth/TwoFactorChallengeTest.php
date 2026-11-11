<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

/**
 * Contrato de la pantalla de desafío de segundo factor.
 *
 * El segundo factor es un estado intermedio del login: la contraseña ya fue
 * aceptada, pero la sesión todavía no existe. La pantalla solo puede
 * alcanzarse en ese estado, y el login pendiente queda identificado en la
 * sesión mediante la clave login.id.
 *
 * Los invariantes de este archivo solo se ejercitan si la feature de segundo
 * factor está habilitada en config/fortify.php; con la feature apagada el
 * archivo completo queda omitido y el contrato no se verifica.
 *
 * Invariantes que este archivo fija:
 *
 *   1. Sin un login pendiente en la sesión, la pantalla redirige al login.
 *   2. El desafío se alcanza únicamente después de validar la contraseña.
 *   3. La pantalla renderiza el componente auth/two-factor-challenge.
 */

// La ruta del desafío solo se registra cuando la feature de segundo factor
// está habilitada; sin este control el test fallaría por una ruta inexistente
// en vez de quedar omitido.
beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
});

// Sin login.id en la sesión no hay challenged user, y el controlador responde
// con un redirect al login. Si la pantalla se mostrara igual, serviría para
// enumerar qué cuentas tienen segundo factor.
test('two factor challenge redirects to login when not authenticated', function () {
    $response = $this->get(route('two-factor.login'));

    $response->assertRedirect(route('login'));
});

// El recorrido completo: se habilita la feature con sus opciones, se crea un
// usuario con segundo factor confirmado y se pasa por el login. Lo que queda
// en la sesión es el login pendiente, no una sesión autenticada: exactamente
// ese estado intermedio es lo que permite que aparezca el desafío.
test('two factor challenge can be rendered', function () {
    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->withTwoFactor()->create();

    $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->get(route('two-factor.login'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/two-factor-challenge'),
        );
});
