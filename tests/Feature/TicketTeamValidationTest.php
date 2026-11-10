<?php

use App\Enums\TeamRole;
use App\Http\Requests\Tickets\StoreTicketRequest;
use App\Http\Requests\Tickets\UpdateTicketRequest;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;

/**
 * Validación de tickets acotada al equipo de la URL.
 *
 * Las reglas de alta y de edición salen de `TicketRules::forTeam($team, $update)`,
 * y casi todas las relaciones del ticket (sucursal, proyecto y responsable)
 * tienen que pertenecer al mismo equipo. Este archivo verifica tres capas:
 *
 *   1. **Semántica de las reglas.** Qué campos son obligatorios, cuáles admiten
 *      `null` y qué cambia entre alta y edición: la edición agrega `status` y
 *      vuelve opcionales los campos requeridos con el modificador `sometimes`.
 *   2. **Fallo cerrado.** Si la ruta no entrega un modelo `Team` válido, las
 *      reglas ni siquiera se calculan y la solicitud aborta con 404. Calcularlas
 *      sin equipo quitaría el filtro por `team_id` y dejaría pasar referencias
 *      de otro equipo.
 *   3. **Rechazo sin escrituras.** Una solicitud rechazada tiene que dejar la
 *      base exactamente como estaba.
 *
 * La técnica que da fuerza al punto 3 es la foto del estado completo de la base
 * (`ticketValidationDatabaseState()`): en lugar de enumerar las columnas que el
 * test espera, detecta cualquier cambio, incluso uno que el test no anticipó.
 */

// Foto del estado de TODAS las tablas, serializada y hasheada. Comparar el hash
// antes y después del request demuestra que no se escribió nada, sin tener que
// listar las columnas afectadas en cada aserción.
function ticketValidationDatabaseState(): string
{
    $state = [];

    foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name") as $table) {
        $state[$table->name] = DB::table($table->name)->get()->toArray();
    }

    return hash('sha256', serialize($state));
}

// El dataset corre el mismo test dos veces: una con la solicitud de alta y
// otra con la de edición, así las diferencias entre ambas quedan explícitas en
// lugar de repartidas en dos archivos.
//
// Lo que se fija es la forma de las reglas —claves y modificadores— y no los
// mensajes: `sometimes` es lo que permite editar un campo sin reenviar el resto
// del formulario, y `nullable` es lo que deja limpiar una relación del ticket.
test('ticket request rules preserve create and update validation semantics', function (string $requestClass, bool $update) {
    $team = new Team;
    $team->id = 42;
    $request = new $requestClass;
    // La solicitud se construye a mano, sin pasar por el router, y se le
    // inyecta una ruta falsa que devuelve el equipo. Sin ese `current_team`
    // las reglas abortarían con 404 en vez de devolverse.
    $request->setRouteResolver(fn () => new class($team)
    {
        public function __construct(private Team $team) {}

        public function parameter($name): ?Team
        {
            return $name === 'current_team' ? $this->team : null;
        }
    });

    $rules = $request->rules();
    // Las claves esperadas se arman a mano según el dataset: `status` solo
    // existe en la edición, y el orden importa porque el assert compara el
    // array completo de claves, no solo que estén todas presentes.
    $keys = ['title', 'description', 'category', 'priority'];
    if ($update) {
        $keys[] = 'status';
    }
    $keys = [...$keys, 'store_id', 'project_id', 'assigned_to', 'due_date'];

    expect($request->authorize())->toBeTrue()
        ->and(array_keys($rules))->toBe($keys)
        ->and($rules['title'])->toBe($update ? ['sometimes', 'required', 'string', 'max:255'] : ['required', 'string', 'max:255'])
        ->and($rules['description'])->toBe(['nullable', 'string'])
        ->and($rules['due_date'])->toBe(['nullable', 'date']);

    // Tres payloads que resumen la semántica de los campos: vacío (faltan los
    // obligatorios), inválido (valores fuera del dominio permitido) y con nulls
    // en los campos opcionales, que no deben producir error.
    $empty = Validator::make([], $rules);
    expect(array_keys($empty->errors()->messages()))->toBe($update ? [] : ['title', 'category', 'priority']);

    $invalid = Validator::make(['title' => null, 'category' => 'invalid', 'priority' => 'invalid', 'status' => 'invalid'], $rules);
    expect(array_keys($invalid->errors()->messages()))->toBe($update ? ['title', 'category', 'priority', 'status'] : ['title', 'category', 'priority']);

    $nullable = Validator::make(['description' => null, 'store_id' => null, 'project_id' => null, 'assigned_to' => null, 'due_date' => null], $rules);
    expect(array_keys($nullable->errors()->messages()))->toBe($update ? [] : ['title', 'category', 'priority']);
})->with(['create' => [StoreTicketRequest::class, false], 'update' => [UpdateTicketRequest::class, true]]);

