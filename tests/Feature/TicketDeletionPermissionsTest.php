<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Permisos de borrado de tickets.
 *
 * Borrar un ticket es la única acción destructiva del recurso, y por eso su
 * permiso tiene dos componentes: el rol dentro del equipo y la autoría. Este
 * archivo fija la matriz que aplica `TicketController::destroy`.
 *
 * Los invariantes que este archivo protege:
 *
 *   1. **Matriz rol × autoría.** Un `Member` solo borra tickets propios; a
 *      partir de `Admin` (y también de `Owner`) se puede borrar el ticket de
 *      cualquiera. Los casos denegados responden 403.
 *   2. **Rechazo sin escrituras.** En el caso denegado se comparan las tres
 *      tablas implicadas contra una foto previa, así el rechazo no puede
 *      dejar ni una fila tocada ni una actividad.
 *   3. **Borrado lógico con historial.** Un ticket borrado conserva sus
 *      comentarios y su bitácora, y suma una actividad `deleted` registrada
 *      por quien hizo la operación.
 *   4. **Un ticket borrado desaparece de la API.** Detalle, edición, comentarios
 *      y el propio borrado responden 404, y la actividad `deleted` no se
 *      duplica.
 *
 * La jerarquía de rechazos importa: primero el aislamiento entre equipos (404,
 * que no confirma que el ticket exista) y después el permiso (403, que sí
 * confirma que el solicitante está autenticado pero no autorizado).
 */

// El dataset recorre la matriz completa: cuatro filas que cruzan rol y
// autoría con el resultado esperado. La última columna (`$allowed`) decide qué
// rama del assert se ejecuta, así que el dataset ES la tabla de permisos del
// recurso.
test('ticket deletion respects membership role and creator', function (TeamRole $role, bool $ownTicket, bool $allowed) {
    $user = User::factory()->create();
    $creator = $ownTicket ? $user : User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);
    if (! $ownTicket) {
        $team->members()->attach($creator, ['role' => TeamRole::Member->value]);
    }

    $ticket = Ticket::factory()->create(['team_id' => $team->id, 'created_by' => $creator->id]);
    // La bitácora previa simula un ticket que ya tiene historial: el borrado
    // tiene que conservarlo en lugar de arrastrarlo con la fila.
    $ticket->comments()->create(['user_id' => $creator->id, 'body' => 'Keep this comment.']);
    $ticket->activities()->create(['user_id' => $creator->id, 'type' => 'created']);
    $tables = ['tickets', 'ticket_comments', 'ticket_activities'];
    // La foto se toma con `DB::table`, que ignora los scopes del modelo: si se
    // usara el modelo, el soft delete sería invisible en el snapshot y el caso
    // denegado no detectaría una escritura de más.
    $before = collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()]);

    $response = $this->actingAs($user)->delete(route('tickets.destroy', [
        'current_team' => $team->slug,
        'ticket' => $ticket->id,
    ]));

    if ($allowed) {
        $response->assertRedirect(route('tickets.index', ['current_team' => $team->slug]));
        // Borrado lógico: la fila sigue en la tabla con `deleted_at` puesto,
        // pero las consultas normales dejan de verla.
        $this->assertSoftDeleted('tickets', ['id' => $ticket->id]);
        // Los comentarios y la bitácora sobreviven al borrado, y la operación
        // queda registrada con el `user_id` de quien la ejecutó.
        $this->assertDatabaseHas('ticket_comments', ['ticket_id' => $ticket->id, 'body' => 'Keep this comment.']);
        $this->assertDatabaseHas('ticket_activities', ['ticket_id' => $ticket->id, 'type' => 'created']);
        $this->assertDatabaseHas('ticket_activities', ['ticket_id' => $ticket->id, 'type' => 'deleted', 'user_id' => $user->id]);
        // El scope de soft delete hace que el modelo no lo encuentre y que la
        // relación del equipo tampoco lo liste.
        expect(Ticket::find($ticket->id))->toBeNull();
        expect($team->tickets()->whereKey($ticket->id)->exists())->toBeFalse();
        // Ninguna ruta del ticket sigue funcionando: el binding de modelo no
        // resuelve un ticket con `deleted_at`, así que todo responde 404.
        $parameters = ['current_team' => $team->slug, 'ticket' => $ticket->id];
        $this->get(route('tickets.show', $parameters))->assertNotFound();
        $this->patch(route('tickets.update', $parameters), ['title' => 'Changed'])->assertNotFound();
        $this->post(route('tickets.comments.store', $parameters), ['body' => 'New comment'])->assertNotFound();
        $this->delete(route('tickets.destroy', $parameters))->assertNotFound();
        // La segunda tentativa de borrado no llegó al servicio, así que la
        // actividad `deleted` sigue siendo una sola.
        expect($ticket->activities()->where('type', 'deleted')->count())->toBe(1);
    } else {
        // Denegado: 403, y las tres tablas quedan exactamente como estaban.
        $response->assertForbidden();
        foreach ($tables as $table) {
            expect(DB::table($table)->orderBy('id')->get()->toJson())->toBe($before[$table]);
        }
    }
})->with([
    'member cannot delete another creator ticket' => [TeamRole::Member, false, false],
    'member can delete own ticket' => [TeamRole::Member, true, true],
    'admin can delete another creator ticket' => [TeamRole::Admin, false, true],
    'owner can delete another creator ticket' => [TeamRole::Owner, false, true],
]);

// El aislamiento se comprueba antes que el permiso: un ticket de otro equipo
// responde 404 y no 403, para que la respuesta no confirme que ese ticket
// existe. La comparación de `getRawOriginal()` deja claro que la fila ni
// siquiera se tocó, porque un soft delete también habría cambiado ese array.
test('ticket deletion still rejects a ticket outside the routed team', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
    // El factory del ticket crea su propio equipo, así que este ticket no
    // pertenece al equipo de la URL: lo que se prueba acá es aislamiento, no
    // permiso.
    $ticket = Ticket::factory()->create();
    $before = $ticket->fresh()->getRawOriginal();

    $this->actingAs($user)->delete(route('tickets.destroy', [
        'current_team' => $team->slug,
        'ticket' => $ticket->id,
    ]))->assertNotFound();

    expect($ticket->fresh()->getRawOriginal())->toBe($before);
});
