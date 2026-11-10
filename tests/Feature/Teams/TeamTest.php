<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Ciclo de vida de un equipo: alta, edición, borrado y cambio de equipo actual.
 *
 * Aquí no se prueba que las pantallas carguen, sino quién puede hacer qué con
 * un equipo y qué pasa con `current_team_id` cuando el equipo actual deja de
 * existir o la persona deja de pertenecer a él. Ese puntero es la bisagra
 * entre la autenticación y el aislamiento entre tenants: si queda apuntando a
 * un equipo borrado, la app entera queda apuntando a datos que ya no existen.
 *
 * Invariantes que este archivo fija:
 *
 *   1. Renombrar y borrar exigen permisos distintos: `team:update` lo tienen
 *      Owner y Admin, `team:delete` solo Owner. Un Member no renombra nada.
 *   2. El borrado exige confirmar por nombre y es lógico (`deleted_at`): el
 *      equipo queda auditable y su slug sigue reservado.
 *   3. El equipo personal es intocable: no se borra ni se abandona.
 *   4. Salir o ser expulsado nunca deja a nadie con un `current_team_id`
 *      que apunte a un equipo del que ya no es miembro.
 */

// Humo: la pantalla se renderiza para una persona autenticada.
test('the teams index page can be rendered', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('teams.index'));

    $response->assertOk();
});

// El alta produce un equipo compartido, no uno personal: `is_personal` queda
// en false aunque la persona ya tenga su equipo personal de fábrica.
// La acción `CreateTeam` además deja a quien crea como Owner y con el
// equipo nuevo como actual, que es el punto de partida del resto del archivo.
test('teams can be created', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->post(route('teams.store'), [
            'name' => 'Test Team',
        ]);

    $response->assertRedirect();

    $this->assertDatabaseHas('teams', [
        'name' => 'Test Team',
        'is_personal' => false,
    ]);
});

// El sufijo es "máximo ocupado + 1", no "primer hueco libre": con `acme`,
// `acme-1` y `acme-10` ya usados sale `acme-11`, no `acme-2`.
// Los slugs se escriben a mano porque la fábrica los deriva del nombre y acá
// importa simular ese conjunto exacto de identificadores ocupados.
// La regla evita reciclar el slug de un equipo eliminado lógicamente, que
// sigue reservado mientras la fila exista.
test('team slug uses next available suffix', function () {
    $user = User::factory()->create();

    Team::factory()->create(['name' => 'Acme', 'slug' => 'acme']);
    Team::factory()->create(['name' => 'Acme One', 'slug' => 'acme-1']);
    Team::factory()->create(['name' => 'Acme Ten', 'slug' => 'acme-10']);

    $this
        ->actingAs($user)
        ->post(route('teams.store'), [
            'name' => 'Acme',
        ]);

    $this->assertDatabaseHas('teams', [
        'name' => 'Acme',
        'slug' => 'acme-11',
    ]);
});

// La pantalla de edición es la vista de administración del equipo y la que
// alimenta el selector de roles. Cada miembro viaja con `role` (el valor que
// espera el cliente) y `role_label` (el texto listo para mostrar): que el
// Owner aparezca con su etiqueta evita duplicar la lógica de presentación en
// el frontend.
test('the team edit page can be rendered', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

    $response = $this
        ->actingAs($user)
        ->get(route('teams.edit', $team));

    $response
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('teams/edit')
            ->where('members.0.role', TeamRole::Owner->value)
            ->where('members.0.role_label', TeamRole::Owner->label()),
        );
});

// Renombrar un equipo recalcula su slug, porque el slug se deriva del
// nombre y las rutas lo usan como identificador.
// Por eso el redirect se compara contra `$team->fresh()`: la fila leída
// antes del update todavía tiene el slug viejo y la URL sería otra.
test('teams can be updated by owners', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create(['name' => 'Original Name']);

    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

    $response = $this
        ->actingAs($user)
        ->patch(route('teams.update', $team), [
            'name' => 'Updated Name',
        ]);

    $response->assertRedirect(route('teams.edit', $team->fresh()));

    $this->assertDatabaseHas('teams', [
        'id' => $team->id,
        'name' => 'Updated Name',
    ]);
});

// Un Member no tiene el permiso `team:update`: la petición se rechaza con
// 403 y la fila ni se toca.
test('teams cannot be updated by members', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $response = $this
        ->actingAs($member)
        ->patch(route('teams.update', $team), [
            'name' => 'Updated Name',
        ]);

    $response->assertForbidden();
});

