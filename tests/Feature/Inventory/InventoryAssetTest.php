<?php

namespace Tests\Feature\Inventory;

use App\Enums\ComputerAssetStatus;
use App\Enums\ComputerAssetType;
use App\Enums\TeamRole;
use App\Models\ComputerAsset;
use App\Models\Employee;
use App\Models\Store;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * CRUD de equipos de cómputo, invariante de estado y filtros del listado.
 *
 * El equipo de cómputo es el registro central del eje: tiene una identidad
 * (marca, modelo, serie), una ubicación (sucursal) y un estado que describe
 * quién lo tiene. Ese estado no es un dato libre: `assigned` y "tiene
 * responsable" son la misma verdad, y el formulario no puede dejar que se
 * contradigan.
 *
 * Lo que este archivo fija:
 *
 *   1. **La invariante de estado y responsable.** Un equipo `assigned` exige
 *      responsable y cualquier otro estado lo prohíbe; el error se reporta
 *      siempre en `assigned_employee_id`, la clave que la UI puede señalar.
 *   2. **Las referencias cruzadas contra el equipo de la URL.** Un
 *      responsable o una sucursal de otro equipo se rechazan sin escribir
 *      nada, porque un inventario que apunta a un empleado ajeno rompe el
 *      aislamiento en la dirección contraria.
 *   3. **Que lo que se envía se escribe.** Incluidos los campos opcionales:
 *      "opcional" no significa "inmutable".
 *   4. **Que los filtros del listado estrechan.** Cada filtro —búsqueda,
 *      estado, tipo, sucursal y responsable— tiene que reducir el conjunto,
 *      no decorarlo.
 */
class InventoryAssetTest extends TestCase
{
    use RefreshDatabase;

    /**
     * El alta guarda exactamente lo que se envió, campos opcionales
     * incluidos. La fecha de compra se verifica sobre el modelo y no sobre la
     * fila cruda porque la columna es de tipo fecha: lo que la base guarda es
     * una fecha con hora, y el contrato útil es la fecha que lee la vista.
     */
    public function test_creating_an_asset_persists_every_field_sent(): void
    {
        [$user, $team] = $this->userAndTeam();
        $store = $this->createStore($team, 'Main store');
        $employee = Employee::factory()->create(['team_id' => $team->id]);

        $response = $this->actingAs($user)->post(route('inventory.store', ['current_team' => $team->slug]), [
            'type' => ComputerAssetType::Laptop->value,
            'status' => ComputerAssetStatus::Assigned->value,
            'store_id' => $store->id,
            'assigned_employee_id' => $employee->id,
            'brand' => 'Dell',
            'model' => 'Latitude 5450',
            'serial_number' => 'SN-0001',
            'purchased_at' => '2026-01-15',
            'notes' => 'Includes docking station',
        ]);

        $asset = ComputerAsset::sole();

        $response->assertRedirect(route('inventory.show', [
            'current_team' => $team->slug,
            'computerAsset' => $asset->id,
        ]))->assertSessionHas('success', 'Equipo registrado correctamente.');

        $this->assertDatabaseHas('computer_assets', [
            'id' => $asset->id,
            'team_id' => $team->id,
            'type' => ComputerAssetType::Laptop->value,
            'status' => ComputerAssetStatus::Assigned->value,
            'store_id' => $store->id,
            'assigned_employee_id' => $employee->id,
            'brand' => 'Dell',
            'model' => 'Latitude 5450',
            'serial_number' => 'SN-0001',
            'notes' => 'Includes docking station',
        ]);
        $this->assertSame('2026-01-15', $asset->fresh()->purchased_at->toDateString());
    }

    /**
     * Un equipo `assigned` sin responsable describe un inventario que no
     * existe: nadie tiene ese equipo y al mismo tiempo está asignado.
     *
     * El error tiene que caer en `assigned_employee_id` —y no en `status`—
     * porque es el campo que falta: el estado elegido por el usuario es
     * válido, lo que falta es con quién.
     */
    public function test_an_assigned_asset_requires_an_assignee(): void
    {
        [$user, $team] = $this->userAndTeam();
        $before = $this->assetsState();

        $this->actingAs($user)->postJson(route('inventory.store', ['current_team' => $team->slug]), [
            'type' => ComputerAssetType::Laptop->value,
            'status' => ComputerAssetStatus::Assigned->value,
        ])->assertUnprocessable()->assertJsonValidationErrors('assigned_employee_id');

        $this->assertSame($before, $this->assetsState());
    }

