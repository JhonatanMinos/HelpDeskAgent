<?php

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;

/**
 * Contrato del reenvío del aviso de verificación de correo.
 *
 * Pedir un nuevo correo de verificación es una operación disponible para
 * cualquier persona con sesión, así que su regla principal es negativa: solo
 * se notifica a quien todavía no verificó su correo. Estos tests fijan esa
 * frontera y el destino de cada respuesta.
 *
 * Invariantes que este archivo fija:
 *
 *   1. Una cuenta sin verificar recibe la notificación VerifyEmail.
 *   2. Una cuenta ya verificada no genera ninguna notificación.
 *   3. Cada rama responde con su propio redirect.
 */

// El camino feliz del reenvío: la cuenta sin verificar recibe el aviso.
// Notification::fake() graba la notificación en memoria para poder afirmarla
// sin tocar el transporte real.
test('sends verification notification', function () {
    Notification::fake();

    $user = User::factory()->unverified()->create();

    $this->actingAs($user)
        ->post(route('verification.send'))
        ->assertRedirect(route('home'));

    Notification::assertSentTo($user, VerifyEmail::class);
});

// El caso negativo protege contra el envío masivo de correos a cuentas ya
// verificadas. La respuesta además cambia de destino: en vez de volver al
// formulario, manda al dashboard, porque no queda nada pendiente que hacer.
test('does not send verification notification if email is verified', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('verification.send'))
        ->assertRedirect('/dashboard');

    Notification::assertNothingSent();
});
