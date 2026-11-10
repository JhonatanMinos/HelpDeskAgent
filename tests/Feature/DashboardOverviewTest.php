<?php

use App\Enums\TeamRole;
use App\Models\Store;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Contrato del resumen del dashboard.
 *
 * Estos tests fijan los números que el dashboard muestra: conteo de sucursales
 * por estado, conteo de tickets, la lista de "requieren atención" y la actividad
 * reciente. Las consultas son cortas, pero la salida debe seguir acotada al team,
 * limitada y determinista, que es lo que protege cada test de abajo.
 *
 * Se leen como preparar / actuar / verificar: las factories y los registros
 * explícitos arman el mundo, un request HTTP es la acción, y los props de
 * Inertia son el resultado.
 */

// Helper de factory: una sucursal con forma válida que solo cambia por estado.
// Tenerlo acá evita repetir once campos en cada test.
function dashboardStore(Team $team, string $status): Store
{
    return Store::create([
        'team_id' => $team->id, 'store_code' => fake()->unique()->numerify('S#####'),
        'name' => 'Branch '.$status, 'company' => 'Example', 'base_ip' => '192.168.1.100',
        'status' => $status, 'address' => 'Main street', 'neighborhood' => 'Center',
        'city' => 'Example City', 'state' => 'Example State', 'postal_code' => '12345',
        'last_seen_at' => $status === 'unknown' ? null : now()->subMinutes(5),
    ]);
}

// El camino feliz, más las dos formas típicas en que un dashboard miente:
// datos de otro team filtrándose, y conteos que vienen de estado viejo en
// memoria. La sucursal borrada prueba que los conteos se recalculan desde la base.
test('dashboard summarizes only the route team and preserves invitations', function () {
    $user = User::factory()->create();
    $foreignTeam = $user->currentTeam;
    $team = Team::factory()->create();
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
    dashboardStore($team, 'online');
    $offline = dashboardStore($team, 'offline');
    $unknown = dashboardStore($team, 'unknown');
    dashboardStore($team, 'offline')->delete();
    dashboardStore($foreignTeam, 'offline');

    foreach (['abierto', 'en_proceso', 'esperando_cliente', 'resuelto', 'cerrado'] as $status) {
        $ticket = Ticket::create([
            'team_id' => $team->id, 'created_by' => $user->id,
            'title' => 'Local '.$status, 'status' => $status,
        ]);
    }
    TicketActivity::create(['ticket_id' => $ticket->id, 'user_id' => $user->id, 'type' => 'created']);
    $foreignTicket = Ticket::create([
        'team_id' => $foreignTeam->id, 'created_by' => $user->id, 'title' => 'Foreign secret',
    ]);
    TicketActivity::create(['ticket_id' => $foreignTicket->id, 'user_id' => $user->id, 'type' => 'created']);

    $this->actingAs($user)->get(route('dashboard', ['current_team' => $team->slug]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('dashboard')->has('pendingInvitations')
        ->where('overview.branches', ['total' => 3, 'online' => 1, 'offline' => 1, 'unknown' => 1])
        ->has('overview.attention', 2)
        ->where('overview.attention.0.id', $offline->id)
        ->where('overview.attention.0.lastCheckedAt', $offline->last_seen_at->toISOString())
        ->where('overview.attention.1.id', $unknown->id)
        ->where('overview.attention.1.lastCheckedAt', null)
        ->where('overview.tickets', ['abierto' => 1, 'en_proceso' => 1, 'esperando_cliente' => 1, 'resuelto' => 1, 'cerrado' => 1])
        ->has('overview.activity', 1)
        ->where('overview.activity.0.ticketTitle', 'Local cerrado'));
});

// Sin datos debe renderizar ceros explícitos y listas vacías, nunca null: la UI
// hace branching sobre estos valores y un null rompería o mostraría "undefined".
test('dashboard returns honest zero and empty states', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('dashboard', ['current_team' => $user->currentTeam->slug]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('overview.branches', ['total' => 0, 'online' => 0, 'offline' => 0, 'unknown' => 0])
        ->where('overview.tickets', ['abierto' => 0, 'en_proceso' => 0, 'esperando_cliente' => 0, 'resuelto' => 0, 'cerrado' => 0])
        ->has('overview.attention', 0)->has('overview.activity', 0));
});