    /**
     * La otra mitad de la invariante: un equipo que no está asignado no puede
     * tener responsable. Si lo admitiera, el panel contaría como "asignado" un
     * equipo que en realidad está en la bodega.
     */
    public function test_an_asset_with_an_assignee_can_only_be_assigned(): void
    {
        [$user, $team] = $this->userAndTeam();
        $employee = Employee::factory()->create(['team_id' => $team->id]);
        $before = $this->assetsState();

        $this->actingAs($user)->postJson(route('inventory.store', ['current_team' => $team->slug]), [
            'type' => ComputerAssetType::Laptop->value,
            'status' => ComputerAssetStatus::Available->value,
            'assigned_employee_id' => $employee->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('assigned_employee_id');

        $this->assertSame($before, $this->assetsState());
    }

    /**
     * Un responsable de otro equipo es el caso más grave de esta validación:
     * el inventario del equipo de la URL quedaría apuntando a una persona que
     * ese equipo no inventarió. La fila tiene que quedar como estaba.
     */
    public function test_an_asset_cannot_be_assigned_to_an_employee_of_another_team(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();
        $foreignEmployee = Employee::factory()->create(['team_id' => $foreignTeam->id]);
        $before = $this->assetsState();

        $this->actingAs($user)->postJson(route('inventory.store', ['current_team' => $team->slug]), [
            'type' => ComputerAssetType::Laptop->value,
            'status' => ComputerAssetStatus::Assigned->value,
            'assigned_employee_id' => $foreignEmployee->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('assigned_employee_id');

        $this->assertSame($before, $this->assetsState());
    }

    /**
     * La misma regla para la sucursal: un equipo registrado en el inventario
     * del equipo de la URL no puede estar físicamente en una sucursal de otro
     * equipo, porque los conteos por sucursal dejarían de cuadrar.
     */
    public function test_an_asset_cannot_point_to_a_store_of_another_team(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();
        $foreignStore = $this->createStore($foreignTeam, 'Foreign store');
        $before = $this->assetsState();

        $this->actingAs($user)->postJson(route('inventory.store', ['current_team' => $team->slug]), [
            'type' => ComputerAssetType::Laptop->value,
            'status' => ComputerAssetStatus::Available->value,
            'store_id' => $foreignStore->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('store_id');

        $this->assertSame($before, $this->assetsState());
    }

    /**
     * La edición escribe lo que se envió, incluidos los campos opcionales que
     * cambian de valor. "Opcional" no significa "inmutable": sin esto no se
     * podría corregir una serie mal cargada ni una nota.
     */
    public function test_updating_an_asset_writes_the_values_sent(): void
    {
        [$user, $team] = $this->userAndTeam();
        $store = $this->createStore($team, 'Main store');
        $asset = ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'status' => ComputerAssetStatus::Available->value,
            'brand' => 'Old brand',
            'notes' => null,
        ]);

        $this->actingAs($user)->patch(route('inventory.update', [
            'current_team' => $team->slug,
            'computerAsset' => $asset->id,
        ]), [
            'type' => ComputerAssetType::Desktop->value,
            'status' => ComputerAssetStatus::Maintenance->value,
            'store_id' => $store->id,
            'brand' => 'Lenovo',
            'model' => 'ThinkPad X1',
            'serial_number' => 'SN-0002',
            'notes' => 'In repair',
        ])->assertRedirect()->assertSessionHas('success', 'Equipo actualizado.');

        $this->assertDatabaseHas('computer_assets', [
            'id' => $asset->id,
            'type' => ComputerAssetType::Desktop->value,
            'status' => ComputerAssetStatus::Maintenance->value,
            'store_id' => $store->id,
            'brand' => 'Lenovo',
            'model' => 'ThinkPad X1',
            'serial_number' => 'SN-0002',
            'notes' => 'In repair',
        ]);
    }

    /**
     * La invariante también se sostiene en la edición. Pasar un equipo a
     * `assigned` sin decir con quién es la misma contradicción que en el
     * alta, y el error vuelve a caer en el campo del responsable.
     */
    public function test_updating_an_asset_to_assigned_without_an_assignee_is_rejected(): void
    {
        [$user, $team] = $this->userAndTeam();
        $asset = ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'status' => ComputerAssetStatus::Available->value,
            'assigned_employee_id' => null,
        ]);
        $before = $this->assetsState();

        $this->actingAs($user)->patchJson(route('inventory.update', [
            'current_team' => $team->slug,
            'computerAsset' => $asset->id,
        ]), ['status' => ComputerAssetStatus::Assigned->value])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('assigned_employee_id');

        $this->assertSame($before, $this->assetsState());
    }

    /**
     * Sacar un equipo de `assigned` sin tocar el campo del responsable no se
     * rechaza: el estado manda y el equipo vuelve a la bodega, y el
     * responsable se libera solo.
     *
     * La diferencia con el caso anterior es el canal: acá el cliente no manda
     * el campo `assigned_employee_id`, así que no hay contradicción que
     * señalar; el sistema resuelve la incoherencia liberando al responsable.
     */
    public function test_changing_the_status_away_from_assigned_releases_the_assignee(): void
    {
        [$user, $team] = $this->userAndTeam();
        $employee = Employee::factory()->create(['team_id' => $team->id]);
        $asset = ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'status' => ComputerAssetStatus::Assigned->value,
            'assigned_employee_id' => $employee->id,
        ]);

        $this->actingAs($user)->patchJson(route('inventory.update', [
            'current_team' => $team->slug,
            'computerAsset' => $asset->id,
        ]), ['status' => ComputerAssetStatus::Available->value])
            ->assertRedirect()
            ->assertSessionHas('success', 'Equipo actualizado.');

        $this->assertDatabaseHas('computer_assets', [
            'id' => $asset->id,
            'status' => ComputerAssetStatus::Available->value,
            'assigned_employee_id' => null,
        ]);
    }