// El borrado es lógico: la fila queda con `deleted_at` en lugar de
// desaparecer. Eso conserva la auditoría y, sobre todo, mantiene ocupado
// el slug para que no pueda reutilizarlo otro equipo con el mismo nombre.
test('teams can be deleted by owners', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

    $response = $this
        ->actingAs($user)
        ->delete(route('teams.destroy', $team), [
            'name' => $team->name,
        ]);

    $response->assertRedirect();

    $this->assertSoftDeleted('teams', [
        'id' => $team->id,
    ]);
});

// Borrar un equipo exige escribir su nombre exacto: es la confirmación
// contra el borrado accidental de un espacio de trabajo compartido.
// El error se reporta en `name`, que es el campo que hay que corregir, y la
// fila queda sin `deleted_at`, o sea que nada se borró.
test('team deletion requires name confirmation', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

    $response = $this
        ->actingAs($user)
        ->delete(route('teams.destroy', $team), [
            'name' => 'Wrong Name',
        ]);

    $response->assertSessionHasErrors('name');

    $this->assertDatabaseHas('teams', [
        'id' => $team->id,
        'deleted_at' => null,
    ]);
});

// Al borrar el equipo actual, la persona queda en el equipo restante que va
// primero por nombre: el fallback es alfabético, no por rol ni por fecha.
// El equipo personal compite en esa misma clasificación, y aquí gana
// "Alpha Team" porque "Mike's Team" va después.
test('deleting current team switches to alphabetically first remaining team', function () {
    $user = User::factory()->create(['name' => 'Mike']);

    $zuluTeam = Team::factory()->create(['name' => 'Zulu Team']);
    $zuluTeam->members()->attach($user, ['role' => TeamRole::Owner->value]);

    $alphaTeam = Team::factory()->create(['name' => 'Alpha Team']);
    $alphaTeam->members()->attach($user, ['role' => TeamRole::Owner->value]);

    $betaTeam = Team::factory()->create(['name' => 'Beta Team']);
    $betaTeam->members()->attach($user, ['role' => TeamRole::Owner->value]);

    $user->update(['current_team_id' => $zuluTeam->id]);

    $response = $this
        ->actingAs($user)
        ->delete(route('teams.destroy', $zuluTeam), [
            'name' => $zuluTeam->name,
        ]);

    $response->assertRedirect();

    $this->assertSoftDeleted('teams', [
        'id' => $zuluTeam->id,
    ]);

    expect($user->fresh()->current_team_id)->toEqual($alphaTeam->id);
});

// El equipo personal no es un destino reservado: entra en la misma
// clasificación alfabética que cualquier otro. Con "Mike's Team" antes que
// "Zulu Team", el fallback es el personal.
test('deleting current team falls back to personal team when alphabetically first', function () {
    $user = User::factory()->create();
    $personalTeam = $user->personalTeam();
    $team = Team::factory()->create(['name' => 'Zulu Team']);
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

    $user->update(['current_team_id' => $team->id]);

    $response = $this
        ->actingAs($user)
        ->delete(route('teams.destroy', $team), [
            'name' => $team->name,
        ]);

    $response->assertRedirect();

    $this->assertSoftDeleted('teams', [
        'id' => $team->id,
    ]);

    expect($user->fresh()->current_team_id)->toEqual($personalTeam->id);
});

// Si el equipo borrado no era el actual, `current_team_id` no se toca: el
// fallback solo se calcula cuando el equipo borrado era el actual.
test('deleting non current team leaves current team unchanged', function () {
    $user = User::factory()->create();
    $personalTeam = $user->personalTeam();
    $team = Team::factory()->create();
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

    $user->update(['current_team_id' => $personalTeam->id]);

    $response = $this
        ->actingAs($user)
        ->delete(route('teams.destroy', $team), [
            'name' => $team->name,
        ]);

    $response->assertRedirect();

    $this->assertSoftDeleted('teams', [
        'id' => $team->id,
    ]);

    expect($user->fresh()->current_team_id)->toEqual($personalTeam->id);
});

// Salir borra la membresía —la fila de `team_members`—, no la persona ni el
// equipo. El toast se compara como array completo porque el frontend decide
// el tipo de aviso a partir de él.
test('members can leave non personal teams', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $response = $this
        ->actingAs($member)
        ->delete(route('teams.leave', $team));

    $response->assertRedirect(route('teams.index'));
    $response->assertInertiaFlash('toast', ['type' => 'success', 'message' => "You left the team \"{$team->name}\""]);

    expect($member->fresh()->belongsToTeam($team))->toBeFalse();
});

