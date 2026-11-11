<?php

namespace Tests\Feature\Inventory;

use App\Enums\EmailAccountStatus;
use App\Enums\EmailAccountType;
use App\Enums\TeamRole;
use App\Models\EmailAccount;
use App\Models\Employee;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * CRUD de cuentas de correo corporativo, regla del dueño y unicidad.
 *
 * Las cuentas de correo viven en su propia tabla y no como una columna del
 * empleado porque una persona puede tener varias —una corporativa y un alias—
 * y porque los buzones compartidos no pertenecen a nadie. Esa asimetría es
 * justamente la regla que este archivo fija: el tipo de la cuenta decide si
 * hace falta un dueño.
 *
 * Lo que este archivo fija:
 *
 *   1. **La regla del dueño.** Una cuenta `corporate` o `alias` pertenece a
 *      una persona y necesita dueño; un buzón `shared` puede no tenerlo.
 *      El error se reporta en `employee_id`, el campo que falta.
 *   2. **La unicidad por equipo.** La misma dirección no se puede registrar
 *      dos veces en un equipo, pero dos equipos distintos sí pueden tener cada
 *      uno su propia cuenta con la misma dirección: la dirección es única
 *      dentro del equipo, no en el mundo.
 *   3. **Que las referencias se validan contra el equipo de la URL** y que un
 *      rechazo no escribe nada.
 */
class InventoryEmailAccountTest extends TestCase
{
    use RefreshDatabase;

    /**
     * El alta guarda todo lo que se envió, incluido el estado de la cuenta,
     * que es un dato propio y no un derivado del tipo.
     */
    public function test_creating_a_corporate_account_persists_every_field_sent(): void
    {
        [$user, $team] = $this->userAndTeam();
        $employee = Employee::factory()->create(['team_id' => $team->id]);

        $response = $this->actingAs($user)->post(route('inventory.email-accounts.store', ['current_team' => $team->slug]), [
            'address' => 'ana.ruiz@example.com',
            'type' => EmailAccountType::Corporate->value,
            'status' => EmailAccountStatus::Active->value,
            'employee_id' => $employee->id,
            'notes' => 'Primary mailbox',
        ]);

        $account = EmailAccount::sole();

        $response->assertRedirect(route('inventory.index', ['current_team' => $team->slug]))
            ->assertSessionHas('success', 'Cuenta de correo registrada correctamente.');

        $this->assertDatabaseHas('email_accounts', [
            'id' => $account->id,
            'team_id' => $team->id,
            'address' => 'ana.ruiz@example.com',
            'type' => EmailAccountType::Corporate->value,
            'status' => EmailAccountStatus::Active->value,
            'employee_id' => $employee->id,
            'notes' => 'Primary mailbox',
        ]);
    }

    /**
     * Una cuenta corporativa pertenece a una persona concreta: sin dueño es
     * una dirección que nadie puede administrar. El error cae en
     * `employee_id` porque lo que falta es el dueño, no el tipo.
     */
    public function test_a_corporate_account_requires_an_owner(): void
    {
        [$user, $team] = $this->userAndTeam();
        $before = $this->accountsState();

        $this->actingAs($user)->postJson(route('inventory.email-accounts.store', ['current_team' => $team->slug]), [
            'address' => 'orphan@example.com',
            'type' => EmailAccountType::Corporate->value,
            'status' => EmailAccountStatus::Active->value,
        ])->assertUnprocessable()->assertJsonValidationErrors('employee_id');

        $this->assertSame($before, $this->accountsState());
    }

    /**
     * Un alias también pertenece a una persona: es la dirección corta de
     * alguien, no un buzón de la empresa. Comparte la regla de la cuenta
     * corporativa, pero se prueba aparte para que el tipo quede explícito.
     */
    public function test_an_alias_account_requires_an_owner(): void
    {
        [$user, $team] = $this->userAndTeam();
        $before = $this->accountsState();

        $this->actingAs($user)->postJson(route('inventory.email-accounts.store', ['current_team' => $team->slug]), [
            'address' => 'aruiz@example.com',
            'type' => EmailAccountType::Alias->value,
            'status' => EmailAccountStatus::Active->value,
        ])->assertUnprocessable()->assertJsonValidationErrors('employee_id');

        $this->assertSame($before, $this->accountsState());
    }