// El dataset cruza dos dimensiones: la operación (alta o edición) y si el
// responsable pertenece al equipo de la URL. El caso negativo espera 422 en
// `assigned_to` con la base intacta; el positivo espera el redirect, la
// asignación persistida y la actividad que corresponde a cada operación.
test('ticket assignments stay inside the current team', function (string $operation, bool $sameTeam) {
    $team = Team::factory()->create();
    $actor = User::factory()->create();
    $assignee = User::factory()->create();
    $team->members()->attach($actor, ['role' => TeamRole::Owner->value]);
    // `switchTeam` fija el equipo activo del usuario: sin él, el middleware no
    // resuelve el slug de la URL y la solicitud se rechaza antes de llegar al
    // controlador.
    $actor->switchTeam($team);
    $assigneeTeam = $sameTeam ? $team : Team::factory()->create();
    $assigneeTeam->members()->attach($assignee, ['role' => TeamRole::Member->value]);
    $ticket = Ticket::factory()->create(['team_id' => $team->id, 'created_by' => $actor->id]);
    $payload = ['title' => 'Scoped assignment', 'category' => 'red', 'priority' => 'media', 'assigned_to' => $assignee->id];
    $before = ticketValidationDatabaseState();

    $this->actingAs($actor);
    $response = $operation === 'store'
        ? $this->postJson(route('tickets.store', ['current_team' => $team->slug]), $payload)
        : $this->patchJson(route('tickets.update', ['current_team' => $team->slug, 'ticket' => $ticket->id]), $payload);

    if (! $sameTeam) {
        $response->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
        expect(ticketValidationDatabaseState())->toBe($before);

        return;
    }

    $response->assertRedirect();
    $saved = $operation === 'store' ? Ticket::where('title', 'Scoped assignment')->sole() : $ticket->fresh();
    expect($saved->assigned_to)->toBe($assignee->id)
        ->and($saved->team_id)->toBe($team->id);
    $this->assertDatabaseHas('ticket_activities', [
        'ticket_id' => $saved->id,
        'type' => $operation === 'store' ? 'created' : 'updated',
    ]);
})->with(['create' => 'store', 'update' => 'update'])->with(['same team' => true, 'foreign team' => false]);

// La ruta sintética de abajo NO declara el tipo `Team` en el closure, así que
// el binding implícito no ocurre y `current_team` llega como texto (o nulo).
// Cuando eso pasa, la solicitud tiene que abortar con 404 en vez de validar
// sin equipo: es el mecanismo de fallo cerrado de `StoreTicketRequest` y
// `UpdateTicketRequest`.
test('ticket validation fails closed without a bound team model', function (string $requestClass, ?string $teamParameter) {
    $before = ticketValidationDatabaseState();
    // La ruta se registra en caliente, fuera del grupo `{current_team}`, para
    // poder mandar un equipo que no se resuelve a modelo: el caso "missing" ni
    // siquiera manda el segmento y el caso "unbound slug" manda uno inexistente.
    Route::post('/__ticket-validation/{current_team?}', function () use ($requestClass) {
        app($requestClass)->validated();

        return response()->noContent();
    });

    // El abort ocurre al calcular las reglas, o sea antes de que el
    // controlador escriba nada. La comparación del hash de la base lo
    // comprueba: si la validación fallara "abierto", la fila se crearía.
    $this->postJson('/__ticket-validation'.($teamParameter === null ? '' : '/'.$teamParameter), [
        'title' => 'Unbound team', 'category' => 'red', 'priority' => 'media',
    ])->assertNotFound();
    expect(ticketValidationDatabaseState())->toBe($before);
})->with(['create' => [StoreTicketRequest::class], 'update' => [UpdateTicketRequest::class]])->with(['missing' => null, 'unbound slug' => 'unbound-team']);

