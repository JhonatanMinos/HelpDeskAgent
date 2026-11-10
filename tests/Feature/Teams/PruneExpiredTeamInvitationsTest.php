<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;

/**
 * Limpieza programada de las invitaciones vencidas.
 *
 * Las invitaciones se guardan con una fecha de caducidad y el scheduler
 * borra las que ya pasaron. Este archivo fija el alcance exacto de esa
 * limpieza: qué filas se van y, sobre todo, cuáles tienen que sobrevivir.
 *
 * Invariantes que este archivo protege:
 *
 *   1. Solo se borran invitaciones con `expires_at` en el pasado.
 *   2. Una invitación sin fecha de caducidad nunca se borra sola.
 *   3. La limpieza no toca las invitaciones todavía vigentes.
 */

// El scheduler borra las invitaciones vencidas y solo esas. El test lanza
// `schedule:run` en lugar de invocar la limpieza a mano, porque lo que
// importa es que la tarea esté programada y se dispare de verdad.
test('expired invitations are deleted by the scheduled cleanup', function () {
    // "Ahora" queda fijado al inicio del día: sin esto la comparación con
    // `expires_at` dependería del reloj y el resultado podría variar.
    $this->travelTo(now()->startOfDay());

    $owner = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    // Los tres estados que la limpieza tiene que distinguir: vencida,
    // vigente y sin fecha de caducidad.
    $expiredInvitation = TeamInvitation::factory()->expired()->create([
        'team_id' => $team->id,
        'invited_by' => $owner->id,
    ]);

    $unexpiredInvitation = TeamInvitation::factory()->expiresIn(1)->create([
        'team_id' => $team->id,
        'invited_by' => $owner->id,
    ]);

    $invitationWithoutExpiration = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'invited_by' => $owner->id,
    ]);

    // `schedule:run` dispara las tareas vencidas del plan. La limpieza es
    // una `Schedule::call` con un `delete` acotado por `expires_at`.
    $this->artisan('schedule:run')->assertSuccessful();

    $this->assertDatabaseMissing('team_invitations', [
        'id' => $expiredInvitation->id,
    ]);

    $this->assertDatabaseHas('team_invitations', [
        'id' => $unexpiredInvitation->id,
    ]);

    $this->assertDatabaseHas('team_invitations', [
        'id' => $invitationWithoutExpiration->id,
    ]);
});
