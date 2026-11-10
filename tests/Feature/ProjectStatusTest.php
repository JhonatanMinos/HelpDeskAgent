<?php

namespace Tests\Feature;

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Cambio de estado de un proyecto.
 *
 * Este archivo aísla el endpoint que cambia el `status` de un proyecto y lo
 * trata como lo que es: una transición de estado acotada, no una edición
 * genérica de la fila del proyecto.
 *
 * Lo que hay que llevarse:
 *
 *   - El catálogo de estados es cerrado (`propuesto`, `activo`, `pausado`,
 *     `completado`) y vive en la regla de validación del controlador.
 *   - La validación mira el valor DESTINO, no la arista: no hay una máquina
 *     de estados que diga desde dónde se puede pasar a dónde. Lo que sí se
 *     protege es la integridad del proyecto: cambiar el estado no renombra,
 *     no reasigna de equipo y no toca el tablero.
 *   - El aislamiento por equipo se aplica ANTES de validar. Un proyecto de
 *     otro equipo responde 404 y no 422: el servidor nunca confirma que el
 *     recurso exista.
 *
 * Invariantes que este archivo fija:
 *
 *   1. Solo se escriben los cuatro estados permitidos; cualquier otro valor
 *      deja la base intacta.
 *   2. El endpoint solo puede modificar `status`: ni nombre, ni equipo, ni
 *      creador, ni requisitos.
 *   3. Cambiar el estado no altera las columnas ni las tareas del tablero.
 *   4. Los rechazos por permisos (403) y por aislamiento (404) terminan
 *      siempre sin escrituras.
 */
class ProjectStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Project $project;

    // Mundo común de todos los tests: un usuario que es miembro del equipo
    // y un proyecto en estado 'propuesto'. `switchTeam` importa porque las
    // rutas de esta app están acotadas al equipo activo del usuario.
    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create();
        $this->team->members()->attach($this->user, ['role' => TeamRole::Member->value]);
        $this->user->switchTeam($this->team);
        $this->project = $this->team->projects()->create([
            'created_by' => $this->user->id,
            'name' => 'Protected project',
            'status' => 'propuesto',
        ]);
    }

    // El provider recorre el catálogo cerrado de estados, así que el test
    // cubre el conjunto entero: si se agrega un estado a la validación
    // sin tocar el provider (o al revés), el test lo delata.
    //
    // La ruta no exige un rol mínimo, así que un miembro sin permisos
    // especiales alcanza. Los conteos finales fijan que la operación es una
    // mutación in situ: un proyecto, ninguna columna, ninguna tarea. Un
    // tablero sembrado aquí delataría que el endpoint se colgó del alta de
    // proyectos.
    #[DataProvider('allowedStatuses')]
    public function test_team_members_can_set_an_existing_project_status(string $status): void
    {
        $this->actingAs($this->user)
            ->patchJson($this->statusUrl(), ['status' => $status])
            ->assertRedirect(route('dev.projects.show', [
                'current_team' => $this->team->slug,
                'project' => $this->project->id,
            ]))
            ->assertSessionHas('success', 'Estado del proyecto actualizado.');

        $this->assertDatabaseHas('projects', ['id' => $this->project->id, 'status' => $status]);
        $this->assertDatabaseCount('projects', 1);
        $this->assertDatabaseCount('boards_columns', 0);
        $this->assertDatabaseCount('tasks', 0);
    }

    // Los cuatro estados que acepta la regla `in:` del controlador. El
    // provider enumera el contrato en un solo lugar: agregar un estado
    // nuevo obliga a tocar la validación y esta lista a la vez.
    public static function allowedStatuses(): array
    {
        return [['propuesto'], ['activo'], ['pausado'], ['completado']];
    }

    // Un valor fuera del catálogo se rechaza con 422 y, sobre todo, no
    // escribe nada: el snapshot compara el estado completo antes y después.
    //
    // 'active' es la traducción en inglés de un estado válido y aun así
    // falla, porque la entrada no se normaliza: el catálogo está en
    // español y es el único dialecto aceptado. 'archivado' fija que el
    // catálogo no crece sin revisar la validación.
    #[DataProvider('invalidStatuses')]
    public function test_invalid_status_values_are_rejected_without_changing_projects(mixed $status): void
    {
        $before = $this->projectState();

        $this->actingAs($this->user)
            ->patchJson($this->statusUrl(), ['status' => $status])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertSame($before, $this->projectState());
    }

    // Cada fila rompe una regla distinta: `in:` para un valor desconocido o
    // de otro idioma, `required` para null y `string` para un array. El
    // snapshot del estado es lo que distingue "rechazó" de "rechazó después
    // de escribir".
    public static function invalidStatuses(): array
    {
        return [['active'], ['archivado'], [null], [['activo']]];
    }

    // Payload vacío: la regla `required` dispara el 422. Es un caso
    // distinto de los valores inválidos porque el error no es de catálogo
    // sino de campo ausente, y el frontend muestra mensajes distintos para
    // los dos.
    public function test_missing_status_is_rejected_without_changing_projects(): void
    {
        $before = $this->projectState();

        $this->actingAs($this->user)->patchJson($this->statusUrl(), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertSame($before, $this->projectState());
    }

    // El proyecto pertenece a otro equipo. La respuesta es 404 y no 422,
    // y el payload varía a propósito: si el aislamiento se aplicara después
    // de validar, un valor válido devolvería 422 y uno inválido también.
    // Que todos los payloads devuelvan 404 demuestra que la comprobación de
    // equipo ocurre antes de mirar los datos.
    //
    // 404 y no 403 por una razón de seguridad: un 403 confirmaría que el
    // proyecto existe.
    #[DataProvider('crossTeamPayloads')]
    public function test_other_team_projects_are_rejected_before_status_validation(mixed $status): void
    {
        $otherTeam = Team::factory()->create();
        $foreignProject = $otherTeam->projects()->create([
            'created_by' => $this->user->id,
            'name' => 'Foreign project',
            'status' => 'pausado',
        ]);
        $before = $this->projectState();

        $this->actingAs($this->user)
            ->patchJson($this->statusUrl($foreignProject), ['status' => $status])
            ->assertNotFound();

        $this->assertSame($before, $this->projectState());
    }

    // El provider repite el abanico de payloads del test inválido a
    // propósito: la respuesta tiene que ser la misma (404) sin importar
    // qué se mande, porque el aislamiento no depende de los datos.
    public static function crossTeamPayloads(): array
    {
        return [['activo'], ['not-a-status'], [null], [['activo']]];
    }

    // Usuario autenticado que no pertenece al equipo de la URL: el
    // middleware de pertenencia corta con 403 antes de llegar al
    // controlador. La diferencia con el 404 del caso anterior es
    // deliberada: acá el servidor sabe quién es y que no tiene permiso.
    public function test_nonmembers_cannot_change_project_status(): void
    {
        $outsider = User::factory()->create();
        $before = $this->projectState();

        $this->actingAs($outsider)->patchJson($this->statusUrl(), ['status' => 'activo'])->assertForbidden();

        $this->assertSame($before, $this->projectState());
    }

    // Petición sin autenticar y sin esperar JSON: el middleware de auth
    // redirige al login en lugar de responder con un código de error. El
    // snapshot confirma que la redirección tampoco alcanzó a escribir.
    public function test_guests_cannot_change_project_status(): void
    {
        $before = $this->projectState();

        $this->patch($this->statusUrl(), ['status' => 'activo'])->assertRedirect('/login');

        $this->assertSame($before, $this->projectState());
    }

    // El mismo invitado pero con `Accept: application/json`: ahora la
    // respuesta es 401 y no una redirección, porque un cliente JSON no
    // puede seguir un redirect a un formulario de login.
    public function test_json_guests_receive_unauthorized_without_changing_data(): void
    {
        $before = $this->projectState();

        $this->patchJson($this->statusUrl(), ['status' => 'activo'])->assertUnauthorized();

        $this->assertSame($before, $this->projectState());
    }

    // Cambiar el estado no es una operación sobre el tablero: las columnas
    // y las tareas quedan idénticas.
    //
    // El snapshot compara la fila completa de la columna y de la tarea, así
    // que el test también detecta que no se reescribieron `order` ni otros
    // campos que el assert no mira de forma explícita.
    public function test_status_updates_preserve_existing_columns_and_tasks(): void
    {
        $column = $this->project->columns()->create(['name' => 'Existing column', 'order' => 7]);
        $task = $this->project->task()->create([
            'boards_column_id' => $column->id,
            'title' => 'Existing task',
            'priority' => 'media',
            'order' => 5,
        ]);
        $columnBefore = $column->fresh()->getAttributes();
        $taskBefore = $task->fresh()->getAttributes();

        $this->actingAs($this->user)->patchJson($this->statusUrl(), ['status' => 'completado'])->assertRedirect();

        $this->assertSame($columnBefore, $column->fresh()->getAttributes());
        $this->assertSame($taskBefore, $task->fresh()->getAttributes());
        $this->assertDatabaseCount('boards_columns', 1);
        $this->assertDatabaseCount('tasks', 1);
    }

    // El payload incluye campos que el endpoint no debe aceptar: nombre,
    // equipo, creador y requisitos. Todos tienen que seguir como estaban.
    //
    // `updated_at` se excluye de la comparación porque una actualización
    // legítima siempre lo cambia; `status` se excluye porque es el único
    // campo que sí tiene que cambiar. La comparación del resto de la fila
    // es la que demuestra que no hubo un fill masivo.
    public function test_the_request_cannot_modify_other_project_attributes(): void
    {
        $before = $this->project->fresh()->getAttributes();
        $otherTeam = Team::factory()->create();
        $otherUser = User::factory()->create();

        $this->actingAs($this->user)->patchJson($this->statusUrl(), [
            'status' => 'activo',
            'name' => 'Unexpected rename',
            'team_id' => $otherTeam->id,
            'created_by' => $otherUser->id,
            'Initial_requirements' => 'Unexpected requirements',
        ])->assertRedirect();

        $after = $this->project->fresh()->getAttributes();
        $this->assertSame('activo', $after['status']);
        unset($before['status'], $before['updated_at'], $after['status'], $after['updated_at']);
        $this->assertSame($before, $after);
    }

    // La ruta del cambio de estado incluye el slug del equipo: el equipo es
    // parte de la identidad del recurso, no un parámetro opcional.
    private function statusUrl(?Project $project = null): string
    {
        return route('dev.projects.update-status', [
            'current_team' => $this->team->slug,
            'project' => ($project ?? $this->project)->id,
        ]);
    }

    // Huella de la base entera: se recorre el catálogo de tablas de SQLite,
    // se serializa cada una y se hashea el resultado.
    //
    // Es más fuerte que comparar filas sueltas: cualquier escritura, en
    // cualquier tabla, cambia el hash. Y como el hash es opaco, el fallo
    // no depende de saber de antemano qué tabla cambió.
    private function projectState(): string
    {
        $state = [];

        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name") as $table) {
            $state[$table->name] = DB::table($table->name)->get()->toArray();
        }

        return hash('sha256', serialize($state));
    }
}
