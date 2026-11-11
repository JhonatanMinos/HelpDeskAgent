<?php

namespace Tests\Feature\Inventory;

use App\Enums\ComputerAssetStatus;
use App\Enums\ComputerAssetType;
use App\Enums\EmailAccountType;
use App\Enums\TeamRole;
use App\Models\ComputerAsset;
use App\Models\EmailAccount;
use App\Models\Employee;
use App\Models\Store;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Contrato del panel de inventario.
 *
 * El panel responde una sola pregunta —"¿qué tiene este equipo y a quién se lo
 * entregó?"— y por eso sus contadores son la primera superficie por donde se
 * puede filtrar el inventario de otro equipo. Un contador sin acotar al
 * equipo de la URL no es un dato incompleto: es una fuga de información entre
 * tenants.
 *
 * Lo que este archivo fija:
 *
 *   1. cada contador del panel refleja únicamente al equipo de la URL, y los
 *      registros del otro equipo no suman ni restan nada;
 *   2. un equipo sin inventario devuelve ceros explícitos y listas vacías,
 *      nunca `null`, porque la UI hace branching sobre esos valores;
 *   3. las opciones que alimentan los filtros —sucursales y empleados— salen
 *      del mismo equipo que el listado, porque son la entrada de los filtros
 *      por sucursal y por responsable.
 */
class InventoryDashboardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * El equipo de la URL es el único que cuenta. Se arman dos inventarios
     * completos —uno local y otro ajeno— y se comparan los contadores contra
     * los del equipo local, de modo que un contador global se detectaría como
     * una suma de los dos.
     *
     * Los números esperados se escriben como arrays completos y no como
     * asertos sueltos: así el test falla también si el panel inventa una
     * clave nueva o deja de informar alguna.
     */
    public function test_dashboard_counters_only_include_the_current_team_inventory(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();

        $employee = Employee::factory()->create(['team_id' => $team->id, 'name' => 'Local Employee']);
        $foreignEmployee = Employee::factory()->create(['team_id' => $foreignTeam->id, 'name' => 'Foreign Employee']);

        $this->assetFor($team, ['status' => ComputerAssetStatus::Available]);
        $this->assetFor($team, ['status' => ComputerAssetStatus::Available]);
        $this->assetFor($team, [
            'status' => ComputerAssetStatus::Assigned,
            'assigned_employee_id' => $employee->id,
        ]);
        $this->assetFor($team, ['status' => ComputerAssetStatus::Maintenance]);

        $this->assetFor($foreignTeam, ['status' => ComputerAssetStatus::Available]);
        $this->assetFor($foreignTeam, ['status' => ComputerAssetStatus::Assigned]);
        $this->assetFor($foreignTeam, ['status' => ComputerAssetStatus::Assigned]);

        EmailAccount::factory()->create(['team_id' => $team->id, 'employee_id' => $employee->id]);
        EmailAccount::factory()->create(['team_id' => $team->id, 'employee_id' => null, 'type' => EmailAccountType::Shared]);
        EmailAccount::factory()->create(['team_id' => $team->id, 'employee_id' => $employee->id]);
        EmailAccount::factory()->create(['team_id' => $foreignTeam->id, 'employee_id' => $foreignEmployee->id]);
        EmailAccount::factory()->create(['team_id' => $foreignTeam->id, 'employee_id' => null, 'type' => EmailAccountType::Shared]);

        $this->actingAs($user)
            ->get(route('inventory.index', ['current_team' => $team->slug]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/index')
                ->where('dashboard.assets', ['total' => 4, 'available' => 2, 'assigned' => 1])
                ->where('dashboard.employees', ['total' => 1])
                ->where('dashboard.emailAccounts', ['total' => 3]));
    }

    /**
     * El equipo vacío no puede devolver `null` en los contadores: la vista
     * los interpola y los compara contra cero. Un `null` se vería como
     * "undefined" en la UI, así que el contrato exige ceros explícitos.
     */
    public function test_dashboard_reports_explicit_zeroes_when_the_team_has_no_inventory(): void
    {
        [$user, $team] = $this->userAndTeam();

        $this->actingAs($user)
            ->get(route('inventory.index', ['current_team' => $team->slug]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/index')
                ->where('dashboard.assets', ['total' => 0, 'available' => 0, 'assigned' => 0])
                ->where('dashboard.employees', ['total' => 0])
                ->where('dashboard.emailAccounts', ['total' => 0])
                ->has('assets.data', 0)
                ->has('stores', 0)
                ->has('employees', 0));
    }

    /**
     * El listado paginado es la otra mitad del panel: si mostrara un equipo
     * ajeno, el contador y la tabla se contradirían entre sí. El equipo ajeno
     * tiene más equipos que el local para que un listado sin acotar se note
     * en el número de filas, no solo en el id.
     */
    public function test_inventory_listing_only_shows_the_assets_of_the_current_team(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();

        $local = $this->assetFor($team, ['serial_number' => 'SN-LOCAL-001']);
        $this->assetFor($foreignTeam, ['serial_number' => 'SN-FOREIGN-001']);
        $this->assetFor($foreignTeam, ['serial_number' => 'SN-FOREIGN-002']);

        $this->actingAs($user)
            ->get(route('inventory.index', ['current_team' => $team->slug]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/index')
                ->has('assets.data', 1)
                ->where('assets.data.0.id', $local->id)
                ->where('assets.data.0.serial_number', 'SN-LOCAL-001'));
    }

    /**
     * Las listas que alimentan los desplegables de los filtros vienen del
     * mismo equipo que el listado. Si una lista trajera empleados de otro
     * equipo, el filtro por responsable sería una puerta de entrada a datos
     * ajenos aunque el listado esté acotado.
     */
    public function test_inventory_options_only_include_the_stores_and_employees_of_the_current_team(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();

        $store = $this->createStore($team, 'Local store');
        $this->createStore($foreignTeam, 'Foreign store');
        $employee = Employee::factory()->create(['team_id' => $team->id, 'name' => 'Local Employee']);
        Employee::factory()->create(['team_id' => $foreignTeam->id, 'name' => 'Foreign Employee']);

        $this->actingAs($user)
            ->get(route('inventory.index', ['current_team' => $team->slug]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/index')
                ->has('stores', 1)
                ->where('stores.0.id', $store->id)
                ->has('employees', 1)
                ->where('employees.0.id', $employee->id)
                ->where('employees.0.name', 'Local Employee'));
    }

    /**
     * El filtro de búsqueda también es input del usuario, así que la misma
     * regla de acotamiento que protege el listado tiene que proteger la
     * búsqueda: un término que solo coincide en el inventario ajeno devuelve
     * una lista vacía, no los registros del otro equipo.
     */
    public function test_inventory_search_does_not_leak_matches_from_another_team(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();

        $this->assetFor($team, ['serial_number' => 'SN-LOCAL-001', 'brand' => 'Dell']);
        $this->assetFor($foreignTeam, ['serial_number' => 'SN-SECRET-777', 'brand' => 'ForeignBrand']);

        $this->actingAs($user)
            ->get(route('inventory.index', ['current_team' => $team->slug, 'search' => 'SECRET']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/index')
                ->has('assets.data', 0));
    }

    /**
     * Helper de arranque: un usuario con rol Owner en el equipo de la URL.
     *
     * `switchTeam` importa porque el middleware `EnsureTeamMembership` cambia
     * el equipo activo del usuario cuando el de la URL es distinto; sin este
     * cambio previo, cada request escribiría en la tabla de usuarios y las
     * comparaciones de estado de base darían falsos positivos.
     *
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
     * Equipo de cómputo del inventario. Los valores por defecto de la factory
     * son aleatorios, así que cada test que cuenta sobre el panel necesita
     * un estado conocido.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function assetFor(Team $team, array $attributes = []): ComputerAsset
    {
        return ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'type' => ComputerAssetType::Laptop,
            'status' => ComputerAssetStatus::Available,
            ...$attributes,
        ]);
    }

    /**
     * Sucursal mínima y válida: la tabla exige los datos de ubicación, así
     * que el helper los completa para que cada test no los repita.
     */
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
