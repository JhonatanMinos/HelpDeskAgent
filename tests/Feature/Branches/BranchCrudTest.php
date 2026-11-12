<?php

namespace Tests\Feature\Branches;

use App\Enums\TeamRole;
use App\Models\Device;
use App\Models\PingLog;
use App\Models\Store;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * CRUD de sucursales: alta, edición, validación, listado y detalle.
 *
 * La sucursal es la unidad física de operación de un equipo: tiene una
 * identidad (código y nombre), una red (dirección base y coordenadas) y una
 * pertenencia (el equipo de la URL). Este archivo fija el contrato completo
 * del módulo:
 *
 *   1. **Que las siete rutas del recurso respondan.** El recurso declara siete
 *      rutas y el controlador implementaba dos: las otras cinco contestaban
 *      500 con una `BadMethodCallException`. Este archivo abre las cinco.
 *   2. **Que el equipo salga siempre de la URL.** El formulario nunca envía un
 *      `team_id`, y si lo envía la sucursal sigue siendo del equipo de la
 *      ruta: la pertenencia no es un dato que el cliente pueda elegir.
 *   3. **Que la validación coincida con el esquema.** El código es único sobre
 *      la tabla entera, no sobre el equipo, y la empresa solo admite los
 *      segmentos que el esquema declara.
 *   4. **Que la edición toque solo lo que se envió.** Un campo que el
 *      formulario no manda conserva su valor: la edición no es un reemplazo
 *      completo de la fila.
 *   5. **Que el listado y el detalle no pierdan sus props.** El módulo gana
 *      formularios, pero el tablero, la paginación y la topología siguen
 *      siendo los de antes.
 *
 * Cada rechazo se mide con una foto del estado de la tabla de sucursales
 * tomada antes y después: comparar dos fotos cubre "no se escribió nada" de
 * una sola vez, incluso en una columna que el test no miró.
 */
class BranchCrudTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Las cinco rutas que el recurso declara y que el controlador no
     * implementaba.
     *
     * El defecto que originó este trabajo era una `BadMethodCallException`:
     * la ruta existía, el método no. Por eso la aserción no busca un código
     * concreto de éxito sino la ausencia del 500 implícito: cada ruta
     * responde con su propio código —200 para los formularios, redirección
     * para las mutaciones— y ninguna responde con un error de servidor.
     */
    public function test_the_five_registered_routes_answer_instead_of_raising_a_bad_method_call(): void
    {
        [$user, $team] = $this->userAndTeam();
        $branch = $this->createStore($team, 'Main store');

        $this->actingAs($user)
            ->get(route('branches.create', ['current_team' => $team->slug]))
            ->assertOk();

        $this->actingAs($user)
            ->post(route('branches.store', ['current_team' => $team->slug]), $this->validPayload())
            ->assertRedirect();

        $this->actingAs($user)
            ->get(route('branches.edit', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertOk();

        $this->actingAs($user)
            ->patch(route('branches.update', ['current_team' => $team->slug, 'branch' => $branch->id]), [
                'name' => 'Renamed store',
            ])
            ->assertRedirect();

        $this->actingAs($user)
            ->delete(route('branches.destroy', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertRedirect();
    }

    /**
     * El formulario de alta recibe el mismo contrato que el de edición: las
     * mismas claves, todas vacías.
     *
     * La forma del contrato es lo que se fija, no el contenido: una clave de
     * más o de menos haría que el formulario tuviera dos formas de trabajar
     * según la página. Las opciones de empresa se comparan enteras porque el
     * selector las usa como número y no como texto.
     */
    public function test_the_create_form_renders_an_empty_branch_and_the_company_options(): void
    {
        [$user, $team] = $this->userAndTeam();

        $this->actingAs($user)
            ->get(route('branches.create', ['current_team' => $team->slug]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('branches/create')
                ->has('branch')
                ->where('branch.id', null)
                ->where('branch.store_code', null)
                ->where('branch.name', null)
                ->where('branch.company', null)
                ->where('branch.base_ip', null)
                ->where('branch.address', null)
                ->where('branch.neighborhood', null)
                ->where('branch.city', null)
                ->where('branch.postal_code', null)
                ->where('branch.state', null)
                ->where('branch.lat', null)
                ->where('branch.lng', null)
                ->where('companies', [
                    ['value' => 16, 'label' => '16'],
                    ['value' => 24, 'label' => '24'],
                ]));
    }

    /**
     * El formulario de edición entrega la sucursal que se está editando.
     *
     * La empresa se compara como número: el backend la normaliza a entero
     * porque el selector del formulario trabaja con valores numéricos, y una
     * cadena '16' obligaría al frontend a convertir en cada render.
     */
    public function test_the_edit_form_renders_the_branch_being_edited(): void
    {
        [$user, $team] = $this->userAndTeam();
        $branch = $this->createStore($team, 'Main store');

        $this->actingAs($user)
            ->get(route('branches.edit', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('branches/edit')
                ->has('branch')
                ->where('branch.id', $branch->id)
                ->where('branch.store_code', $branch->store_code)
                ->where('branch.name', 'Main store')
                ->where('branch.company', 16)
                ->where('branch.base_ip', '192.168.1.100')
                ->where('branch.address', '1 Main Street')
                ->where('branch.neighborhood', 'Center')
                ->where('branch.city', 'Example City')
                ->where('branch.postal_code', '12345')
                ->where('branch.state', 'Example State')
                ->where('companies', [
                    ['value' => 16, 'label' => '16'],
                    ['value' => 24, 'label' => '24'],
                ]));
    }

    /**
     * El alta guarda todo lo que se envió y deja la sucursal en el equipo de
     * la URL.
     *
     * La redirección al detalle —y no al listado— importa: el usuario acaba
     * viendo lo que acaba de crear, con la topología de la sucursal nueva.
     */
    public function test_creating_a_branch_stores_it_on_the_team_of_the_route(): void
    {
        [$user, $team] = $this->userAndTeam();

        $response = $this->actingAs($user)->post(
            route('branches.store', ['current_team' => $team->slug]),
            $this->validPayload()
        );

        $branch = Store::sole();

        $response->assertRedirect(route('branches.show', [
            'current_team' => $team->slug,
            'branch' => $branch->id,
        ]))->assertSessionHas('success', 'Sucursal registrada correctamente.');

        $this->assertDatabaseHas('stores', [
            'id' => $branch->id,
            'team_id' => $team->id,
            'store_code' => 'T0001',
            'name' => 'Central store',
            'company' => '16',
            'base_ip' => '192.168.1.100',
            'address' => '1 Main Street',
            'neighborhood' => 'Center',
            'city' => 'Example City',
            'postal_code' => '12345',
            'state' => 'Example State',
        ]);

        // La columna de empresa es un enum del esquema: en la base es texto,
        // así que la aserción se hace sobre la forma que realmente guarda.
        $this->assertSame('16', (string) $branch->fresh()->company);
    }

    /**
     * El equipo no es un dato del formulario: sale de la URL.
     *
     * Por eso se manda un `team_id` ajeno a propósito. La sucursal tiene que
     * quedar en el equipo de la ruta de todos modos, y no en el que el
     * cliente pidió: una sucursal de otro equipo rompería el aislamiento en
     * la dirección contraria, desde el alta.
     */
    public function test_the_create_request_never_accepts_a_team_id_from_the_client(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();

        $this->actingAs($user)->post(route('branches.store', ['current_team' => $team->slug]), [
            ...$this->validPayload(),
            'team_id' => $foreignTeam->id,
        ])->assertRedirect();

        $this->assertDatabaseHas('stores', [
            'team_id' => $team->id,
            'store_code' => 'T0001',
        ]);
        $this->assertDatabaseMissing('stores', [
            'team_id' => $foreignTeam->id,
            'store_code' => 'T0001',
        ]);
    }

    /**
     * La conectividad tampoco es un dato del formulario: la decide la
     * aplicación.
     *
     * El estado y la última comprobación se mandan a propósito para probar
     * que no se escriben. Si llegaran a la fila, la sucursal podría
     * aparecer en línea sin que nadie la haya comprobado nunca.
     */
    public function test_the_create_request_never_accepts_the_connectivity_status(): void
    {
        [$user, $team] = $this->userAndTeam();

        $this->actingAs($user)->post(route('branches.store', ['current_team' => $team->slug]), [
            ...$this->validPayload(),
            'status' => 'online',
            'last_seen_at' => now()->toDateTimeString(),
        ])->assertRedirect();

        $branch = Store::sole();

        $this->assertDatabaseHas('stores', [
            'id' => $branch->id,
            'status' => 'unknown',
            'last_seen_at' => null,
        ]);
    }

    /**
     * Los cuatro campos obligatorios son obligatorios de verdad.
     *
     * Cada campo se prueba por separado, quitándolo del payload: un único
     * request con todos los campos faltando solo probaría que "algo" falta.
     * La foto del estado comprueba que ninguno de los cuatro rechazos dejó
     * una fila a medias.
     */
    public function test_the_required_fields_are_required(): void
    {
        [$user, $team] = $this->userAndTeam();
        $before = $this->storesState();

        foreach (['store_code', 'name', 'company', 'base_ip'] as $field) {
            $payload = $this->validPayload();
            unset($payload[$field]);

            $this->actingAs($user)
                ->postJson(route('branches.store', ['current_team' => $team->slug]), $payload)
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }

        $this->assertSame($before, $this->storesState());
    }

    /**
     * La IP base tiene que ser una IPv4 y no puede apuntar a la red interna del
     * servidor que corre la app.
     *
     * De la IP base se derivan las cinco IPs de los dispositivos de la
     * sucursal, y esas IPs son el destino de los diagnósticos de red —un
     * `ping` y una conexión al puerto de impresión—. Como el formulario de
     * alta y el de edición la hacen escribible, hace falta una garantía de
     * que no puede apuntar a loopback, a la dirección de enlace local —que
     * incluye el endpoint de metadatos de los proveedores de nube— ni a la
     * dirección no asignada.
     *
     * Una red privada sí es legítima: es donde vive una sucursal.
     */
    public function test_the_base_ip_must_be_an_ipv4_address_outside_the_server_internal_network(): void
    {
        [$user, $team] = $this->userAndTeam();
        $before = $this->storesState();

        $rejected = [
            'not-an-ip',
            '192.168.1',
            '192.168.1.100.5',
            '127.0.0.1',
            '127.10.20.30',
            '169.254.169.254',
            '0.0.0.0',
        ];

        foreach ($rejected as $baseIp) {
            $this->actingAs($user)
                ->postJson(route('branches.store', ['current_team' => $team->slug]), [
                    ...$this->validPayload(),
                    'base_ip' => $baseIp,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('base_ip');
        }

        // Una red privada es el caso normal de una sucursal y tiene que pasar.
        $this->actingAs($user)
            ->postJson(route('branches.store', ['current_team' => $team->slug]), [
                ...$this->validPayload(),
                'base_ip' => '10.20.30.100',
            ])->assertRedirect();

        $this->assertNotSame($before, $this->storesState());
    }

    /**
     * La empresa solo admite los segmentos que el esquema declara.
     *
     * Se prueban los dos valores válidos y dos inválidos. Los válidos no
     * producen error de validación —aunque la fila se escriba— y los inválidos
     * no producen fila: el enum de la base rechazaría un valor ajeno con una
     * violación de esquema, y lo que se quiere es un error de validación.
     */
    public function test_only_the_company_segments_of_the_schema_are_accepted(): void
    {
        [$user, $team] = $this->userAndTeam();

        foreach ([16, 24] as $company) {
            $this->actingAs($user)->postJson(
                route('branches.store', ['current_team' => $team->slug]),
                $this->validPayload(['store_code' => 'T'.(string) $company, 'company' => $company])
            )->assertRedirect();
        }

        $this->assertSame(2, Store::count());

        $before = $this->storesState();

        foreach ([8, 42] as $company) {
            $this->actingAs($user)->postJson(
                route('branches.store', ['current_team' => $team->slug]),
                $this->validPayload(['company' => $company])
            )->assertUnprocessable()->assertJsonValidationErrors('company');
        }

        $this->assertSame($before, $this->storesState());
    }

    /**
     * El código de sucursal es único sobre la tabla entera, no sobre el
     * equipo.
     *
     * La base lo declara así, y la validación tiene que decirlo igual: si la
     * regla fuera por equipo, dos equipos podrían usar el mismo código y el
     * segundo alta terminaría en una violación de índice en vez de un error de
     * validación. El caso interesante es exactamente ese: dos equipos
     * distintos intentando el mismo código.
     */
    public function test_the_store_code_is_unique_across_the_whole_table(): void
    {
        [$user, $team] = $this->userAndTeam();
        $otherTeam = Team::factory()->create();
        $this->createStore($otherTeam, 'Foreign store', 'T0001');
        $before = $this->storesState();

        $this->actingAs($user)->postJson(
            route('branches.store', ['current_team' => $team->slug]),
            $this->validPayload(['store_code' => 'T0001'])
        )->assertUnprocessable()->assertJsonValidationErrors('store_code');

        $this->assertSame($before, $this->storesState());
    }

    /**
     * Editar una sucursal no obliga a cambiarle el código.
     *
     * La unicidad ignora el registro que se está editando: sin esa excepción,
     * el formulario de edición rechazaría siempre el código que ya tiene la
     * sucursal y no se podría corregir nada sin inventar un código nuevo.
     */
    public function test_updating_a_branch_keeps_its_own_store_code(): void
    {
        [$user, $team] = $this->userAndTeam();
        $branch = $this->createStore($team, 'Main store', 'T0001');

        $this->actingAs($user)->patch(
            route('branches.update', ['current_team' => $team->slug, 'branch' => $branch->id]),
            ['store_code' => 'T0001', 'name' => 'Renamed store']
        )->assertRedirect()->assertSessionHas('success', 'Sucursal actualizada correctamente.');

        $this->assertDatabaseHas('stores', [
            'id' => $branch->id,
            'store_code' => 'T0001',
            'name' => 'Renamed store',
        ]);
    }

    /**
     * La edición escribe los campos que se enviaron.
     *
     * Las coordenadas se comparan con tolerancia porque la columna es
     * decimal: la base guarda la escala completa del esquema y una
     * comparación exacta de cadena fallaría por el relleno de ceros, no por
     * un valor distinto.
     */
    public function test_updating_a_branch_writes_the_fields_that_were_sent(): void
    {
        [$user, $team] = $this->userAndTeam();
        $branch = $this->createStore($team, 'Main store', 'T0001');

        $this->actingAs($user)->patch(
            route('branches.update', ['current_team' => $team->slug, 'branch' => $branch->id]),
            [
                'store_code' => 'T0002',
                'name' => 'Renamed store',
                'company' => 24,
                'base_ip' => '192.168.9.100',
                'address' => '9 Other Street',
                'neighborhood' => 'South',
                'city' => 'Other City',
                'postal_code' => '54321',
                'state' => 'Other State',
                'lat' => 19.4326,
                'lng' => -99.1332,
            ]
        )->assertRedirect()->assertSessionHas('success', 'Sucursal actualizada correctamente.');

        $this->assertDatabaseHas('stores', [
            'id' => $branch->id,
            'team_id' => $team->id,
            'store_code' => 'T0002',
            'name' => 'Renamed store',
            'base_ip' => '192.168.9.100',
            'address' => '9 Other Street',
            'neighborhood' => 'South',
            'city' => 'Other City',
            'postal_code' => '54321',
            'state' => 'Other State',
        ]);

        $fresh = $branch->fresh();

        $this->assertSame('24', (string) $fresh->company);
        $this->assertEqualsWithDelta(19.4326, (float) $fresh->lat, 0.0001);
        $this->assertEqualsWithDelta(-99.1332, (float) $fresh->lng, 0.0001);
    }

    /**
     * Un campo que el payload no manda conserva su valor anterior.
     *
     * Esta es la diferencia entre una edición y un reemplazo completo de la
     * fila: el formulario de la aplicación manda todos los campos, pero
     * cualquier cliente que mande una parte tiene que encontrar el resto
     * intacto. La dirección es el campo testigo porque es el que el usuario
     * no está tocando en ese request.
     */
    public function test_updating_a_branch_keeps_the_fields_the_payload_omits(): void
    {
        [$user, $team] = $this->userAndTeam();
        $branch = $this->createStore($team, 'Main store', 'T0001');

        $this->actingAs($user)->patch(
            route('branches.update', ['current_team' => $team->slug, 'branch' => $branch->id]),
            ['name' => 'Renamed store']
        )->assertRedirect();

        $this->assertDatabaseHas('stores', [
            'id' => $branch->id,
            'name' => 'Renamed store',
            // Todo lo que no se mandó sigue como estaba.
            'store_code' => 'T0001',
            'base_ip' => '192.168.1.100',
            'address' => '1 Main Street',
            'neighborhood' => 'Center',
            'city' => 'Example City',
            'postal_code' => '12345',
            'state' => 'Example State',
        ]);
    }

    /**
     * El listado conserva su tablero y su paginación.
     *
     * El módulo gana formularios, pero el listado sigue siendo el mismo:
     * las estadísticas del equipo y la página de sucursales. La aserción
     * incluye el total de la paginación, porque un listado que devolviera la
     * página sin su total dejaría la UI sin poder dibujar el paginador.
     */
    public function test_the_branch_listing_keeps_its_dashboard_and_its_paginated_stores(): void
    {
        [$user, $team] = $this->userAndTeam();
        $branch = $this->createStore($team, 'Main store');
        $this->createStore(Team::factory()->create(), 'Foreign store');

        $this->actingAs($user)
            ->get(route('branches.index', ['current_team' => $team->slug]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('branches/stores')
                ->where('dashboard.total', 1)
                ->where('dashboard.online', 0)
                ->has('stores.data', 1)
                ->where('stores.data.0.id', $branch->id)
                ->where('stores.total', 1)
                ->where('stores.current_page', 1)
                ->where('stores.per_page', 8));
    }

    /**
     * El detalle conserva su topología.
     *
     * El detalle de una sucursal es la pantalla que dice cómo está cableada:
     * las direcciones derivadas de la red base, los dispositivos registrados
     * y las últimas comprobaciones de conectividad. Los tres props tienen que
     * seguir llegando: el formulario de edición no puede replacear la vista
     * que el usuario consulta para diagnosticar.
     */
    public function test_the_branch_detail_keeps_its_topology_data(): void
    {
        [$user, $team] = $this->userAndTeam();
        $branch = $this->createStore($team, 'Main store');
        Device::create([
            'store_id' => $branch->id,
            'name' => 'Servidor Local',
            'type_conection' => 'Red',
        ]);
        PingLog::create([
            'pingable_type' => Store::class,
            'pingable_id' => $branch->id,
            'ip' => '192.168.1.100',
            'device_label' => 'Servidor Local',
            'is_online' => true,
            'latency_ms' => 12,
            'checked_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('branches.show', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('branches/show')
                ->where('store.id', $branch->id)
                ->where('store.name', 'Main store')
                ->has('deviceIps', 5)
                ->where('deviceIps.servidor', '192.168.1.100')
                ->has('printers', 1)
                ->where('printers.0.name', 'Servidor Local')
                ->has('recentPings', 1)
                ->where('recentPings.0.device_label', 'Servidor Local'));
    }

    /**
     * Foto del estado de la tabla de sucursales. La tabla se lee sin el
     * ámbito de borrado lógico, así que la foto incluye también las filas
     * que ya no se listan: "no se escribió nada" tiene que cubrirlas.
     */
    private function storesState(): string
    {
        return DB::table('stores')->orderBy('id')->get()->toJson();
    }

    /**
     * @return array{User, Team}
     */
    private function userAndTeam(): array
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
        $user->switchTeam($team);

        return [$user, $team];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'store_code' => 'T0001',
            'name' => 'Central store',
            'company' => 16,
            'base_ip' => '192.168.1.100',
            'address' => '1 Main Street',
            'neighborhood' => 'Center',
            'city' => 'Example City',
            'postal_code' => '12345',
            'state' => 'Example State',
            'lat' => 19.4326,
            'lng' => -99.1332,
        ], $overrides);
    }

    private function createStore(Team $team, string $name, ?string $storeCode = null): Store
    {
        return $team->stores()->create([
            'store_code' => $storeCode ?? fake()->unique()->bothify('S####'),
            'name' => $name,
            'company' => 16,
            'base_ip' => '192.168.1.100',
            'address' => '1 Main Street',
            'neighborhood' => 'Center',
            'city' => 'Example City',
            'postal_code' => '12345',
            'state' => 'Example State',
        ]);
    }
}
