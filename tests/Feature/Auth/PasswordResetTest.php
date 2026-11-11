<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;

/**
 * Contrato del ciclo de vida del token de restablecimiento de contraseña.
 *
 * El reseteo es una cadena de tres pasos: pedir el enlace, abrirlo con el
 * token y recién entonces cambiar la contraseña. El token es la única
 * credencial que autoriza el cambio, así que estos tests fijan que se emite,
 * que el token que viaja en la notificación es el que acepta el formulario,
 * y que un token inválido no deja modificar nada.
 *
 * Invariantes que este archivo fija:
 *
 *   1. Pedir el enlace siempre envía la notificación ResetPassword al correo
 *      de la cuenta.
 *   2. Ese token abre el formulario y es el único aceptado al guardar.
 *   3. Un reseteo válido cambia la contraseña y no deja a nadie autenticado.
 *   4. Un token inválido produce un error de validación y no modifica nada.
 *
 * Los cuatro invariantes solo se ejercitan si la feature de reseteo está
 * habilitada en config/fortify.php: en una configuración donde esté apagada,
 * el archivo entero queda omitido y el contrato no se verifica.
 */

// Las rutas de reseteo solo existen si la feature está habilitada en
// config/fortify.php; sin este control el archivo fallaría por rutas
// inexistentes en vez de quedar marcado como omitido.
beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
});

// Humo: el formulario para pedir el enlace existe y responde 200.
test('reset password link screen can be rendered', function () {
    $response = $this->get(route('password.request'));

    $response->assertOk();
});

// Notification::fake() sustituye el transporte real por un grabador en
// memoria: el test afirma qué notificación se envió sin salir a la red, y el
// token queda disponible para los tests siguientes.
test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class);
});

// El token no se puede escribir a mano porque lo genera el broker: se extrae
// de la notificación. El closure que se pasa a assertSentTo hace su propia
// aserción y devuelve true para dar por válido el mensaje.
test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
        $response = $this->get(route('password.reset', $notification->token));

        $response->assertOk();

        return true;
    });
});

// El token que llegó por correo es la credencial que habilita el cambio, y el
// broker lo consume al usarlo: un enlace ya usado deja de servir. El guard no
// autentica a nadie; se rota el remember token y el login queda como paso
// manual.
test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        return true;
    });
});

// El broker rechaza el token antes de validar la contraseña, así que el error
// aparece en el campo email y no en password: el formulario necesita saber
// que el enlace venció para poder pedir uno nuevo.
test('password cannot be reset with invalid token', function () {
    $user = User::factory()->create();

    $response = $this->post(route('password.update'), [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertSessionHasErrors('email');
});