    /**
     * Ahora sí, la contradicción explícita: mandar un responsable junto con
     * un estado que no es `assigned`. El estado y el responsable dicen cosas
     * distintas y el error cae en el campo del responsable, sin escribir nada.
     */
    public function test_updating_an_asset_out_of_assigned_with_an_assignee_is_rejected(): void
    {
        [$user, $team] = $this->userAndTeam();
        $employee = Employee::factory()->create(['team_id' => $team->id]);
        $asset = ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'status' => ComputerAssetStatus::Assigned->value,
            'assigned_employee_id' => $employee->id,
        ]);
        $before = $this->assetsState();

        $this->actingAs($user)->patchJson(route('inventory.update', [
            'current_team' => $team->slug,
            'computerAsset' => $asset->id,
        ]), [
            'status' => ComputerAssetStatus::Available->value,
            'assigned_employee_id' => $employee->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('assigned_employee_id');

        $this->assertSame($before, $this->assetsState());
    }

    /**
     * La forma explícita de liberar un equipo: cambiar el estado y mandar el
     * responsable vacío. El `null` explícito es lo que distingue "soltar el
     * equipo" de "el campo no viene", y por eso el test lo manda como `null`
     * y no como cadena vacía.
     */
    public function test_sending_the_assignee_explicitly_as_null_also_releases_it(): void
    {
        [$user, $team] = $this->userAndTeam();
        $employee = Employee::factory()->create(['team_id' => $team->id]);
        $asset = ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'status' => ComputerAssetStatus::Assigned->value,
            'assigned_employee_id' => $employee->id,
        ]);

        $this->actingAs($user)->patchJson(route('inventory.update', [
            'current_team' => $team->slug,
            'computerAsset' => $asset->id,
        ]), [
            'status' => ComputerAssetStatus::Available->value,
            'assigned_employee_id' => null,
        ])->assertRedirect()->assertSessionHas('success', 'Equipo actualizado.');

        $this->assertDatabaseHas('computer_assets', [
            'id' => $asset->id,
            'status' => ComputerAssetStatus::Available->value,
            'assigned_employee_id' => null,
        ]);
    }

    /**
     * Los filtros del listado tienen que estrechar de verdad. Cada filtro
     * se prueba contra un inventario de tres equipos distintos y se espera un
     * único resultado: si un filtro no filtrara, el resultado serían tres y
     * el test caería.
     *
     * La búsqueda se prueba sobre los tres campos que la UI promete: marca,
     * modelo y número de serie.
     */
    public function test_the_asset_listing_can_be_filtered_by_search_status_type_store_and_employee(): void
    {
        [$user, $team] = $this->userAndTeam();
        $store = $this->createStore($team, 'Main store');
        $otherStore = $this->createStore($team, 'Second store');
        $employee = Employee::factory()->create(['team_id' => $team->id, 'name' => 'Assigned Employee']);

        $alpha = ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'type' => ComputerAssetType::Laptop->value,
            'status' => ComputerAssetStatus::Available->value,
            'brand' => 'Dell',
            'model' => 'Latitude 5450',
            'serial_number' => 'SN-ALPHA-001',
            'store_id' => $store->id,
            'assigned_employee_id' => null,
        ]);
        $beta = ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'type' => ComputerAssetType::Printer->value,
            'status' => ComputerAssetStatus::Assigned->value,
            'brand' => 'Lenovo',
            'model' => 'ThinkPad X1',
            'serial_number' => 'SN-BETA-002',
            'store_id' => $otherStore->id,
            'assigned_employee_id' => $employee->id,
        ]);
        $gamma = ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'type' => ComputerAssetType::Server->value,
            'status' => ComputerAssetStatus::Maintenance->value,
            'brand' => 'Asus',
            'model' => 'Zenbook 14',
            'serial_number' => 'SN-GAMMA-003',
            'store_id' => null,
            'assigned_employee_id' => null,
        ]);

        $filters = [
            ['search', 'Dell', $alpha->id],
            ['search', 'ThinkPad', $beta->id],
            ['search', 'SN-GAMMA', $gamma->id],
            ['search', 'ZZZ-NO-MATCH', null],
            ['status', ComputerAssetStatus::Assigned->value, $beta->id],
            ['type', ComputerAssetType::Printer->value, $beta->id],
            ['store_id', $store->id, $alpha->id],
            ['assigned_employee_id', $employee->id, $beta->id],
        ];

        $this->actingAs($user)
            ->get(route('inventory.index', ['current_team' => $team->slug]))
            ->assertInertia(fn (Assert $page) => $page->has('assets.data', 3));

        foreach ($filters as [$filter, $value, $expectedId]) {
            $response = $this->actingAs($user)->get(route('inventory.index', [
                'current_team' => $team->slug,
                $filter => $value,
            ]));

            $response->assertOk()->assertInertia(function (Assert $page) use ($filter, $value, $expectedId) {
                // El prop `filters` devuelve la query string tal cual llegó, así
                // que un id numérico vuelve como texto: se compara contra la
                // forma string, que es la que la UI consume.
                $page->where('filters.'.$filter, (string) $value);

                if ($expectedId === null) {
                    $page->has('assets.data', 0);

                    return;
                }

                $page->has('assets.data', 1)->where('assets.data.0.id', $expectedId);
            });
        }
    }

    /**
     * El detalle de un equipo es la página que el usuario abre para saber en
     * qué estado está y quién lo tiene. El prop `assignee` viene en `null`
     * cuando el equipo está en la bodega, y las opciones de sucursal y
     * empleado son las del equipo de la URL.
     */
    public function test_the_asset_detail_shows_the_asset_its_assignee_and_the_team_options(): void
    {
        [$user, $team] = $this->userAndTeam();
        $store = $this->createStore($team, 'Main store');
        $employee = Employee::factory()->create(['team_id' => $team->id, 'name' => 'Assigned Employee']);
        $asset = ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'status' => ComputerAssetStatus::Assigned->value,
            'assigned_employee_id' => $employee->id,
            'store_id' => $store->id,
            'serial_number' => 'SN-0003',
            'purchased_at' => '2026-02-01',
        ]);

        $this->actingAs($user)
            ->get(route('inventory.show', ['current_team' => $team->slug, 'computerAsset' => $asset->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/show')
                ->where('asset.id', $asset->id)
                ->where('asset.serial_number', 'SN-0003')
                ->where('asset.status', ComputerAssetStatus::Assigned->value)
                ->where('asset.type', ComputerAssetType::Laptop->value)
                ->where('asset.purchased_at', '2026-02-01')
                ->where('asset.store.id', $store->id)
                ->where('assignee.id', $employee->id)
                ->where('assignee.name', 'Assigned Employee')
                ->has('stores', 1)
                ->has('employees', 1));
    }

    /**
     * Borrar un equipo quita ese equipo y nada más: los demás equipos del
     * mismo team siguen en el inventario, con su responsable intacto.
     */
    public function test_deleting_an_asset_removes_only_that_asset(): void
    {
        [$user, $team] = $this->userAndTeam();
        $employee = Employee::factory()->create(['team_id' => $team->id]);
        $asset = ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'status' => ComputerAssetStatus::Assigned->value,
            'assigned_employee_id' => $employee->id,
        ]);
        $kept = ComputerAsset::factory()->create(['team_id' => $team->id]);

        $this->actingAs($user)
            ->delete(route('inventory.destroy', ['current_team' => $team->slug, 'computerAsset' => $asset->id]))
            ->assertRedirect(route('inventory.index', ['current_team' => $team->slug]))
            ->assertSessionHas('success', 'Equipo eliminado correctamente.');

        $this->assertDatabaseMissing('computer_assets', ['id' => $asset->id]);
        $this->assertDatabaseHas('computer_assets', ['id' => $kept->id]);
        $this->assertDatabaseHas('employees', ['id' => $employee->id]);
    }

    /**
     * Foto del estado de la tabla de equipos. Comparar la foto antes y después
     * de un rechazo cubre "no se escribió nada" de una sola vez, incluso si
     * se escribiera una columna que el test no miró.
     */
    private function assetsState(): string
    {
        return DB::table('computer_assets')->orderBy('id')->get()->toJson();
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

    private function createStore(Team $team, string $name): Store
    {
        return $team->stores()->create([
            'store_code' => fake()->unique()->bothify('S####'),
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
