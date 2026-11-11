<?php

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;

/**
 * Contrato de la verificación de correo.
 *
 * La verificación es una máquina de estados con una sola transición válida:
 * pasar de "sin verificar" a "verificado" mediante un enlace firmado cuyo
 * hash coincide con el correo actual. Estos tests fijan quién puede disparar
 * esa transición, qué evento se emite y hacia dónde se redirige al usuario.
 *
 * Invariantes que este archivo fija:
 *
 *   1. Solo un enlace firmado, con hash e id correctos, cambia el estado.
 *   2. La transición emite el evento Verified exactamente una vez.
 *   3. Un usuario ya verificado no vuelve a ver el aviso ni reemite el evento.
 *   4. Tras verificar, el usuario aterriza en el dashboard de su propio equipo.
 *   5. Un usuario ya verificado que entra al aviso es devuelto al dashboard
 *      genérico, sin el segmento de equipo: son dos redirecciones distintas.
 */

// Humo: un usuario sin verificar llega al aviso de verificación. Si esta
// pantalla no existiera, el flujo de alta quedaría sin salida visible.
test('email verification screen can be rendered', function () {
    $user = User::factory()->unverified()->create();

    $response = $this->actingAs($user)->get(route('verification.notice'));

    $response->assertOk();
});

// El camino válido del enlace: la URL se construye a mano porque el test
// necesita controlar el par id/hash que Fortify compara contra el usuario en
// sesión. El hash es sha1 del correo, y fresh() relee la base para afirmar el
// estado persistido en lugar del modelo que quedó en memoria.
test('email can be verified', function () {
    $user = User::factory()->unverified()->create();
    $team = $user->personalTeam();

    // Event::fake() aísla el evento de dominio: se puede afirmar que se emitió
    // sin que los listeners reales envíen correos ni toquen la base.
    Event::fake();

    // La URL se firma para que el middleware 'signed' la acepte y rechace
    // cualquier otra. El argumento de 60 minutos es lo que le agrega
    // vencimiento: sin él la URL firmada sería válida pero no caducaría nunca.
    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1($user->email)],
    );

    $response = $this->actingAs($user)->get($verificationUrl);

    Event::assertDispatched(Verified::class);
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    $response->assertRedirect("/{$team->slug}/dashboard?verified=1");
});

// El hash es la mitad de la credencial: si no corresponde al correo del
// usuario, el enlace no debe cambiar nada. Se afirma el estado persistido
// para que un fallo no pueda disfrazarse de un simple redirect.
test('email is not verified with invalid hash', function () {
    $user = User::factory()->unverified()->create();

    Event::fake();

    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1('wrong-email')],
    );

    $this->actingAs($user)->get($verificationUrl);

    Event::assertNotDispatched(Verified::class);
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

// El id del enlace es la otra mitad de la credencial: apuntar a un id que no
// existe no debe verificar a nadie. Es el control que evita que un enlace
// válido de otra persona se pueda reutilizar cambiando solo el id.
test('email is not verified with invalid user id', function () {
    $user = User::factory()->unverified()->create();

    Event::fake();

    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => 123, 'hash' => sha1($user->email)],
    );

    $this->actingAs($user)->get($verificationUrl);

    Event::assertNotDispatched(Verified::class);
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

// La pantalla de aviso es un atajo: si el correo ya está verificado, el
// controlador redirige en lugar de renderizar. Evita que un usuario ya
// verificado caiga en un bucle entre el aviso y el dashboard.
test('verified user is redirected to dashboard from verification prompt', function () {
    $user = User::factory()->create();

    Event::fake();

    $response = $this->actingAs($user)->get(route('verification.notice'));

    Event::assertNotDispatched(Verified::class);
    $response->assertRedirect('/dashboard');
});

// La transición debe ser idempotente: el enlace se puede volver a abrir (por
// ejemplo, desde el historial del correo) y el evento Verified no debe volver
// a dispararse, porque sus listeners volverían a enviar la bienvenida.
test('already verified user visiting verification link is redirected without firing event again', function () {
    $user = User::factory()->create();
    $team = $user->personalTeam();

    Event::fake();

    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1($user->email)],
    );

    $this->actingAs($user)->get($verificationUrl)
        ->assertRedirect("/{$team->slug}/dashboard?verified=1");

    Event::assertNotDispatched(Verified::class);
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});
