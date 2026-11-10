<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Contrato del dashboard y de las invitaciones pendientes.
 *
 * El dashboard muestra dos cosas: el resumen operativo del equipo (cubierto
 * aparte en DashboardOverviewTest) y las invitaciones que esperan a la persona
 * que está conectada. Estos tests fijan el segundo contrato: a quién se le
 * muestra una invitación y con qué forma.
 *
 * La idea que hay que llevarse es que el filtro de invitaciones es por correo
 * y no por membresía: la persona todavía no pertenece al equipo, así que la
 * única forma de reconocerla es la dirección con la que fue invitada. Y que
 * filtrar no es borrar: una invitación vencida desaparece de la pantalla, pero
 * la fila sigue existiendo.
 *
 * Invariantes que este archivo protege:
 *
 *   1. solo aparecen invitaciones dirigidas al correo del usuario conectado;
 *   2. una invitación aceptada o vencida no se muestra, pero no se elimina;
 *   3. el prop expone el equipo anidado (`team.name`, `team.slug`), no un
 *      `teamName` plano.
 */

// Humo del acceso: sin sesión no hay dashboard. La ruta exige autenticación,
// así que un visitante anónimo aterriza en la pantalla de login.
test('guests are redirected to the login page', function () {
    // La factory crea el equipo personal del usuario y, de paso, fija el valor
    // por defecto de `{current_team}` en el generador de URLs: sin ese
    // equipo, `route('dashboard')` resolvería a una URL que no existe.
    $user = User::factory()->create();
    $team = $user->currentTeam;

    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

// Humo del lado positivo: con sesión y con un equipo personal asignado, la
// pantalla responde 200. El contenido del dashboard está fijado en otros
// archivos; acá importa que la ruta exista y sea accesible.
test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    $response = $this
        ->actingAs($user)
        ->get(route('dashboard'));

    $response->assertOk();
});

// La invitación pendiente se muestra a la persona que todavía no es miembro
// del equipo: el único dato que la identifica es el correo con el que fue
// invitada, y la comparación ignora mayúsculas y minúsculas. El prop expone
// el equipo anidado porque la vista necesita nombre y slug para construir el
// enlace de aceptación.
test('dashboard includes pending invitations for the authenticated user', function () {
    $owner = User::factory()->create(['name' => 'Taylor Otwell']);
    $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
    $team = Team::factory()->create(['name' => 'Laravel Team']);

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'email' => 'invited@example.com',
        'invited_by' => $owner->id,
    ]);

    $response = $this
        ->actingAs($invitedUser)
        ->get(route('dashboard'));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('dashboard')
        ->has('pendingInvitations', 1)
        ->where('pendingInvitations.0.code', $invitation->code)
        ->where('pendingInvitations.0.inviterName', 'Taylor Otwell')
        ->where('pendingInvitations.0.team.name', 'Laravel Team')
        ->where('pendingInvitations.0.team.slug', $team->slug)
        // La forma del prop también es contrato: el equipo viene anidado y el
        // `teamName` plano no existe, para que el frontend no pueda leer dos
        // versiones distintas del mismo dato.
        ->missing('pendingInvitations.0.teamName'),
    );
});

// Una invitación ya aceptada deja de ofrecerse: el filtro mira `accepted_at`
// y la esconde, aunque la fila siga existiendo como parte del historial del
// equipo.
test('dashboard does not include accepted invitations', function () {
    $owner = User::factory()->create();
    $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    TeamInvitation::factory()->accepted()->create([
        'team_id' => $team->id,
        'email' => 'invited@example.com',
        'invited_by' => $owner->id,
    ]);

    $response = $this
        ->actingAs($invitedUser)
        ->get(route('dashboard'));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('dashboard')
        ->has('pendingInvitations', 0),
    );
});

// Una invitación vencida desaparece de la pantalla, pero la limpieza no es
// tarea de este controlador: la fila se conserva y la poda de invitaciones
// vencidas vive en un comando aparte. La segunda aserción es la que protege
// esa separación entre filtrar y borrar.
test('dashboard excludes expired invitations without deleting them', function () {
    $owner = User::factory()->create();
    $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $invitation = TeamInvitation::factory()->expired()->create([
        'team_id' => $team->id,
        'email' => 'invited@example.com',
        'invited_by' => $owner->id,
    ]);

    $response = $this
        ->actingAs($invitedUser)
        ->get(route('dashboard'));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('dashboard')
        ->has('pendingInvitations', 0),
    );

    $this->assertDatabaseHas('team_invitations', [
        'id' => $invitation->id,
    ]);
});

// La invitación de otra persona no aparece ni se toca. El filtro es por
// correo, así que ni siquiera el nombre del equipo ajeno llega al prop.
test('dashboard does not include or delete other users invitations', function () {
    $owner = User::factory()->create();
    $invitedUser = User::factory()->create(['email' => 'invited@example.com']);
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $invitation = TeamInvitation::factory()->expired()->create([
        'team_id' => $team->id,
        'email' => 'someone@example.com',
        'invited_by' => $owner->id,
    ]);

    $response = $this
        ->actingAs($invitedUser)
        ->get(route('dashboard'));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('dashboard')
        ->has('pendingInvitations', 0),
    );

    $this->assertDatabaseHas('team_invitations', [
        'id' => $invitation->id,
    ]);
});
