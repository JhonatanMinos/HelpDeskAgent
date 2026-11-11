<?php

namespace Tests\Feature\Inventory;

use App\Enums\TeamRole;
use App\Models\ComputerAsset;
use App\Models\EmailAccount;
use App\Models\Employee;
use App\Models\Store;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Aislamiento entre tenants del eje de inventario.
 *
 * El equipo es parte de la identidad del recurso, no un filtro opcional: un
 * registro de inventario pertenece a un equipo y a ninguno más. Por eso el
 * rechazo tiene una forma única, y este archivo la fija para los tres
 * recursos del eje:
 *
 *   1. un 404 —nunca un 403— cuando el id pertenece a otro equipo, para que
 *      la respuesta no confirme que el registro existe;
 *   2. cero efectos secundarios: ninguna fila escrita, ninguna referencia
 *      tocada, ningún otro equipo alterado;
 *   3. el mismo endpoint sigue funcionando para el equipo dueño del
 *      registro, porque una ruta "asegurada" rompiéndola tampoco es una
 *      respuesta válida.
 *
 * El punto 3 importa tanto como el 1: es la única forma de distinguir "esta
 * ruta rechaza lo ajeno" de "esta ruta no funciona".
 */
class InventoryIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Matriz de lectura y escritura sobre un equipo de cómputo ajeno.
     *
     * Cada request se mide con una foto completa del estado de la base antes
     * y después: comparar el hash detects cualquier escritura, incluso una
     * que el test no anticipó. Es más fuerte que listar fila por fila.
     */
    public function test_cross_team_asset_requests_are_not_found_and_write_nothing(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();
        $foreignAsset = ComputerAsset::factory()->create([
            'team_id' => $foreignTeam->id,
            'serial_number' => 'SN-FOREIGN-001',
        ]);
        $this->actingAs($user);

        $requests = [
            ['GET', route('inventory.show', ['current_team' => $team->slug, 'computerAsset' => $foreignAsset->id])],
            ['PATCH', route('inventory.update', ['current_team' => $team->slug, 'computerAsset' => $foreignAsset->id])],
            ['DELETE', route('inventory.destroy', ['current_team' => $team->slug, 'computerAsset' => $foreignAsset->id])],
        ];

        foreach ($requests as [$method, $uri]) {
            $before = $this->databaseStateHash();
            $this->call($method, $uri, ['brand' => 'Hijacked'])->assertNotFound();
            $this->assertSame($before, $this->databaseStateHash());
        }

        $this->assertDatabaseHas('computer_assets', [
            'id' => $foreignAsset->id,
            'team_id' => $foreignTeam->id,
            'brand' => $foreignAsset->brand,
        ]);
    }

    /**
     * El mismo criterio para los empleados del inventario. No hay vista
     * individual de un empleado: sus superficies de lectura son el listado de
     * opciones y el contador del panel, y las dos se comprueban aparte.
     */
    public function test_cross_team_employee_requests_are_not_found_and_write_nothing(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();
        $foreignEmployee = Employee::factory()->create([
            'team_id' => $foreignTeam->id,
            'name' => 'Foreign Employee',
        ]);
        $this->actingAs($user);

        $requests = [
            ['PATCH', route('inventory.employees.update', ['current_team' => $team->slug, 'employee' => $foreignEmployee->id])],
            ['DELETE', route('inventory.employees.destroy', ['current_team' => $team->slug, 'employee' => $foreignEmployee->id])],
        ];

        foreach ($requests as [$method, $uri]) {
            $before = $this->databaseStateHash();
            $this->call($method, $uri, ['name' => 'Hijacked'])->assertNotFound();
            $this->assertSame($before, $this->databaseStateHash());
        }

        $this->assertDatabaseHas('employees', [
            'id' => $foreignEmployee->id,
            'team_id' => $foreignTeam->id,
            'name' => 'Foreign Employee',
        ]);
    }

    /**
     * Y el mismo criterio para las cuentas de correo corporativo.
     */
    public function test_cross_team_email_account_requests_are_not_found_and_write_nothing(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();
        $foreignAccount = EmailAccount::factory()->create([
            'team_id' => $foreignTeam->id,
            'address' => 'foreign@example.com',
        ]);
        $this->actingAs($user);

        $requests = [
            ['PATCH', route('inventory.email-accounts.update', ['current_team' => $team->slug, 'emailAccount' => $foreignAccount->id])],
            ['DELETE', route('inventory.email-accounts.destroy', ['current_team' => $team->slug, 'emailAccount' => $foreignAccount->id])],
        ];

        foreach ($requests as [$method, $uri]) {
            $before = $this->databaseStateHash();
            $this->call($method, $uri, ['address' => 'hijacked@example.com'])->assertNotFound();
            $this->assertSame($before, $this->databaseStateHash());
        }

        $this->assertDatabaseHas('email_accounts', [
            'id' => $foreignAccount->id,
            'team_id' => $foreignTeam->id,
            'address' => 'foreign@example.com',
        ]);
    }

    /**
     * El aislamiento se aplica ANTES de validar, y la diferencia es visible
     * en el código de respuesta: 422 significaría "revisa tus datos", o sea
     * que el servidor confirmó que el recurso existe.
     *
     * Por eso el payload va vacío a propósito. Si la respuesta fuera 422, el
     * fallo vendría de la validación y no del aislamiento; que sea 404 con un
     * payload vacío demuestra que el aislamiento ocurre primero.
     */
    public function test_cross_team_updates_are_rejected_before_validation(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();
        $foreignAsset = ComputerAsset::factory()->create(['team_id' => $foreignTeam->id]);
        $foreignEmployee = Employee::factory()->create(['team_id' => $foreignTeam->id]);
        $foreignAccount = EmailAccount::factory()->create(['team_id' => $foreignTeam->id]);

        $this->actingAs($user)->patchJson(
            route('inventory.update', ['current_team' => $team->slug, 'computerAsset' => $foreignAsset->id]),
            [],
        )->assertNotFound();

        $this->actingAs($user)->patchJson(
            route('inventory.employees.update', ['current_team' => $team->slug, 'employee' => $foreignEmployee->id]),
            [],
        )->assertNotFound();

        $this->actingAs($user)->patchJson(
            route('inventory.email-accounts.update', ['current_team' => $team->slug, 'emailAccount' => $foreignAccount->id]),
            [],
        )->assertNotFound();
    }

    /**
     * La gemela positiva del aislamiento: los registros del propio equipo se
     * leen y se editan con normalidad. Sin este test, una ruta que siempre
     * devolviera 404 pasaría la matriz de aislamiento.
     */
    public function test_inventory_records_of_the_current_team_remain_reachable_and_editable(): void
    {
        [$user, $team] = $this->userAndTeam();
        $store = $this->createStore($team, 'Local store');
        $employee = Employee::factory()->create(['team_id' => $team->id, 'name' => 'Local Employee']);
        $asset = ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'status' => 'assigned',
            'assigned_employee_id' => $employee->id,
            'store_id' => $store->id,
        ]);
        $account = EmailAccount::factory()->create([
            'team_id' => $team->id,
            'employee_id' => $employee->id,
        ]);

        $this->actingAs($user)
            ->get(route('inventory.show', ['current_team' => $team->slug, 'computerAsset' => $asset->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/show')
                ->where('asset.id', $asset->id)
                ->where('assignee.id', $employee->id));

        $this->actingAs($user)->patch(
            route('inventory.update', ['current_team' => $team->slug, 'computerAsset' => $asset->id]),
            ['brand' => 'Local Brand'],
        )->assertRedirect();

        $this->actingAs($user)->patch(
            route('inventory.employees.update', ['current_team' => $team->slug, 'employee' => $employee->id]),
            ['job_title' => 'Analyst'],
        )->assertRedirect();

        $this->actingAs($user)->patch(
            route('inventory.email-accounts.update', ['current_team' => $team->slug, 'emailAccount' => $account->id]),
            ['notes' => 'Local note'],
        )->assertRedirect();

        $this->assertDatabaseHas('computer_assets', ['id' => $asset->id, 'brand' => 'Local Brand']);
        $this->assertDatabaseHas('employees', ['id' => $employee->id, 'job_title' => 'Analyst']);
        $this->assertDatabaseHas('email_accounts', ['id' => $account->id, 'notes' => 'Local note']);
    }

    /**
     * Las superficies de lectura también están acotadas. Un empleado o una
     * cuenta de correo de otro equipo no puede aparecer en las opciones del
     * panel ni sumar a sus contadores: si lo hicieran, el aislamiento de
     * escritura no alcanzaría para ocultar el inventario ajeno.
     */
    public function test_read_surfaces_do_not_expose_records_of_another_team(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();

        Employee::factory()->create(['team_id' => $foreignTeam->id, 'name' => 'Foreign Employee']);
        EmailAccount::factory()->create(['team_id' => $foreignTeam->id, 'address' => 'foreign@example.com']);
        ComputerAsset::factory()->create(['team_id' => $foreignTeam->id, 'status' => 'available']);

        $this->actingAs($user)
            ->get(route('inventory.index', ['current_team' => $team->slug]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/index')
                ->has('employees', 0)
                ->has('assets.data', 0)
                ->where('dashboard.assets', ['total' => 0, 'available' => 0, 'assigned' => 0])
                ->where('dashboard.employees', ['total' => 0])
                ->where('dashboard.emailAccounts', ['total' => 0]));
    }

    /**
     * Foto del estado completo de la base: todas las tablas, con sus filas
     * serializadas. Comparar dos fotos detecta cualquier cambio, incluso uno
     * que el test no anticipó.
     */
    private function databaseStateHash(): string
    {
        $state = [];

        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name") as $table) {
            $state[$table->name] = DB::table($table->name)->get()->toArray();
        }

        return hash('sha256', serialize($state));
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