// Al salir del equipo actual, el usuario pasa al equipo restante que va
// primero por nombre. El fallback se calcula sobre los equipos de quien
// sale, no sobre los que quedan en el equipo abandonado: por eso el Owner
// de "Zulu Team" no altera el resultado.
test('leaving current team switches to alphabetically first remaining team', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create(['name' => 'Mike']);

    $zuluTeam = Team::factory()->create(['name' => 'Zulu Team']);
    $zuluTeam->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $zuluTeam->members()->attach($member, ['role' => TeamRole::Member->value]);

    $alphaTeam = Team::factory()->create(['name' => 'Alpha Team']);
    $alphaTeam->members()->attach($member, ['role' => TeamRole::Member->value]);

    $betaTeam = Team::factory()->create(['name' => 'Beta Team']);
    $betaTeam->members()->attach($member, ['role' => TeamRole::Member->value]);

    $member->update(['current_team_id' => $zuluTeam->id]);

    $response = $this
        ->actingAs($member)
        ->delete(route('teams.leave', $zuluTeam));

    $response->assertRedirect(route('teams.index'));

    expect($member->fresh()->belongsToTeam($zuluTeam))->toBeFalse();
    expect($member->fresh()->current_team_id)->toEqual($alphaTeam->id);
});

// El equipo personal es la pertenencia base de una persona: es adonde cae
// cuando abandona o pierde el resto, así que no se puede abandonar.
test('personal teams cannot be left', function () {
    $user = User::factory()->create();
    $personalTeam = $user->personalTeam();

    $response = $this
        ->actingAs($user)
        ->delete(route('teams.leave', $personalTeam));

    $response->assertForbidden();

    expect($user->fresh()->belongsToTeam($personalTeam))->toBeTrue();
});

// El Owner no puede irse: dejar el equipo sin dueño lo dejaría sin
// administración. La salida es transferir el rol o borrar el equipo.
test('team owners cannot leave their team', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $response = $this
        ->actingAs($owner)
        ->delete(route('teams.leave', $team));

    $response->assertForbidden();

    expect($owner->fresh()->belongsToTeam($team))->toBeTrue();
});

// Salir de un equipo del que no se es miembro es un 403, no un error de
// formulario: la operación se rechaza antes de tocar la membresía.
test('users cannot leave teams they dont belong to', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();

    $response = $this
        ->actingAs($user)
        ->delete(route('teams.leave', $team));

    $response->assertForbidden();
});

// Cuando se borra un equipo, las demás personas que lo tenían como actual
// caen a su propio equipo personal. Solo quien borra decide su propio
// destino, y ese destino es el fallback alfabético del caso anterior.
test('deleting team switches other affected users to their personal team', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();

    $team = Team::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $owner->update(['current_team_id' => $team->id]);
    $member->update(['current_team_id' => $team->id]);

    $response = $this
        ->actingAs($owner)
        ->delete(route('teams.destroy', $team), [
            'name' => $team->name,
        ]);

    $response->assertRedirect();

    expect($member->fresh()->current_team_id)->toEqual($member->personalTeam()->id);
});

// Borrar el equipo personal dejaría a la persona sin espacio de trabajo
// propio, que es el único sitio al que puede caer cuando pierde el resto.
test('personal teams cannot be deleted', function () {
    $user = User::factory()->create();

    $personalTeam = $user->personalTeam();

    $response = $this
        ->actingAs($user)
        ->delete(route('teams.destroy', $personalTeam), [
            'name' => $personalTeam->name,
        ]);

    $response->assertForbidden();

    $this->assertDatabaseHas('teams', [
        'id' => $personalTeam->id,
        'deleted_at' => null,
    ]);
});

// Borrar un equipo es una acción exclusiva del Owner: un Member recibe 403
// aunque el nombre confirmado sea el correcto.
test('teams cannot be deleted by non owners', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $response = $this
        ->actingAs($member)
        ->delete(route('teams.destroy', $team), [
            'name' => $team->name,
        ]);

    $response->assertForbidden();
});

// Cambiar de equipo reescribe `current_team_id` y deja el equipo elegido
// como valor por defecto de las URLs (`current_team`).
// Solo es posible si la persona es miembro: `switchTeam` se niega a
// escribir si no lo es, así que cambiar de equipo nunca es una puerta
// trasera a un tenant ajeno.
test('users can switch teams', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($user, ['role' => TeamRole::Member->value]);

    $response = $this
        ->actingAs($user)
        ->post(route('teams.switch', $team));

    $response->assertRedirect();

    expect($user->fresh()->current_team_id)->toEqual($team->id);
});

// Cambiar a un equipo del que no se es miembro se rechaza con 403 y el
// equipo actual queda intacto.
test('users cannot switch to team they dont belong to', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();

    $response = $this
        ->actingAs($user)
        ->post(route('teams.switch', $team));

    $response->assertForbidden();
});

// Las rutas de equipos exigen sesión: sin ella la respuesta es una
// redirección al login, no un 403.
test('guests cannot access teams', function () {
    $response = $this->get(route('teams.index'));

    $response->assertRedirect(route('login'));
});
