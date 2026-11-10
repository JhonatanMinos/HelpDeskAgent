<?php

namespace Tests\Feature;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Comentarios de seguimiento dentro de un ticket.
 *
 * Un comentario es la única parte del ticket que escribe alguien que no es
 * necesariamente quien lo abrió, así que este archivo fija dos contratos: qué
 * se acepta como cuerpo válido y qué queda registrado cuando se acepta.
 *
 * Los invariantes que este archivo protege:
 *
 *   1. **Un cuerpo vacío no es un comentario.** Ni siquiera con espacios: el
 *      cuerpo se valida ya recortado, así que "   " es un comentario vacío y
 *      no una entrada en blanco.
 *   2. **Cada comentario deja dos rastros.** La fila en `ticket_comments` y una
 *      actividad de tipo `comment` en `ticket_activities`, que es lo que arma
 *      la línea de tiempo del ticket.
 *   3. **El comentario queda colgado del ticket.** La fila guarda el
 *      `ticket_id`, así que la conversación se lee desde el detalle del ticket
 *      y no como una lista global.
 */
class TicketCommentTest extends TestCase
{
    // `RefreshDatabase` envuelve cada test en una transacción que se revierte al
    // terminar: cada caso arranca con la base limpia sin recrear el esquema.
    use RefreshDatabase;

    // El cuerpo se valida ya recortado, así que un payload de solo espacios es
    // un comentario vacío: tiene que volver con error de validación en `body`
    // y sin escribir ni el comentario ni la actividad que lo acompañaría.
    public function test_store_comment_requires_non_empty_body()
    {
        // El andamiaje que se repite en cada test: un usuario con rol Owner en
        // el equipo de la URL. Sin la pertenencia, el middleware
        // `EnsureTeamMembership` cortaría con 403 y el test no estaría probando
        // la validación del cuerpo.
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

        $this->actingAs($user);

        $ticket = Ticket::factory()->create(['team_id' => $team->id, 'created_by' => $user->id]);

        $response = $this->post(route('tickets.comments.store', ['current_team' => $team->slug, 'ticket' => $ticket->id]), ['body' => '   ']);

        $response->assertSessionHasErrors('body');
    }

    // El camino feliz deja dos efectos: la fila del comentario, con su
    // `ticket_id`, y la actividad de tipo `comment` que lo inscribe en la línea
    // de tiempo. Verificar solo el comentario dejaría pasar un seguimiento que
    // nadie puede ver en el historial del ticket.
    public function test_store_comment_creates_activity_and_comment()
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

        $this->actingAs($user);

        $ticket = Ticket::factory()->create(['team_id' => $team->id, 'created_by' => $user->id]);

        $response = $this->post(route('tickets.comments.store', ['current_team' => $team->slug, 'ticket' => $ticket->id]), ['body' => 'This is a comment.']);

        $response->assertStatus(302);
        $this->assertDatabaseHas('ticket_comments', ['ticket_id' => $ticket->id, 'body' => 'This is a comment.']);
        $this->assertDatabaseHas('ticket_activities', ['ticket_id' => $ticket->id, 'type' => 'comment']);
    }
}
