<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;

/**
 * Administración de los integrantes de un equipo.
 *
 * La membresía vive en el pivote `team_members` y su `role` es lo que decide
 * qué puede hacer una persona dentro de cada equipo. Este archivo fija quién
 * puede tocar ese rol y qué pasa con la sesión de la persona expulsada.
 *
 * Invariantes que este archivo protege:
 *
 *   1. Solo el Owner cambia roles y quita miembros; un Admin no puede.
 *   2. El rol Owner no se puede asignar ni quitar: cada equipo tiene una
 *      única persona responsable de administrarlo.
 *   3. Perder la membresía del equipo actual devuelve a la persona a su
 *      equipo personal; nunca se la deja apuntando a un equipo del que ya
 *      no es miembro.
 */

// El rol vive en el pivote, no en la persona: la misma persona puede ser
// Owner en un equipo y Member en otro.
// El assert relee el pivote desde la base, porque lo que importa es el valor
// persistido y no el que quedó cargado en memoria.
test('team member roles can be updated by owners', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $response = $this
        ->actingAs($owner)
        ->patch(route('teams.members.update', [$team, $member]), [
            'role' => TeamRole::Admin->value,
        ]);

    $response->assertRedirect(route('teams.edit', $team));

    expect($team->members()->where('user_id', $member->id)->first()->pivot->role->value)->toEqual(TeamRole::Admin->value);
});

// Admin puede invitar y cancelar invitaciones, pero no tocar roles:
// `member:update` es exclusiva del Owner.
test('team member roles cannot be updated by non owners', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $response = $this
        ->actingAs($admin)
        ->patch(route('teams.members.update', [$team, $member]), [
            'role' => TeamRole::Admin->value,
        ]);

    $response->assertForbidden();
});

// Quitar a un miembro elimina su fila de `team_members`; la persona y el
// equipo quedan intactos, y por eso `belongsToTeam` pasa a falso.
test('team members can be removed by owners', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $response = $this
        ->actingAs($owner)
        ->delete(route('teams.members.destroy', [$team, $member]));

    $response->assertRedirect(route('teams.edit', $team));

    expect($member->fresh()->belongsToTeam($team))->toBeFalse();
});

// `member:remove` también es exclusiva del Owner: un Admin no puede
// quitar a nadie, aunque pueda cancelar invitaciones.
test('team members cannot be removed by non owners', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $response = $this
        ->actingAs($admin)
        ->delete(route('teams.members.destroy', [$team, $member]));

    $response->assertForbidden();
});

// El Owner no se puede quitar a sí mismo: sin Owner el equipo quedaría sin
// quien pueda administrarlo ni borrarlo.
// La comprobación va en el controlador, después de la autorización.
test('team owner cannot be removed', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $response = $this
        ->actingAs($owner)
        ->delete(route('teams.members.destroy', [$team, $owner]));

    $response->assertForbidden();

    expect($owner->fresh()->belongsToTeam($team))->toBeTrue();
});

// Asignar el rol Owner por el formulario está prohibido: `Owner` queda
// fuera de los roles asignables, así que la validación rechaza el valor
// antes de tocar el pivote y el rol anterior se conserva.
test('team member role cannot be set to owner', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $response = $this
        ->actingAs($owner)
        ->patch(route('teams.members.update', [$team, $member]), [
            'role' => TeamRole::Owner->value,
        ]);

    $response->assertSessionHasErrors('role');

    expect($team->members()->where('user_id', $member->id)->first()->pivot->role->value)->toEqual(TeamRole::Member->value);
});

// Perder la membresía del equipo que era el actual no deja a la persona
// apuntando a un equipo del que ya no es miembro: cae a su equipo personal.
// Es la diferencia entre "no pertenece" y "pertenece pero no es el actual",
// y la segunda es la que rompe el aislamiento de las URLs con `current_team`.
test('removed member current team is set to personal team', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $personalTeam = $member->personalTeam();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $member->update(['current_team_id' => $team->id]);

    $this
        ->actingAs($owner)
        ->delete(route('teams.members.destroy', [$team, $member]));

    expect($member->fresh()->current_team_id)->toEqual($personalTeam->id);
});
