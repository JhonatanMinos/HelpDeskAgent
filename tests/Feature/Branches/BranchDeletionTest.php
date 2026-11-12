<?php

namespace Tests\Feature\Branches;

use App\Enums\TeamRole;
use App\Models\ComputerAsset;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Store;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Borrado de una sucursal: la puerta por rol, el borrado lógico y la
 * liberación de las referencias de inventario.
 *
 * Retirar una sucursal es la acción más pesada del módulo: la sucursal es la
 * unidad física de operación del equipo y lleva sus dispositivos, sus tickets
 * y su gente. Por eso su borrado tiene un contrato propio, distinto al del
 * resto del CRUD:
 *
 *   1. **Solo el dueño del equipo borra una sucursal.** Un miembro y un
 *      administrador reciben 403 y la sucursal sobrevive intacta.
 *   2. **El borrado es lógico.** La fila no desaparece de la base: desaparece
 *      de las consultas y de las rutas, y su historia queda.
 *   3. **Las referencias de inventario se liberan en la misma transacción.**
 *      Las personas y los equipos de cómputo que estaban ahí siguen
 *      existiendo, con la sucursal en null, en lugar de apuntar a una
 *      sucursal que ya no aparece en ninguna parte.
 *   4. **Lo que no es inventario no se toca.** Los dispositivos y los tickets
 *      que cuelgan de la sucursal conservan su vínculo: son el registro de lo
 *      que operaba en ese punto.
 *
 * La distinción del punto 3 es importante: la liberación la hace el servicio
 * de la aplicación, no la clave foránea. Un borrado lógico no dispara ninguna
 * cascada de la base, así que el efecto observable depende de que el servicio
 * suelte los punteros a propósito.
 */
class BranchDeletionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * La puerta por rol: miembro y administrador reciben 403 y la sucursal
     * sobrevive.
     *
     * La foto del estado comprueba que el rechazo no escribió nada —tampoco
     * un `deleted_at`—: un 403 que dejara la fila marcada como borrada sería
     * un rechazo a medias.
     */
    public function test_members_and_admins_cannot_delete_a_branch(): void
    {
        [$owner, $team] = $this->userAndTeam();
        $branch = $this->createStore($team, 'Main store');

        $member = User::factory()->create();
        $team->members()->attach($member, ['role' => TeamRole::Member->value]);

        $admin = User::factory()->create();
        $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);

        $before = $this->storesState();

        $this->actingAs($member)
            ->delete(route('branches.destroy', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertForbidden();

        $this->actingAs($admin)
            ->delete(route('branches.destroy', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertForbidden();

        $this->assertSame($before, $this->storesState());
        $this->assertDatabaseHas('stores', [
            'id' => $branch->id,
            'deleted_at' => null,
        ]);
    }

    /**
     * El dueño sí borra la sucursal, y el borrado es lógico.
     *
     * La fila sobrevive con su `deleted_at`: el historial de la sucursal —sus
     * dispositivos, sus tickets, sus comprobaciones— sigue siendo
     * consultable, aunque la sucursal ya no aparezca en ninguna pantalla.
     */
    public function test_the_owner_can_delete_a_branch_and_the_row_survives(): void
    {
        [$owner, $team] = $this->userAndTeam();
        $branch = $this->createStore($team, 'Main store');

        $this->actingAs($owner)
            ->delete(route('branches.destroy', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertRedirect(route('branches.index', ['current_team' => $team->slug]))
            ->assertSessionHas('success', 'Sucursal eliminada correctamente.');

        $this->assertSoftDeleted('stores', ['id' => $branch->id]);
    }

    /**
     * Una sucursal borrada desaparece de las rutas y de las consultas.
     *
     * Las tres respuestas se comprueban porque tienen causas distintas: el
     * detalle y la edición fallan al resolver el modelo —el ámbito de borrado
     * lógico lo saca de la consulta—, y el listado falla al contarlo. Un
     * listado que siguiera contando la sucursal borrada mostraría un total
     * mentiroso en el panel.
     */
    public function test_a_deleted_branch_disappears_from_the_routes_and_from_the_queries(): void
    {
        [$owner, $team] = $this->userAndTeam();
        $branch = $this->createStore($team, 'Main store');
        $kept = $this->createStore($team, 'Second store');

        $this->actingAs($owner)
            ->delete(route('branches.destroy', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertRedirect();

        $this->actingAs($owner)
            ->get(route('branches.show', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertNotFound();

        $this->actingAs($owner)
            ->get(route('branches.edit', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertNotFound();

        $this->actingAs($owner)
            ->get(route('branches.index', ['current_team' => $team->slug]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('dashboard.total', 1)
                ->has('stores.data', 1)
                ->where('stores.data.0.id', $kept->id));

        $this->assertSame(1, Store::count());
        $this->assertNull(Store::find($branch->id));
    }

    /**
     * El borrado libera las referencias de inventario de la sucursal.
     *
     * Las personas y los equipos de cómputo que estaban en esa sucursal
     * siguen existiendo: lo que se libera es el puntero a la sucursal. Sin
     * esto, el inventario apuntaría a una sucursal que no aparece en ninguna
     * consulta, y nadie podría explicar por qué ese equipo no suma en
     * ningún conteo por sucursal.
     */
    public function test_deleting_a_branch_releases_the_inventory_that_pointed_at_it(): void
    {
        [$owner, $team] = $this->userAndTeam();
        $branch = $this->createStore($team, 'Main store');
        $employee = Employee::factory()->create([
            'team_id' => $team->id,
            'name' => 'Ana Ruiz',
            'store_id' => $branch->id,
        ]);
        $asset = ComputerAsset::factory()->create([
            'team_id' => $team->id,
            'brand' => 'Dell',
            'store_id' => $branch->id,
        ]);

        $this->actingAs($owner)
            ->delete(route('branches.destroy', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertRedirect();

        // Las filas siguen en el inventario: lo que se libera es la
        // referencia, no el registro.
        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'team_id' => $team->id,
            'name' => 'Ana Ruiz',
            'store_id' => null,
        ]);
        $this->assertDatabaseHas('computer_assets', [
            'id' => $asset->id,
            'team_id' => $team->id,
            'brand' => 'Dell',
            'store_id' => null,
        ]);
    }

    /**
     * Lo que no es inventario no se toca: los dispositivos y los tickets de
     * la sucursal conservan su vínculo.
     *
     * Son dos cosas distintas: los dispositivos y los tickets son el
     * registro de lo que operó en ese punto —pertenece a la historia—, y el
     * inventario es el registro de lo que existe hoy —se reubica—. Por eso
     * uno se libera y el otro no.
     */
    public function test_deleting_a_branch_leaves_its_devices_and_its_tickets_untouched(): void
    {
        [$owner, $team] = $this->userAndTeam();
        $branch = $this->createStore($team, 'Main store');
        $device = Device::create([
            'store_id' => $branch->id,
            'name' => 'Servidor Local',
            'type_conection' => 'Red',
        ]);
        $ticket = Ticket::factory()->create([
            'team_id' => $team->id,
            'created_by' => $owner->id,
            'store_id' => $branch->id,
            'title' => 'Impresora sin papel',
        ]);

        $this->actingAs($owner)
            ->delete(route('branches.destroy', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertRedirect();

        $this->assertDatabaseHas('devices', [
            'id' => $device->id,
            'store_id' => $branch->id,
            'name' => 'Servidor Local',
        ]);
        $this->assertDatabaseHas('tickets', [
            'id' => $ticket->id,
            'store_id' => $branch->id,
            'title' => 'Impresora sin papel',
        ]);
    }

    /**
     * El borrado es lógico: la fila sobrevive con su marca de borrado.
     *
     * La foto se toma sobre la tabla cruda, sin el ámbito del modelo, para
     * que la comparación vea la fila tal como queda en la base y no la vista
     * que el modelo expone.
     */
    public function test_deleting_a_branch_keeps_the_row_with_its_deletion_mark(): void
    {
        [$owner, $team] = $this->userAndTeam();
        $branch = $this->createStore($team, 'Main store');

        $this->actingAs($owner)
            ->delete(route('branches.destroy', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertRedirect();

        $this->assertDatabaseHas('stores', [
            'id' => $branch->id,
            'store_code' => $branch->store_code,
            'name' => 'Main store',
            'team_id' => $team->id,
        ]);
        $this->assertNotNull(
            DB::table('stores')->where('id', $branch->id)->value('deleted_at')
        );
    }

    /**
     * Foto del estado de la tabla de sucursales.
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
