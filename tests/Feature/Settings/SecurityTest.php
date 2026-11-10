<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

/**
 * Contrato de la pantalla de seguridad y del cambio de contraseña.
 *
 * Estos tests fijan dos cosas: qué decide mostrar la pantalla de seguridad y
 * qué condiciones debe cumplir un cambio de contraseña. La idea que hay que
 * llevarse es que esta pantalla es sensible —por eso exige confirmar la
 * contraseña antes de renderizarse— y que las capacidades de Fortify se
 * exponen al frontend como props: si una feature está apagada, el prop no
 * existe, no vale `false`.
 *
 * Invariantes que este archivo protege:
 *
 *   1. sin una confirmación reciente de contraseña, la pantalla redirige a la
 *      pantalla de confirmación en lugar de renderizarse;
 *   2. los props de segundo factor y passkeys aparecen solo cuando la feature
 *      correspondiente está habilitada;
 *   3. cambiar la contraseña exige la contraseña actual y la repetición de la
 *      nueva.
 */

// La vista expone las capacidades de Fortify como props, para que el frontend
// decida qué mostrar sin adivinar. Se afirma el estado inicial: sin passkeys
// registradas y sin segundo factor confirmado.
test('security page is displayed', function () {
    // Si la aplicación no habilitó la feature, el test se omite en lugar de
    // fallar por una configuración que está fuera de su alcance.
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    // Estas llamadas no habilitan la feature: solo fijan sus opciones en
    // runtime, que es de donde salen `requiresConfirmation` y la exigencia de
    // contraseña antes de administrar passkeys.
    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);
    Features::passkeys([
        'confirmPassword' => true,
    ]);

    $user = User::factory()->create();

    // `auth.password_confirmed_at` es la marca que mira el middleware
    // RequirePassword: sin ella la ruta redirige antes de renderizar.
    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/security')
            ->where('canManagePasskeys', true)
            ->where('passkeys', [])
            ->where('canManageTwoFactor', true)
            ->where('twoFactorEnabled', false),
        );
});

// La pantalla de seguridad exige una confirmación de contraseña reciente. El
// middleware RequirePassword corre antes del controlador, así que la respuesta
// es una redirección y no un render parcial: no se filtra nada de la página
// protegida.
test('security page requires password confirmation when enabled', function () {
    // Si la aplicación no habilitó la feature, el test se omite en lugar de
    // fallar por una configuración que está fuera de su alcance.
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    $user = User::factory()->create();

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $response = $this->actingAs($user)
        ->get(route('security.edit'));

    $response->assertRedirect(route('password.confirm'));
});

// Con la feature apagada, la página sigue funcionando pero sin los props de
// segundo factor. Son `missing`, no `false`: el frontend distingue "no
// disponible" de "disponible y desactivado" por la ausencia del prop.
test('security page renders without two factor when feature is disabled', function () {
    // Si la aplicación no habilitó la feature, el test se omite en lugar de
    // fallar por una configuración que está fuera de su alcance.
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    // Vaciar la lista de features simula un despliegue donde la integración no
    // está activa. El resto de la página no debe romperse por eso, y la
    // confirmación de contraseña sigue siendo exigida por la ruta.
    config(['fortify.features' => []]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/security')
            ->where('canManagePasskeys', false)
            ->where('passkeys', [])
            ->where('canManageTwoFactor', false)
            ->missing('twoFactorEnabled')
            ->missing('requiresConfirmation'),
        );
});

// El cambio de contraseña exige la actual y la repetición de la nueva. El
// request manda `password_confirmation`, que es el campo con el que la regla
// `confirmed` compara, así que la prueba los envía iguales a propósito.
test('password can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('security.edit'));

    // Se verifica contra el hash almacenado y no contra un campo plano: lo
    // que importa es el resultado de Hash::check, que es el contrato real del
    // guardado de contraseñas.
    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
});

// La mitad negativa: con la contraseña actual equivocada el cambio se rechaza
// y el error vuelve en el campo `current_password`, que es el que el formulario
// debe señalar en pantalla.
test('correct password must be provided to update password', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    $response
        ->assertSessionHasErrors('current_password')
        ->assertRedirect(route('security.edit'));
});
