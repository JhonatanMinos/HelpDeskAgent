<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse;

/**
 * Contrato del ciclo de vida de la sesión de autenticación.
 *
 * Fortify aporta el motor de autenticación; lo propio de esta aplicación son
 * las respuestas que acotan el redirect al equipo actual y el contexto de
 * invitación que la interfaz muestra antes de entrar. Estos tests fijan el
 * comportamiento observable de ese contrato a través de las rutas reales.
 *
 * Invariantes que este archivo fija:
 *
 *   1. Un login exitoso abre una sesión y aterriza en el dashboard del equipo
 *      actual, nunca en una ruta genérica sin equipo.
 *   2. Un login fallido deja al visitante como invitado, sin sesión parcial.
 *   3. Con segundo factor configurado, la contraseña por sí sola no abre
 *      sesión: solo deja al usuario en estado "challenged".
 *   4. Cerrar sesión deja al usuario como visitante y regenera el token CSRF.
 *   5. Los intentos de login se limitan por combinación de correo e IP.
 */

// Humo puro: la pantalla de login responde 200. Si esto falla, el resto del
// archivo caería por una razón menos informativa.
test('login screen can be rendered', function () {
    $response = $this->get(route('login'));

    $response->assertOk();
});

// El parámetro ?invitation= es la entrada del flujo de invitación: el helper
// teamInvitation() solo lo resuelve si la invitación sigue pendiente y sin
// expirar, y expone código y nombre de equipo para que la persona sepa a qué
// equipo se está uniendo antes de autenticarse.
test('login screen includes team invitation context', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create(['name' => 'Laravel Team']);
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'email' => 'invited@example.com',
        'invited_by' => $owner->id,
    ]);

    $response = $this->get(route('login', ['invitation' => $invitation->code]));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('auth/login')
        ->where('teamInvitation.code', $invitation->code)
        ->where('teamInvitation.teamName', 'Laravel Team'),
    );
});

// El camino feliz: la contraseña correcta abre sesión. El destino no es
// "/dashboard" pelado sino "/{slug}/dashboard", porque redirectPathForCurrentTeam()
// acota el redirect al equipo actual; la comparación con route('dashboard')
// funciona porque ese equipo ya quedó como parámetro por defecto en el
// generador de URLs.
test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard'));
});

// El login con passkey es un contrato JSON: el navegador hace la ceremonia
// WebAuthn y el backend devuelve la URL de destino. No hay kernel HTTP en
// juego, así que la Request se arma a mano con el store de sesión y el
// resolver de usuario para que la respuesta tenga con qué trabajar.
test('passkey login response redirects to the current team dashboard', function () {
    $user = User::factory()->create();

    // El header Accept: application/json es lo que activa wantsJson() y hace
    // que la respuesta devuelva el destino en JSON en lugar de un 302.
    $request = Request::create(route('login', absolute: false), 'GET', server: [
        'HTTP_ACCEPT' => 'application/json',
    ]);
    $request->setLaravelSession($this->app['session.store']);
    $request->setUserResolver(fn () => $user);

    $jsonResponse = app(PasskeyLoginResponse::class)->toResponse($request);

    expect($jsonResponse->getData()->redirect)->toBe(route('dashboard', ['current_team' => $user->personalTeam()->slug]));
});

// Con segundo factor activo, la contraseña no alcanza. La acción
// Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable del pipeline
// corre antes de
// AttemptToAuthenticate: valida la credencial, deja el id del usuario en la
// sesión y corta el login. Por eso el test comprueba que sigue siendo
// invitado y que el id quedó guardado, en vez de una sesión completa.
test('users with two factor enabled are redirected to two factor challenge', function () {
    // Si la app desactiva el feature, la ruta de desafío ni siquiera existe;
    // se omite el test en lugar de fallar por una razón de configuración.
    if (! Features::canManageTwoFactorAuthentication()) {
        $this->markTestSkipped('Two-factor authentication is not enabled.');
    }

    // 'confirm' exige que el segundo factor esté confirmado antes de desafiar
    // al usuario, y 'confirmPassword' pide la contraseña otra vez al activarlo.
    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    // withTwoFactor() deja el secreto, los códigos de recuperación y
    // two_factor_confirmed_at listos: sin esa confirmación el usuario no sería
    // desafiado y el login con contraseña sí abriría sesión.
    $user = User::factory()->withTwoFactor()->create();

    $response = $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertRedirect(route('two-factor.login'));
    $response->assertSessionHas('login.id', $user->id);
    $this->assertGuest();
});

// El gemelo negativo del login exitoso: una contraseña incorrecta no debe
// dejar ninguna sesión abierta, ni siquiera una sesión parcial que sirviera
// para reintentar sin volver a pasar por el login.
test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

// El logout no solo olvida al usuario: el guard cierra la sesión y el
// controlador de Fortify la invalida por completo y regenera el token CSRF,
// de modo que una pestaña abierta con el token anterior no pueda reenviar
// formularios. El test solo comprueba el efecto observable: el usuario queda
// como visitante y la respuesta redirige al home.
test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('logout'));

    $this->assertGuest();
    $response->assertRedirect(route('home'));
});

// La clave del limitador es el hash de "login" + correo + IP, porque el
// middleware de throttling hashea la clave del limitador con nombre. Se
// precargan los cinco intentos por minuto tolerados para simular la cuenta ya
// bloqueada: el intento siguiente debe responder 429 sin importar si la
// contraseña es correcta. Ese 5 es un literal del test, no una lectura de la
// configuración: el limitador real lo define RateLimiter::for('login') en
// FortifyServiceProvider y el test lo tiene en cuenta a mano.
test('users are rate limited', function () {
    $user = User::factory()->create();

    // 127.0.0.1 es la IP del cliente de test; el par correo + IP es lo que
    // define el bucket donde se acumulan los intentos.
    RateLimiter::increment(md5('login'.implode('|', [$user->email, '127.0.0.1'])), amount: 5);

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $response->assertTooManyRequests();
});
