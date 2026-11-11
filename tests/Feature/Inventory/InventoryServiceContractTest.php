<?php

namespace Tests\Feature\Inventory;

use App\Enums\TeamRole;
use App\Models\Employee;
use App\Models\Team;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * El service como frontera del dominio.
 *
 * El service del inventario se presenta como el lugar donde las invariantes se
 * sostienen "aunque el alta venga de una consola, de un job o de otro
 * servicio". Estos tests verifican esa promesa de forma directa: llaman al
 * service sin pasar por el formulario y comprueban que las reglas se aplican
 * igual.
 *
 * No es un caso hipotético. La capa de la petición ya valida casi todo, así
 * que si el service no comprobara lo que le falta, estas reglas solo existirían
 * para los que llaman por HTTP. Un caller no-HTTP las pisaría sin enterarse.
 *
 * La diferencia con `InventoryIsolationTest` es el canal: ahí se prueba el
 * 404 entre tenants por HTTP; acá se prueba el error de validación del
 * service, que es la forma que un job o una consola recibirían.
 */
class InventoryServiceContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_service_rejects_a_claimed_account_link(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
        Employee::factory()->create(['team_id' => $team->id, 'user_id' => $user->id]);

        $this->expectException(ValidationException::class);

        app(InventoryService::class)->createEmployee($team, [
            'name' => 'Otro empleado',
            'user_id' => $user->id,
        ]);
    }

    public function test_the_service_rejects_a_repeated_address_in_the_same_team(): void
    {
        $team = Team::factory()->create();
        app(InventoryService::class)->createEmailAccount($team, [
            'address' => 'sucursal@example.com',
            'type' => 'shared',
            'status' => 'active',
        ]);

        $this->expectException(ValidationException::class);

        app(InventoryService::class)->createEmailAccount($team, [
            'address' => 'sucursal@example.com',
            'type' => 'shared',
            'status' => 'active',
        ]);
    }

    public function test_the_service_allows_the_same_address_in_another_team(): void
    {
        $first = Team::factory()->create();
        $second = Team::factory()->create();

        app(InventoryService::class)->createEmailAccount($first, [
            'address' => 'sucursal@example.com',
            'type' => 'shared',
            'status' => 'active',
        ]);

        // La unicidad de la dirección es por equipo: dos equipos distintos
        // pueden tener cada uno su propia cuenta con la misma dirección.
        $account = app(InventoryService::class)->createEmailAccount($second, [
            'address' => 'sucursal@example.com',
            'type' => 'shared',
            'status' => 'active',
        ]);

        $this->assertSame('sucursal@example.com', $account->address);
        $this->assertSame($second->id, $account->team_id);
    }

    public function test_the_service_lets_an_employee_keep_its_own_account_link_on_update(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
        $employee = Employee::factory()->create(['team_id' => $team->id, 'user_id' => $user->id]);

        // Editar el mismo empleado sin tocar el vínculo no debe chocar con su
        // propia fila: el control de unicidad tiene que ignorar el registro
        // que se está editando.
        $updated = app(InventoryService::class)->updateEmployee($employee, [
            'name' => 'Nombre corregido',
        ], $team);

        $this->assertSame('Nombre corregido', $updated->name);
        $this->assertSame($user->id, $updated->user_id);
    }

    public function test_the_service_lets_a_mailbox_keep_its_own_address_on_update(): void
    {
        $team = Team::factory()->create();
        $account = app(InventoryService::class)->createEmailAccount($team, [
            'address' => 'sucursal@example.com',
            'type' => 'shared',
            'status' => 'active',
        ]);

        $updated = app(InventoryService::class)->updateEmailAccount($account, [
            'notes' => 'Buzón de la sucursal',
        ], $team);

        $this->assertSame('sucursal@example.com', $updated->address);
        $this->assertSame('Buzón de la sucursal', $updated->notes);
    }
}
