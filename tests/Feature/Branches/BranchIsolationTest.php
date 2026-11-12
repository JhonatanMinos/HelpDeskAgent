<?php

namespace Tests\Feature\Branches;

use App\Enums\TeamRole;
use App\Models\Store;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Aislamiento entre tenants del módulo de sucursales.
 *
 * El equipo es parte de la identidad de la sucursal, no un filtro opcional:
 * una sucursal pertenece a un equipo y a ninguno más. Por eso el rechazo tiene
 * una forma única, y este archivo la fija para las rutas de escritura y de
 * lectura del CRUD:
 *
 *   1. un 404 —nunca un 403— cuando el id pertenece a otro equipo, para que
 *      la respuesta no confirme que el registro existe;
 *   2. cero efectos secundarios: ninguna fila escrita, ninguna referencia
 *      tocada;
 *   3. el mismo endpoint sigue funcionando para el equipo dueño del
 *      registro, porque una ruta "asegurada" rompiéndola tampoco es una
 *      respuesta válida.
 *
 * El punto 3 importa tanto como el 1: es la única forma de distinguir "esta
 * ruta rechaza lo ajeno" de "esta ruta no funciona". Y en el borrado hay un
 * matiz que este archivo deja explícito: el 404 del aislamiento tiene que
 * ganar al 403 de la puerta por rol, porque si el rol se comprobara primero
 * la respuesta dependería de quién pregunta y no de a qué equipo pertenece
 * el registro.
 */
class BranchIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Matriz de lectura y escritura sobre una sucursal de otro equipo.
     *
     * Cada request se mide con una foto completa del estado de la base antes
     * y después: comparar el hash detecta cualquier escritura, incluso una
     * que el test no anticipó. Es más fuerte que listar fila por fila.
     *
     * El usuario que hace los requests es el dueño de su propio equipo, para
     * que el 404 provenga del aislamiento y no de la puerta por rol.
     */
    public function test_cross_team_branch_requests_are_not_found_and_write_nothing(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();
        $foreignBranch = $this->createStore($foreignTeam, 'Private branch');
        $this->actingAs($user);

        $requests = [
            ['GET', route('branches.show', ['current_team' => $team->slug, 'branch' => $foreignBranch->id])],
            ['GET', route('branches.edit', ['current_team' => $team->slug, 'branch' => $foreignBranch->id])],
            ['PATCH', route('branches.update', ['current_team' => $team->slug, 'branch' => $foreignBranch->id])],
            ['DELETE', route('branches.destroy', ['current_team' => $team->slug, 'branch' => $foreignBranch->id])],
        ];

        foreach ($requests as [$method, $uri]) {
            $before = $this->databaseStateHash();
            $this->call($method, $uri, ['name' => 'Hijacked'])->assertNotFound();
            $this->assertSame($before, $this->databaseStateHash());
        }

        $this->assertDatabaseHas('stores', [
            'id' => $foreignBranch->id,
            'team_id' => $foreignTeam->id,
            'name' => 'Private branch',
            'deleted_at' => null,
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
        $foreignBranch = $this->createStore($foreignTeam, 'Private branch');

        $this->actingAs($user)->patchJson(
            route('branches.update', ['current_team' => $team->slug, 'branch' => $foreignBranch->id]),
            [],
        )->assertNotFound();

        $this->actingAs($user)->deleteJson(
            route('branches.destroy', ['current_team' => $team->slug, 'branch' => $foreignBranch->id]),
        )->assertNotFound();
    }

    /**
     * La gemela positiva del aislamiento: una sucursal del propio equipo se
     * lee, se edita y se borra con normalidad. Sin este test, una ruta que
     * siempre devolviera 404 pasaría la matriz de aislamiento.
     */
    public function test_a_branch_of_the_current_team_remains_reachable_and_editable(): void
    {
        [$user, $team] = $this->userAndTeam();
        $branch = $this->createStore($team, 'Main store');

        $this->actingAs($user)
            ->get(route('branches.show', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertOk();

        $this->actingAs($user)
            ->get(route('branches.edit', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertOk();

        $this->actingAs($user)
            ->patch(route('branches.update', ['current_team' => $team->slug, 'branch' => $branch->id]), [
                'name' => 'Renamed store',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('stores', [
            'id' => $branch->id,
            'team_id' => $team->id,
            'name' => 'Renamed store',
        ]);

        $this->actingAs($user)
            ->delete(route('branches.destroy', ['current_team' => $team->slug, 'branch' => $branch->id]))
            ->assertRedirect();

        $this->assertSoftDeleted('stores', ['id' => $branch->id]);
    }

    /**
     * El alta no se puede desviar hacia otro equipo.
     *
     * El equipo de la sucursal sale de la URL y el formulario no acepta un
     * `team_id`: un cliente que lo mande sigue creando la sucursal en el
     * equipo de la ruta. La fila que el request produce tiene que estar en el
     * equipo de la URL, y el equipo ajeno no debe tener ninguna.
     */
    public function test_a_branch_can_only_be_created_on_the_team_of_the_route(): void
    {
        [$user, $team] = $this->userAndTeam();
        $foreignTeam = Team::factory()->create();

        $this->actingAs($user)->post(route('branches.store', ['current_team' => $team->slug]), [
            'store_code' => 'T0001',
            'name' => 'Central store',
            'company' => 16,
            'base_ip' => '192.168.1.100',
            'team_id' => $foreignTeam->id,
        ])->assertRedirect();

        $this->assertDatabaseHas('stores', [
            'store_code' => 'T0001',
            'team_id' => $team->id,
        ]);
        $this->assertDatabaseMissing('stores', [
            'store_code' => 'T0001',
            'team_id' => $foreignTeam->id,
        ]);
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
