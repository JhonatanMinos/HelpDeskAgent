<?php

use App\Enums\TeamRole;
use App\Models\Store;
use App\Models\Team;
use App\Models\TelegramConversation;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Contrato de las relaciones Eloquent y de la forma de los props de Inertia.
 *
 * Este archivo ata dos capas que se rompen en silencio: la estructura de las
 * relaciones del modelo y el JSON que Inertia entrega a la vista. Un cambio de
 * `belongsTo` a `hasOne`, un nombre de relación distinto o un formato de
 * fecha diferente no producen ningún error de PHP: producen `null` o una
 * cadena con otra forma, y el síntoma recién aparece en el navegador, a
 * kilómetros del commit que lo causó.
 *
 * Por eso son guardas de arquitectura y no pruebas de negocio: no miden lo que
 * la aplicación hace, miden la forma del contrato entre el backend y el
 * frontend.
 *
 * Invariantes que este archivo fija:
 *   1. `TelegramConversation::store()` es un `BelongsTo` hacia `Store` con clave foránea `store_id`.
 *   2. El detalle de ticket expone las fechas con el formato exacto que consume la vista.
 *   3. Las relaciones anidadas llegan al cliente con el nombre y la profundidad que usa la vista.
 */

// La relación se inspecciona sobre el objeto que devuelve el modelo, sin
// tocar la base de datos: tipo de relación, modelo relacionado y nombre de la
// clave foránea.
//
// Se comparan los tres porque cada uno falla de forma distinta. Si `store()`
// pasara a ser `hasOne` o `hasMany`, lo delata el tipo; si apuntara a otro
// modelo, lo delata el modelo relacionado; y si la clave foránea cambiara de
// nombre, `getForeignKeyName()` lo revela aunque todo lo demás siga igual.
test('telegram conversations expose their store relationship', function () {
    $relationship = (new TelegramConversation)->store();

    expect($relationship)->toBeInstanceOf(BelongsTo::class)
        ->and($relationship->getRelated())->toBeInstanceOf(Store::class)
        ->and($relationship->getForeignKeyName())->toBe('store_id');
});

// Este test fija la forma del JSON que consume el frontend, no la lógica del
// ticket. `assertInertia` compara rutas exactas de props: renombrar una
// relación en PHP deja el prop vacío sin que ninguna llamada PHP falle, y el
// síntoma recién se ve en el navegador, lejos del commit que lo causó. La
// aserción de `component` fija además qué página Vue recibe esos props.
test('ticket detail preserves date casts and nested relationship fields', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    // La pertenencia al equipo es obligatoria: la ruta `tickets.show` vive
    // detrás del middleware `EnsureTeamMembership`, que aborta con 403 si la
    // persona no pertenece al equipo de la URL.
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
    // La misma persona es creadora y asignada a propósito: `creator` y
    // `assignee` son relaciones distintas, respaldadas por claves foráneas
    // distintas (`created_by` y `assigned_to`), y el detalle expone las dos.
    $ticket = Ticket::factory()->create([
        'team_id' => $team->id,
        'created_by' => $user->id,
        'assigned_to' => $user->id,
        'due_date' => '2026-10-29',
        'resolved_at' => '2026-10-28 12:30:00',
    ]);
    // El índice `0` que se comprueba más abajo exige que `comments()` y
    // `activities()` devuelvan colecciones: si una pasara a `hasOne`, la prop
    // `ticket.comments.0.body` desaparecería en silencio, sin error de PHP.
    $ticket->comments()->create(['user_id' => $user->id, 'body' => 'Contract regression']);
    $ticket->activities()->create(['user_id' => $user->id, 'type' => 'created']);

    // Las fechas se comparan como cadenas exactas porque el controlador las
    // formatea a mano con `toDateString()` y `toDateTimeString()`: un cambio
    // en el cast del modelo cambiaría el formato de salida y el `new Date(...)`
    // del frontend interpretaría otra fecha.
    $this->actingAs($user)
        ->get(route('tickets.show', ['current_team' => $team->slug, 'ticket' => $ticket->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tickets/show')
            ->where('ticket.due_date', '2026-10-29')
            ->where('ticket.resolved_at', '2026-10-28 12:30:00')
            ->where('ticket.creator.id', $user->id)
            ->where('ticket.assignee.name', $user->name)
            ->where('ticket.comments.0.body', 'Contract regression')
            ->where('ticket.comments.0.user.id', $user->id)
            ->where('ticket.activities.0.type', 'created')
            ->where('ticket.activities.0.user.id', $user->id));
});