// La vista muestra una lista limitada, así que esto fija el límite (6) y el
// orden: la actividad más nueva primero, y solo las seis filas más recientes.
test('dashboard bounds attention and activity lists with deterministic ordering', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $stores = collect(range(1, 8))->map(fn () => dashboardStore($team, 'offline'));
    $ticket = Ticket::create(['team_id' => $team->id, 'created_by' => $user->id, 'title' => 'Local ticket']);
    $events = collect(range(1, 8))->map(fn () => TicketActivity::create([
        'ticket_id' => $ticket->id, 'user_id' => $user->id, 'type' => 'created',
    ]));

    $this->actingAs($user)->get(route('dashboard', ['current_team' => $team->slug]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('overview.branches.total', 8)->has('overview.attention', 6)
        ->where('overview.attention.0.id', $stores->first()->id)
        ->has('overview.activity', 6)->where('overview.activity.0.id', $events->last()->id));
});

// El orden es parte del contrato, no una casualidad: offline antes que unknown,
// luego la comprobación más vieja primero, y el id como desempate. El array
// esperado se arma desde los mismos modelos, así que fallaría si cambia el orden.
// Se verifican timestamps ISO completos (no solo "algún string") porque la UI los
// formatea del lado del cliente en UTC.
test('dashboard attention prioritizes status then check time and id with complete fields', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $unknown = dashboardStore($team, 'unknown');
    $later = dashboardStore($team, 'offline');
    $later->update(['last_seen_at' => '2025-01-02 12:00:00']);
    $first = dashboardStore($team, 'offline');
    $first->update(['last_seen_at' => '2025-01-01 12:00:00']);
    $tied = dashboardStore($team, 'offline');
    $tied->update(['last_seen_at' => '2025-01-01 12:00:00']);
    dashboardStore($team, 'online');

    $expected = collect([$first, $tied, $later, $unknown])->map(fn (Store $store) => [
        'id' => $store->id, 'code' => $store->store_code, 'name' => $store->name,
        'city' => $store->city, 'state' => $store->state, 'status' => $store->status,
        'lastCheckedAt' => $store->last_seen_at?->toISOString(),
    ])->all();

    $this->actingAs($user)->get(route('dashboard', ['current_team' => $team->slug]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('overview.branches', ['total' => 5, 'online' => 1, 'offline' => 3, 'unknown' => 1])
        ->where('overview.attention', $expected));
});

// Los tickets con borrado suave y la actividad de otros teams deben excluirse
// *antes* de aplicar el límite; filtrar después mostraría menos de seis filas.
test('dashboard activity excludes deleted and foreign tickets before ordering and limiting', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $ticket = Ticket::create(['team_id' => $team->id, 'created_by' => $user->id, 'title' => 'Visible ticket']);
    $events = collect(range(1, 7))->map(function (int $index) use ($ticket, $user) {
        $event = TicketActivity::create(['ticket_id' => $ticket->id, 'user_id' => $user->id, 'type' => 'created']);
        $event->forceFill(['created_at' => $index === 1 ? '2025-01-02 12:00:00' : '2025-01-01 12:00:00'])->save();

        return $event;
    });
    $deleted = Ticket::create(['team_id' => $team->id, 'created_by' => $user->id, 'title' => 'Deleted ticket']);
    TicketActivity::create(['ticket_id' => $deleted->id, 'user_id' => $user->id, 'type' => 'created']);
    $deleted->delete();
    $foreign = Ticket::create(['team_id' => Team::factory()->create()->id, 'created_by' => $user->id, 'title' => 'Foreign ticket']);
    TicketActivity::create(['ticket_id' => $foreign->id, 'user_id' => $user->id, 'type' => 'created']);

    $expected = collect([$events[0], $events[6], $events[5], $events[4], $events[3], $events[2]])
        ->map(fn (TicketActivity $event) => [
            'id' => $event->id, 'ticketId' => $ticket->id, 'ticketTitle' => $ticket->title,
            'type' => $event->type, 'createdAt' => $event->created_at?->toISOString(),
        ])->all();

    $this->actingAs($user)->get(route('dashboard', ['current_team' => $team->slug]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('overview.tickets', ['abierto' => 1, 'en_proceso' => 0, 'esperando_cliente' => 0, 'resuelto' => 0, 'cerrado' => 0])
        ->where('overview.activity', $expected));
});

// Las respuestas de autorización se verifican a propósito: 403 para un team al
// que el usuario no pertenece, y 403 para un slug que no existe. Ninguna es 404,
// porque la ruta resuelve el team antes de tocar datos de cualquier tenant.
test('dashboard still denies access to another teams overview', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $this->actingAs($user)->get(route('dashboard', ['current_team' => $team->slug]))->assertForbidden();
});

test('dashboard preserves forbidden response for a missing team', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('dashboard', ['current_team' => 'missing-team']))->assertForbidden();
});
