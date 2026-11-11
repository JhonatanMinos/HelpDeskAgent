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
use Tests\TestCase;

/**
 * CRUD de empleados del inventario e integridad de referencias.
 *
 * El empleado es la persona a la que se le entrega un equipo y a la que se le
 * asignan cuentas de correo. Es una entidad propia, no una cuenta de la app:
 * la mayoría de las personas inventariadas nunca usan el helpdesk, así que el
 * vínculo con una cuenta es opcional y único.
 *
 * Lo que este archivo fija:
 *
 *   1. **Que lo que se envía se escribe**, con el vínculo a una cuenta de la
 *      app resuelto contra el equipo de la URL.
 *   2. **Que el borrado no arrastra el historial.** Un empleado borrado deja
 *      sus equipos y sus cuentas de correo en el inventario, con la referencia
 *      en null: el inventario conserva el registro de lo que se entregó, en
 *      lugar de perderlo con la persona.
 *   3. **Que borrar una sucursal tampoco arrastra** los equipos y los
 *      empleados que apuntaban a ella.
 */
class InventoryEmployeeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * El alta guarda todo lo que se envió. El vínculo con una cuenta de la
     * app es opcional, pero cuando viene tiene que ser una cuenta de un
     * miembro del equipo: un empleado del equipo de la URL no puede apuntar
     * a una cuenta que ese equipo no tiene.
     */
    public function test_creating_an_employee_persists_every_field_sent(): void
    {
        [$user, $team] = $this->userAndTeam();
        $store = $this->createStore($team, 'Main store');

        $response = $this->actingAs($user)->post(route('inventory.employees.store', ['current_team' => $team->slug]), [
            'name' => 'Ana Ruiz',
            'job_title' => 'Support Analyst',
            'store_id' => $store->id,
            'email' => 'ana.ruiz@example.com',
            'user_id' => $user->id,
            'notes' => 'Front desk until 14:00',
        ]);

        $employee = Employee::sole();

        $response->assertRedirect(route('inventory.index', ['current_team' => $team->slug]))
            ->assertSessionHas('success', 'Empleado registrado correctamente.');

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'team_id' => $team->id,
            'name' => 'Ana Ruiz',
            'job_title' => 'Support Analyst',
            'store_id' => $store->id,
            'email' => 'ana.ruiz@example.com',
            'user_id' => $user->id,
            'notes' => 'Front desk until 14:00',
        ]);
    }

    /**
     * Un empleado puede no tener cuenta de la app: es una persona
     * inventariada, no un usuario. El caso común del eje es precisamente ese,
     * así que el campo tiene que poder quedar vacío.
     */
    public function test_an_employee_can_be_registered_without_an_app_account(): void
    {
        [$user, $team] = $this->userAndTeam();

        $this->actingAs($user)->post(route('inventory.employees.store', ['current_team' => $team->slug]), [
            'name' => 'Luis Paz',
        ])->assertRedirect(route('inventory.index', ['current_team' => $team->slug]));

        $this->assertDatabaseHas('employees', [
            'team_id' => $team->id,
            'name' => 'Luis Paz',
            'user_id' => null,
            'store_id' => null,
        ]);
    }

    /**
     * La sucursal de un empleado es una referencia cruzada y se valida contra
     * el equipo de la URL. Un empleado del equipo no puede trabajar en una
     * sucursal de otro equipo sin que la fila se escriba.
     */
    public function test_an_employee_cannot_point_to_a_store_of_another_team(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();
        $foreignStore = $this->createStore($foreignTeam, 'Foreign store');
        $before = $this->employeesState();

        $this->actingAs($user)->postJson(route('inventory.employees.store', ['current_team' => $team->slug]), [
            'name' => 'Ana Ruiz',
            'store_id' => $foreignStore->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('store_id');

        $this->assertSame($before, $this->employeesState());
    }

    /**
     * El vínculo con una cuenta de la app se valida contra el equipo de la
     * URL: una cuenta que no es miembro del equipo no puede quedar vinculada a
     * un empleado de ese equipo.
     */
    public function test_an_employee_cannot_claim_an_app_account_outside_the_team(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignUser = User::factory()->create();
        $before = $this->employeesState();

        $this->actingAs($user)->postJson(route('inventory.employees.store', ['current_team' => $team->slug]), [
            'name' => 'Ana Ruiz',
            'user_id' => $foreignUser->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('user_id');

        $this->assertSame($before, $this->employeesState());
    }

    /**
     * Dos empleados no pueden reclamar la misma cuenta: la unicidad del
     * vínculo es global, porque una cuenta de la app identifica a una sola
     * persona. Sin esta regla, el mismo usuario aparecería como responsable de
     * dos personas del inventario.
     */
    public function test_two_employees_cannot_claim_the_same_app_account(): void
    {
        [$user, $team] = $this->userAndTeam();
        Employee::factory()->create(['team_id' => $team->id, 'user_id' => $user->id]);
        $before = $this->employeesState();

        $this->actingAs($user)->postJson(route('inventory.employees.store', ['current_team' => $team->slug]), [
            'name' => 'Ana Ruiz',
            'user_id' => $user->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('user_id');

        $this->assertSame($before, $this->employeesState());
    }

    /**
     * La edición escribe lo que se envió, y puede liberar el vínculo con una
     * cuenta de la app enviando el campo vacío: "opcional" no significa
     * "inmutable".
     */
    public function test_updating_an_employee_writes_the_values_sent(): void
    {
        [$user, $team] = $this->userAndTeam();
        $store = $this->createStore($team, 'Main store');
        $employee = Employee::factory()->create([
            'team_id' => $team->id,
            'name' => 'Ana Ruiz',
            'job_title' => 'Support Analyst',
            'user_id' => $user->id,
            'notes' => null,
        ]);

        $this->actingAs($user)->patch(route('inventory.employees.update', [
            'current_team' => $team->slug,
            'employee' => $employee->id,
        ]), [
            'name' => 'Ana Ruiz Soto',
            'job_title' => 'Team Lead',
            'store_id' => $store->id,
            'email' => 'ana.soto@example.com',
            'notes' => 'Promoted in March',
        ])->assertRedirect()->assertSessionHas('success', 'Empleado actualizado.');

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'name' => 'Ana Ruiz Soto',
            'job_title' => 'Team Lead',
            'store_id' => $store->id,
            'email' => 'ana.soto@example.com',
            'notes' => 'Promoted in March',
        ]);
    }

    /**
     * Borrar un empleado no borra su historial de inventario: el equipo que
     * tenía y la cuenta de correo que le pertenecía siguen registrados, con
     * la referencia vacía.
     *
     * Esta es la diferencia entre "el inventario conserva la historia de lo
     * que se entregó" y "el inventario pierde un equipo cada vez que alguien
     * se va". Las filas se conservan y solo se vacía el puntero.
     *
     * Pero vaciar el puntero no alcanza: un equipo en estado 'asignado' sin
     * responsable, y una cuenta corporativa sin dueño, son estados que el
     * propio eje rechaza. Por eso el borrado devuelve el equipo a la bolsa y
     * deja la cuenta como buzón compartido.
     */
    public function test_deleting_an_employee_keeps_their_equipment_and_email_accounts(): void
    {
        [$user, $team] = $this->userAndTeam();
        $employee = Employee::factory()->create(['team_id' => $team->id, 'name' => 'Ana Ruiz']);
        $asset = ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'status' => 'assigned',
            'assigned_employee_id' => $employee->id,
        ]);
        $account = EmailAccount::factory()->create([
            'team_id' => $team->id,
            'employee_id' => $employee->id,
            'type' => 'corporate',
        ]);

        $this->actingAs($user)
            ->delete(route('inventory.employees.destroy', ['current_team' => $team->slug, 'employee' => $employee->id]))
            ->assertRedirect(route('inventory.index', ['current_team' => $team->slug]))
            ->assertSessionHas('success', 'Empleado eliminado correctamente.');

        $this->assertDatabaseMissing('employees', ['id' => $employee->id]);
        $this->assertDatabaseHas('computer_assets', [
            'id' => $asset->id,
            'assigned_employee_id' => null,
            // Sin responsable el equipo no puede seguir 'asignado': vuelve a
            // la bolsa para que otra persona pueda tomarlo.
            'status' => 'available',
        ]);
        $this->assertDatabaseHas('email_accounts', [
            'id' => $account->id,
            'employee_id' => null,
            // Una cuenta corporativa exige un dueño, así que al quedarse sin
            // él pasa a ser un buzón compartido.
            'type' => 'shared',
        ]);
    }

    /**
     * El equipo y la cuenta que quedan tras el borrado tienen que seguir
     * siendo editables.
     *
     * Este es el efecto observable del invariant: sin la corrección, un PATCH
     * que no reenvía el estado ni el tipo resuelve los valores efectivos desde
     * el registro almacenado, encuentra un equipo 'asignado' sin responsable y
     * rechaza la edición con 422. El equipo quedaba en un estado del que no
     * se podía salir.
     */
    public function test_equipment_and_mailboxes_left_by_a_deleted_employee_remain_editable(): void
    {
        [$user, $team] = $this->userAndTeam();
        $employee = Employee::factory()->create(['team_id' => $team->id, 'name' => 'Ana Ruiz']);
        $asset = ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'status' => 'assigned',
            'assigned_employee_id' => $employee->id,
        ]);
        $account = EmailAccount::factory()->create([
            'team_id' => $team->id,
            'employee_id' => $employee->id,
            'type' => 'corporate',
        ]);

        $this->actingAs($user)
            ->delete(route('inventory.employees.destroy', ['current_team' => $team->slug, 'employee' => $employee->id]))
            ->assertRedirect();

        // Una edición de metadata que no reenvía el estado: el valor efectivo
        // sale del registro almacenado, así que esta llamada es la que
        // fallaba antes de la corrección.
        $this->actingAs($user)
            ->patch(route('inventory.update', ['current_team' => $team->slug, 'computerAsset' => $asset->id]), [
                'brand' => 'Lenovo',
            ])->assertRedirect();

        $this->actingAs($user)
            ->patch(route('inventory.email-accounts.update', ['current_team' => $team->slug, 'emailAccount' => $account->id]), [
                'notes' => 'Buzón sin dueño',
            ])->assertRedirect();

        $this->assertDatabaseHas('computer_assets', ['id' => $asset->id, 'brand' => 'Lenovo']);
        $this->assertDatabaseHas('email_accounts', ['id' => $account->id, 'notes' => 'Buzón sin dueño']);
    }

    /**
     * Borrar una sucursal tampoco arrastra los equipos ni los empleados que
     * apuntaban a ella.
     *
     * La prueba usa el borrado físico porque es el que ejercita la clave
     * foránea `nullOnDelete` de la migración: la fila de la sucursal
     * desaparece de verdad y las referencias quedan en null. El modelo de
     * sucursal es de borrado lógico, así que el borrado lógico —que es lo que
     * hace la aplicación— se cubre aparte en el test siguiente.
     */
    public function test_deleting_a_store_keeps_the_assets_and_employees_that_pointed_at_it(): void
    {
        [$user, $team] = $this->userAndTeam();
        $store = $this->createStore($team, 'Main store');
        $employee = Employee::factory()->create(['team_id' => $team->id, 'store_id' => $store->id]);
        $asset = ComputerAsset::factory()->create(['team_id' => $team->id, 'store_id' => $store->id]);

        $store->forceDelete();

        $this->assertDatabaseMissing('stores', ['id' => $store->id]);
        $this->assertDatabaseHas('employees', ['id' => $employee->id, 'store_id' => null]);
        $this->assertDatabaseHas('computer_assets', ['id' => $asset->id, 'store_id' => null]);
    }

    /**
     * El borrado lógico de una sucursal —el que usa el modelo— deja la fila
     * en la base y, por lo tanto, deja las referencias tal como estaban: el
     * inventario sigue apuntando a una sucursal que ya no se lista.
     *
     * Se fija a propósito porque es la forma en que el borrado de sucursales
     * se comporta hoy: nadie tiene que adivinarlo leyendo el modelo.
     */
    public function test_a_soft_deleted_store_keeps_the_inventory_pointing_at_it(): void
    {
        [$user, $team] = $this->userAndTeam();
        $store = $this->createStore($team, 'Main store');
        $employee = Employee::factory()->create(['team_id' => $team->id, 'store_id' => $store->id]);
        $asset = ComputerAsset::factory()->create(['team_id' => $team->id, 'store_id' => $store->id]);

        $store->delete();

        $this->assertSoftDeleted('stores', ['id' => $store->id]);
        $this->assertDatabaseHas('employees', ['id' => $employee->id, 'store_id' => $store->id]);
        $this->assertDatabaseHas('computer_assets', ['id' => $asset->id, 'store_id' => $store->id]);
    }

    /**
     * Foto del estado de la tabla de empleados. Comparar la foto antes y
     * después de un rechazo cubre "no se escribió nada" de una sola vez.
     */
    private function employeesState(): string
    {
        return DB::table('employees')->orderBy('id')->get()->toJson();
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