    /**
     * El buzón compartido es la excepción de la regla: existe para que
     * cualquiera escriba a una dirección que no pertenece a una sola persona.
     * Por eso puede crearse sin dueño.
     */
    public function test_a_shared_account_can_be_created_without_an_owner(): void
    {
        [$user, $team] = $this->userAndTeam();

        $this->actingAs($user)->post(route('inventory.email-accounts.store', ['current_team' => $team->slug]), [
            'address' => 'reception@example.com',
            'type' => EmailAccountType::Shared->value,
            'status' => EmailAccountStatus::Active->value,
        ])->assertRedirect(route('inventory.index', ['current_team' => $team->slug]));

        $this->assertDatabaseHas('email_accounts', [
            'team_id' => $team->id,
            'address' => 'reception@example.com',
            'type' => EmailAccountType::Shared->value,
            'employee_id' => null,
        ]);
    }

    /**
     * Un buzón compartido puede tener dueño: la regla exige dueño para
     * `corporate` y `alias`, y no lo prohíbe para `shared`.
     */
    public function test_a_shared_account_may_keep_an_owner(): void
    {
        [$user, $team] = $this->userAndTeam();
        $employee = Employee::factory()->create(['team_id' => $team->id]);

        $this->actingAs($user)->post(route('inventory.email-accounts.store', ['current_team' => $team->slug]), [
            'address' => 'reception@example.com',
            'type' => EmailAccountType::Shared->value,
            'status' => EmailAccountStatus::Active->value,
            'employee_id' => $employee->id,
        ])->assertRedirect(route('inventory.index', ['current_team' => $team->slug]));

        $this->assertDatabaseHas('email_accounts', [
            'team_id' => $team->id,
            'type' => EmailAccountType::Shared->value,
            'employee_id' => $employee->id,
        ]);
    }

