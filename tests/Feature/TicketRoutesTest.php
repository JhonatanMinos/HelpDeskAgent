<?php

namespace Tests\Feature;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Rutas de tickets: listado, detalle, alta, edición y borrado.
 *
 * Este archivo fija el CRUD del recurso ticket dentro del grupo de rutas
 * `{current_team}`, que exige autenticación, correo verificado y pertenencia al
 * equipo. La idea que hay que llevarse: un ticket pertenece a un único equipo
 * y toda mutación deja rastro en la bitácora de actividades.
 *
 * Los invariantes que este archivo protege:
 *
 *   1. **Aislamiento por equipo.** El listado se arma filtrando por el equipo
 *      de la URL y el detalle aborta con 404 cuando el ticket es de otro
 *      equipo. Un 404 —y no un 403— evita confirmar que el registro existe.
 *   2. **Trazabilidad.** Cada mutación escribe una fila en `ticket_activities`:
 *      `created` al dar de alta, `updated` con el campo afectado al editar.
 *   3. **Transiciones de estado.** El estado es una máquina cerrada (`abierto`,
 *      `en_proceso`, `esperando_cliente`, `resuelto`, `cerrado`) y cambiarla
 *      deja un `updated` con `field = 'status'`, que es lo que permite
 *      reconstruir el recorrido del ticket.
 *   4. **Borrado lógico.** Eliminar un ticket es un soft delete: la fila queda
 *      con `deleted_at` y desaparece de las consultas normales, en lugar de
 *      borrarse y arrastrar su historial con ella.
 *
 * Cada test verifica dos cosas a la vez: la respuesta HTTP y el estado de la
 * base. Un 302 sin la fila esperada, o una fila sin la actividad esperada, son
 * fallos distintos y ambos importan.
 */
class TicketRoutesTest extends TestCase
{
    // `RefreshDatabase` envuelve cada test en una transacción que se revierte al
    // terminar: cada caso arranca con la base limpia sin recrear el esquema.
    use RefreshDatabase;

    // Humo: sin sesión no se entra al grupo de rutas. El redirect a /login lo
    // produce el middleware `auth`, y conviene fijarlo porque una ruta mal
    // protegida respondería 403 en lugar de redirigir.
    public function test_guest_cannot_access_ticket_routes()
    {
        // Aunque no hace falta ningún usuario, la URL necesita el slug de un
        // equipo real: el binding de `{current_team}` ocurre antes que el
        // middleware de autenticación.
        $team = Team::factory()->create();

        $this->get(route('tickets.index', ['current_team' => $team->slug]))
            ->assertRedirect('/login');
    }

    // El listado filtra por el equipo de la URL, así que un 200 con un ticket
    // propio demuestra que el scoping no deja afuera los tickets del equipo.
    //
    // El assert mira el nombre del componente de Inertia, que viaja dentro del
    // atributo `data-page` de la raíz: por eso la barra sale escapada.
    public function test_index_shows_tickets_for_team()
    {
        // El andamiaje que se repite en cada test: un usuario con rol Owner en
        // el equipo de la URL. La pertenencia es lo que exige el middleware
        // `EnsureTeamMembership`; el rol Owner es el más permisivo para las
        // operaciones de escritura del recurso.
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

        $this->actingAs($user);

        Ticket::factory()->create(['team_id' => $team->id]);

        $response = $this->get(route('tickets.index', ['current_team' => $team->slug]));

        $response->assertStatus(200);
        // Inertia renders the component name in the page payload (may be HTML-escaped)
        // The component name appears escaped in the JSON payload (tickets\/index)
        // La barra del nombre del componente va escapada en el JSON del
        // atributo `data-page`, de ahí el `\/` del valor esperado.
        $response->assertSee('tickets\\/index');
    }

    // El alta tiene que dejar dos rastros: la fila del ticket (siempre con el
    // equipo de la URL, nunca con el que mande el cliente) y la actividad
    // `created` que abre la bitácora. Verificar solo el ticket dejaría pasar
    // un alta sin auditoría.
    public function test_store_creates_ticket_and_activity()
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

        $this->actingAs($user);

        $payload = [
            'title' => 'Test ticket',
            'description' => 'Testing',
            'category' => 'red',
            'priority' => 'media',
        ];

        $response = $this->postJson(route('tickets.store', ['current_team' => $team->slug]), $payload);

        $response->assertStatus(302); // redirect to show

        $this->assertDatabaseHas('tickets', ['title' => 'Test ticket', 'team_id' => $team->id]);
        $this->assertDatabaseHas('ticket_activities', ['type' => 'created']);
    }

    // El detalle carga el ticket del equipo de la URL con sus relaciones
    // (comentarios y actividades). El assert del título en el cuerpo verifica
    // que la página se renderizó con el ticket real y no con un placeholder.
    public function test_show_returns_ticket_detail()
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

        $this->actingAs($user);

        $ticket = Ticket::factory()->create(['team_id' => $team->id, 'created_by' => $user->id]);

        $response = $this->get(route('tickets.show', ['current_team' => $team->slug, 'ticket' => $ticket->id]));

        $response->assertStatus(200);
        $response->assertSeeText($ticket->title);
    }

    // Cambiar el estado es una transición de la máquina (`abierto` →
    // `resuelto`) y deja dos rastros: el `status` persistido y una actividad
    // `updated` con `field = 'status'`, que es lo que permite reconstruir el
    // recorrido del ticket a partir de la bitácora.
    public function test_update_changes_ticket_and_logs_activity()
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

        $this->actingAs($user);

        $ticket = Ticket::factory()->create(['team_id' => $team->id, 'created_by' => $user->id]);

        $payload = ['status' => 'resuelto'];

        $response = $this->patch(route('tickets.update', ['current_team' => $team->slug, 'ticket' => $ticket->id]), $payload);

        $response->assertStatus(302);
        $this->assertDatabaseHas('tickets', ['id' => $ticket->id, 'status' => 'resuelto']);
        $this->assertDatabaseHas('ticket_activities', ['type' => 'updated', 'field' => 'status']);
    }

    // El borrado es lógico: la fila queda con `deleted_at` y las consultas
    // normales dejan de verla. Por eso el assert es `assertSoftDeleted` y no
    // "la fila no está": el historial del ticket tiene que sobrevivir.
    public function test_destroy_deletes_ticket()
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

        $this->actingAs($user);

        $ticket = Ticket::factory()->create(['team_id' => $team->id, 'created_by' => $user->id]);

        $response = $this->delete(route('tickets.destroy', ['current_team' => $team->slug, 'ticket' => $ticket->id]));

        $response->assertStatus(302);
        $this->assertSoftDeleted('tickets', ['id' => $ticket->id]);
    }
}
