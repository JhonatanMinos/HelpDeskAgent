<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Contrato del alta de cuentas.
 *
 * El registro es el único punto donde la aplicación crea usuarios, y lo hace a
 * través de CreateNewUser, que valida la entrada y crea el equipo personal
 * dentro de una transacción. Estos tests fijan qué puede hacer la persona
 * inmediatamente después de registrarse y qué contexto recibe la pantalla.
 *
 * Invariantes que este archivo fija:
 *
 *   1. La pantalla de registro renderiza y expone el contexto de la
 *      invitación pendiente cuando la URL trae un código válido.
 *   2. Un alta válida deja al usuario autenticado de inmediato.
 *   3. La respuesta de registro apunta al dashboard del equipo del usuario.
 */

// Humo: el formulario de alta existe y responde 200.
test('registration screen can be rendered', function () {
    $response = $this->get(route('register'));

    $response->assertOk();
});

// La invitación pendiente se resuelve igual que en el login: solo si sigue
// sin aceptarse y sin expirar, y solo se expone el código y el nombre del
// equipo, nunca datos de la cuenta que se invita.
test('registration screen includes team invitation context', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create(['name' => 'Laravel Team']);
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'email' => 'invited@example.com',
        'invited_by' => $owner->id,
    ]);

    $response = $this->get(route('register', ['invitation' => $invitation->code]));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('auth/register')
        ->where('teamInvitation.code', $invitation->code)
        ->where('teamInvitation.teamName', 'Laravel Team'),
    );
});

// Un alta válida autentica de inmediato: el 302 con la sesión ya abierta es
// la prueba de que el registro no deja al usuario en un limbo "creado pero sin
// entrar". El destino se resuelve al equipo personal que CreateNewUser acaba
// de crear, y la comparación con route('dashboard') funciona porque ese
// equipo quedó como parámetro por defecto en el generador de URLs.
test('new users can register', function () {
    $response = $this->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();

    $user = User::where('email', 'test@example.com')->first();
    $response->assertRedirect(route('dashboard'));
});