// Recorre el camino completo contra las rutas reales: alta, edición, limpieza
// de relaciones y referencias cruzadas. Cada bloque es una capa distinta del
// contrato, y todos terminan comparando la foto de la base para que un
// rechazo no pueda dejar escrituras colgadas.
test('public bound ticket routes preserve relation validation and persistence', function () {
    $team = Team::factory()->create();
    $foreignTeam = Team::factory()->create();
    $actor = User::factory()->create();
    $member = User::factory()->create();
    $outsider = User::factory()->create();
    $team->members()->attach($actor, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $foreignTeam->members()->attach($outsider, ['role' => TeamRole::Member->value]);
    $actor->switchTeam($team);
    $makeStore = fn ($owner, $code) => $owner->stores()->create(['store_code' => $code, 'name' => $code, 'company' => 16, 'base_ip' => '192.168.1.100', 'address' => '1 Main Street', 'neighborhood' => 'Center', 'city' => 'City', 'postal_code' => '12345', 'state' => 'State']);
    // La pareja local/ajena (sucursal, proyecto y persona) es la que permite
    // probar que una referencia cruzada se rechaza: todo lo que se valida
    // después existe de verdad, solo que en el equipo equivocado.
    $store = $makeStore($team, 'LOCAL');
    $foreignStore = $makeStore($foreignTeam, 'FOREIGN');
    $project = $team->projects()->create(['created_by' => $actor->id, 'name' => 'Local project']);
    $foreignProject = $foreignTeam->projects()->create(['created_by' => $outsider->id, 'name' => 'Foreign project']);
    $base = ['title' => 'Bound route ticket', 'category' => 'red', 'priority' => 'media', 'assigned_to' => $member->id, 'store_id' => $store->id, 'project_id' => $project->id];
    $storeUrl = route('tickets.store', ['current_team' => $team->slug]);
    $this->actingAs($actor);
    // Alta válida: responsable, sucursal y proyecto se persisten tal como
    // llegaron, y cada uno tiene que seguir apuntando a su propia fila.
    $response = $this->postJson($storeUrl, $base);
    $response->assertRedirect();
    $ticket = Ticket::where('title', 'Bound route ticket')->sole();
    $this->assertSame($member->id, $ticket->assigned_to);
    $this->assertSame($store->id, $ticket->store_id);
    $this->assertSame($project->id, $ticket->project_id);
    $updateUrl = route('tickets.update', ['current_team' => $team->slug, 'ticket' => $ticket->id]);
    // Editar el responsable admite quitarlo (`null`) y volver a ponerlo: la
    // relación es opcional de verdad, no solo "no se informa".
    foreach ([null, $member->id] as $assignee) {
        $response = $this->patchJson($updateUrl, ['assigned_to' => $assignee]);
        $response->assertRedirect();
        $this->assertSame($assignee, $ticket->fresh()->assigned_to);
    }
    // Y la alta también acepta un responsable vacío, con la misma semántica.
    $response = $this->postJson($storeUrl, [...$base, 'title' => 'Nullable assignee', 'assigned_to' => null]);
    $response->assertRedirect();
    $this->assertNull(Ticket::where('title', 'Nullable assignee')->sole()->assigned_to);
    // Nullable relation clearing is existing behavior, not a new stricter policy.
    // Limpiar la sucursal o el proyecto está permitido, y el test lo fija para
    // que endurecer la validación después sea una decisión consciente y no una
    // regresión silenciosa del comportamiento anterior.
    $response = $this->patchJson($updateUrl, ['store_id' => null, 'project_id' => null]);
    $response->assertRedirect();
    $this->assertNull($ticket->fresh()->store_id);
    $this->assertNull($ticket->fresh()->project_id);
    // Y como volver a informarlas también tiene que funcionar, el vínculo es
    // reversible en cualquier dirección.
    $response = $this->patchJson($updateUrl, $base);
    $response->assertRedirect();
    $this->assertSame($store->id, $ticket->fresh()->store_id);
    $this->assertSame($project->id, $ticket->fresh()->project_id);
    // Referencias de otro equipo: cada campo se prueba contra la ruta de alta
    // y contra la de edición, y en los dos casos se espera 422 en ese campo
    // concreto con la base intacta. El 422 —y no el 404— es lo correcto acá:
    // la fila referenciada existe, simplemente no pertenece al equipo.
    foreach (['store_id' => $foreignStore->id, 'project_id' => $foreignProject->id, 'assigned_to' => $outsider->id] as $field => $value) {
        foreach (['create', 'update'] as $operation) {
            $before = ticketValidationDatabaseState();
            $payload = [...$base, $field => $value];
            $response = $operation === 'create' ? $this->postJson($storeUrl, $payload) : $this->patchJson($updateUrl, $payload);
            $response->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->assertSame($before, ticketValidationDatabaseState());
        }
    }
    // `forgetGuards()` descarta el guard que dejó `actingAs`, así que la
    // siguiente petición se vuelve a evaluar como anónima: ese es el 401 del
    // middleware `auth`, que corta antes que cualquier regla de negocio.
    $this->app['auth']->forgetGuards();
    foreach (['create', 'update'] as $operation) {
        $before = ticketValidationDatabaseState();
        $response = $operation === 'create' ? $this->postJson($storeUrl, $base) : $this->patchJson($updateUrl, $base);
        $response->assertUnauthorized();
        $this->assertSame($before, ticketValidationDatabaseState());
    }
    // El outsider está autenticado pero no pertenece al equipo de la URL, así
    // que el middleware `EnsureTeamMembership` corta con 403. Un 403 y no un
    // 401: el servidor sabe quién es, lo que no sabe es si tiene permiso.
    $this->actingAs($outsider);
    foreach (['create', 'update'] as $operation) {
        $before = ticketValidationDatabaseState();
        $response = $operation === 'create' ? $this->postJson($storeUrl, $base) : $this->patchJson($updateUrl, $base);
        $response->assertForbidden();
        $this->assertSame($before, ticketValidationDatabaseState());
    }
});