    /**
     * El dueño tiene que ser un empleado del equipo de la URL. Vinculada a
     * una persona ajena, la cuenta cruzaría la frontera del tenant en la
     * dirección de la lectura.
     */
    public function test_an_account_cannot_belong_to_an_employee_of_another_team(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();
        $foreignEmployee = Employee::factory()->create(['team_id' => $foreignTeam->id]);
        $before = $this->accountsState();

        $this->actingAs($user)->postJson(route('inventory.email-accounts.store', ['current_team' => $team->slug]), [
            'address' => 'ana.ruiz@example.com',
            'type' => EmailAccountType::Corporate->value,
            'status' => EmailAccountStatus::Active->value,
            'employee_id' => $foreignEmployee->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('employee_id');

        $this->assertSame($before, $this->accountsState());
    }

    /**
     * La dirección es única dentro del equipo: registrar dos veces la misma
     * dirección en el mismo equipo es un error de datos, y la fila que ya
     * existe no se toca.
     */
    public function test_the_same_address_cannot_be_registered_twice_in_one_team(): void
    {
        [$user, $team] = $this->userAndTeam();
        $employee = Employee::factory()->create(['team_id' => $team->id]);
        EmailAccount::factory()->create([
            'team_id' => $team->id,
            'address' => 'ana.ruiz@example.com',
            'employee_id' => $employee->id,
        ]);
        $before = $this->accountsState();

        $this->actingAs($user)->postJson(route('inventory.email-accounts.store', ['current_team' => $team->slug]), [
            'address' => 'ana.ruiz@example.com',
            'type' => EmailAccountType::Corporate->value,
            'status' => EmailAccountStatus::Active->value,
            'employee_id' => $employee->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('address');

        $this->assertSame($before, $this->accountsState());
    }

    /**
     * La unicidad es por equipo, no global: dos equipos distintos pueden
     * tener cada uno su propia cuenta con la misma dirección. Es lo que
     * permite que dos organizaciones Registrar la casilla de recepción sin
     * pisarse.
     */
    public function test_two_teams_can_register_the_same_address(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();
        $foreignUser = User::factory()->create();
        $foreignTeam->members()->attach($foreignUser, ['role' => TeamRole::Owner->value]);
        $foreignUser->switchTeam($foreignTeam);
        $localEmployee = Employee::factory()->create(['team_id' => $team->id]);
        $foreignEmployee = Employee::factory()->create(['team_id' => $foreignTeam->id]);

        $this->actingAs($user)->post(route('inventory.email-accounts.store', ['current_team' => $team->slug]), [
            'address' => 'reception@example.com',
            'type' => EmailAccountType::Corporate->value,
            'status' => EmailAccountStatus::Active->value,
            'employee_id' => $localEmployee->id,
        ])->assertRedirect();

        $this->actingAs($foreignUser)->post(route('inventory.email-accounts.store', ['current_team' => $foreignTeam->slug]), [
            'address' => 'reception@example.com',
            'type' => EmailAccountType::Corporate->value,
            'status' => EmailAccountStatus::Active->value,
            'employee_id' => $foreignEmployee->id,
        ])->assertRedirect();

        $this->assertDatabaseCount('email_accounts', 2);
        $this->assertDatabaseHas('email_accounts', [
            'team_id' => $team->id,
            'address' => 'reception@example.com',
        ]);
        $this->assertDatabaseHas('email_accounts', [
            'team_id' => $foreignTeam->id,
            'address' => 'reception@example.com',
        ]);
    }

    /**
     * La edición escribe lo que se envió. Un `null` explícito en el dueño
     * deja la cuenta sin dueño, que es la forma válida de convertir una
     * cuenta corporativa en un buzón compartido.
     */
    public function test_updating_an_account_writes_the_values_sent(): void
    {
        [$user, $team] = $this->userAndTeam();
        $employee = Employee::factory()->create(['team_id' => $team->id]);
        $account = EmailAccount::factory()->create([
            'team_id' => $team->id,
            'address' => 'old@example.com',
            'type' => EmailAccountType::Corporate->value,
            'status' => EmailAccountStatus::Active->value,
            'employee_id' => $employee->id,
            'notes' => null,
        ]);

        $this->actingAs($user)->patch(route('inventory.email-accounts.update', [
            'current_team' => $team->slug,
            'emailAccount' => $account->id,
        ]), [
            'address' => 'new@example.com',
            'type' => EmailAccountType::Alias->value,
            'status' => EmailAccountStatus::Suspended->value,
            'notes' => 'On vacation',
        ])->assertRedirect()->assertSessionHas('success', 'Cuenta de correo actualizada.');

        $this->assertDatabaseHas('email_accounts', [
            'id' => $account->id,
            'address' => 'new@example.com',
            'type' => EmailAccountType::Alias->value,
            'status' => EmailAccountStatus::Suspended->value,
            'employee_id' => $employee->id,
            'notes' => 'On vacation',
        ]);
    }

    /**
     * Pasar un buzón compartido sin dueño a una cuenta corporativa exige un
     * dueño: la regla se evalúa contra el tipo efectivo, que es el del
     * payload combinado con el que ya tenía la cuenta.
     */
    public function test_turning_a_shared_account_into_a_corporate_one_requires_an_owner(): void
    {
        [$user, $team] = $this->userAndTeam();
        $account = EmailAccount::factory()->create([
            'team_id' => $team->id,
            'type' => EmailAccountType::Shared->value,
            'employee_id' => null,
        ]);
        $before = $this->accountsState();

        $this->actingAs($user)->patchJson(route('inventory.email-accounts.update', [
            'current_team' => $team->slug,
            'emailAccount' => $account->id,
        ]), ['type' => EmailAccountType::Corporate->value])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employee_id');

        $this->assertSame($before, $this->accountsState());
    }

    /**
     * Borrar una cuenta quita esa cuenta y nada más: las demás cuentas del
     * mismo empleado siguen registradas.
     */
    public function test_deleting_an_account_removes_only_that_account(): void
    {
        [$user, $team] = $this->userAndTeam();
        $employee = Employee::factory()->create(['team_id' => $team->id]);
        $account = EmailAccount::factory()->create([
            'team_id' => $team->id,
            'employee_id' => $employee->id,
        ]);
        $kept = EmailAccount::factory()->create([
            'team_id' => $team->id,
            'employee_id' => $employee->id,
        ]);

        $this->actingAs($user)
            ->delete(route('inventory.email-accounts.destroy', [
                'current_team' => $team->slug,
                'emailAccount' => $account->id,
            ]))
            ->assertRedirect(route('inventory.index', ['current_team' => $team->slug]))
            ->assertSessionHas('success', 'Cuenta de correo eliminada correctamente.');

        $this->assertDatabaseMissing('email_accounts', ['id' => $account->id]);
        $this->assertDatabaseHas('email_accounts', ['id' => $kept->id]);
        $this->assertDatabaseHas('employees', ['id' => $employee->id]);
    }

    /**
     * Foto del estado de la tabla de cuentas de correo. Comparar la foto
     * antes y después de un rechazo cubre "no se escribió nada" de una sola
     * vez.
     */
    private function accountsState(): string
    {
        return DB::table('email_accounts')->orderBy('id')->get()->toJson();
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
}
