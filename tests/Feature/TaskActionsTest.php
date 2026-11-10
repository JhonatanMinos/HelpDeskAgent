<?php

namespace Tests\Feature;

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Acciones sobre una tarea del tablero: editar, archivar, restaurar y
 * eliminar.
 *
 * El archivo agrupa las cuatro mutaciones que se apoyan en la misma tarea y
 * que comparten una idea central: la tarea tiene un ciclo de vida reversible
 * y, salvo el borrado explícito, cada acción es idempotente.
 *
 * Lo que hay que llevarse:
 *
 *   - El endpoint de edición es un REEMPLAZO de los campos editables, no un
 *     parche. Lo que no se manda queda en null y lo que se manda pero no es
 *     editable (proyecto, columna, posición, archivado) se ignora.
 *   - Archivar no borra ni desordena: la tarea conserva su columna, su
 *     posición y todos sus datos, y el tablero la esconde en una lista
 *     aparte. Restaurar la devuelve exactamente al mismo lugar.
 *   - La concurrencia del tablero no se resuelve con bloqueos sino con un
 *     contador de revisión (`board_revision`): cada escritura incrementa el
 *     contador y cada movimiento declara la revisión sobre la que se hizo.
 *     Una tarea archivada es, para efectos del tablero, una vista vieja.
 *
 * Invariantes que este archivo fija:
 *
 *   1. Solo cinco campos son editables; posición, columna, proyecto y estado
 *      de archivado quedan fuera del alcance de la edición.
 *   2. Omitir un campo opcional lo limpia: la edición reemplaza.
 *   3. Archivar y restaurar son reversibles e idempotentes, y una tarea
 *      archivada no se puede mover ni incluir en un reordenamiento.
 *   4. Toda acción está acotada al equipo de la ruta: una tarea ajena da
 *      404, un no miembro da 403 y un invitado da 401, siempre sin escribir.
 */
class TaskActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Project $project;

    private Task $task;

    // Mundo común: un miembro del equipo, un proyecto con su tablero de
    // cuatro columnas por defecto y una tarea ya ubicada en la primera
    // columna. `switchTeam` importa porque las rutas están acotadas al
    // equipo activo del usuario.
    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->team = Team::factory()->create();
        $this->team->members()->attach($this->user, ['role' => TeamRole::Member->value]);
        $this->user->switchTeam($this->team);
        $this->project = $this->team->projects()->create(['created_by' => $this->user->id, 'name' => 'Local project']);
        $this->project->seedDefaultColumns();
        $this->task = $this->project->task()->create([
            'boards_column_id' => $this->project->columns()->first()->id,
            'title' => 'Original task', 'description' => 'Keep details', 'priority' => 'media',
            'assigned_to' => $this->user->id, 'limit_date' => '2020-01-01', 'order' => 3,
        ]);
    }

    // El payload manda a propósito los cuatro campos que la edición no
    // debe tocar: proyecto, columna, posición y estado de archivado. Que
    // sigan con su valor original es lo que demuestra que el controlador
    // no hace un fill masivo de la fila.
    //
    // `archived_at` es el más delicado: enviarlo pondría la tarea fuera del
    // tablero sin pasar por la acción de archivar, que es la que mantiene
    // el contador de revisión del tablero al día.
    //
    // Los asserts de arriba comprueban los tres campos editables que
    // cambian; el bucle de abajo exige que los otros seis seguieran igual:
    // cuatro intocables y dos editables que se reenviaron con el mismo
    // valor.
    public function test_members_can_edit_metadata_without_changing_project_column_order_or_archive_state(): void
    {
        $before = $this->task->fresh()->getAttributes();
        $this->actingAs($this->user)->patchJson($this->url(), [
            ...$this->payload(), 'title' => 'Edited task', 'description' => 'Updated details', 'priority' => 'alta',
            'project_id' => 999, 'boards_column_id' => 999, 'order' => 100, 'archived_at' => now()->toISOString(),
        ])->assertRedirect($this->boardUrl())->assertSessionHas('success', 'Tarea actualizada.');
        $after = $this->task->fresh()->getAttributes();
        $this->assertSame('Edited task', $after['title']);
        $this->assertSame('Updated details', $after['description']);
        $this->assertSame('alta', $after['priority']);
        foreach (['project_id', 'boards_column_id', 'order', 'archived_at', 'assigned_to', 'limit_date'] as $field) {
            $this->assertSame($before[$field], $after[$field]);
        }
    }

    // Null explícito limpia el campo, y el responsable tiene que ser
    // miembro del equipo de la tarea: la regla de validación existe contra
    // la tabla `team_members`, no contra la de usuarios.
    //
    // El segundo request desasigna al responsable para probar que la
    // asignación también se puede deshacer, no solo dejar.
    public function test_optional_fields_can_be_cleared_and_a_teammate_can_be_assigned(): void
    {
        $member = User::factory()->create();
        $this->team->members()->attach($member, ['role' => TeamRole::Member->value]);
        $this->actingAs($this->user)->patchJson($this->url(), [
            ...$this->payload(), 'description' => null, 'due_date' => null, 'assigned_to' => $member->id,
        ])->assertRedirect($this->boardUrl());
        $this->assertDatabaseHas('tasks', ['id' => $this->task->id, 'description' => null, 'limit_date' => null, 'assigned_to' => $member->id]);
        $this->patchJson($this->url(), [...$this->payload(), 'assigned_to' => null])->assertRedirect($this->boardUrl());
        $this->assertDatabaseHas('tasks', ['id' => $this->task->id, 'assigned_to' => null]);
    }

    // Cada fila del provider rompe una regla distinta y el snapshot de la
    // tabla `tasks` compara antes y después: la validación tiene que
    // rechazar ANTES de escribir. Si escribiera y validara después, el
    // estado cambiaría y el test caería.
    #[DataProvider('invalidMetadata')]
    public function test_invalid_edits_leave_all_task_data_unchanged(array $values, string $field): void
    {
        $before = $this->state();
        $this->actingAs($this->user)->patchJson($this->url(), [...$this->payload(), ...$values])
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame($before, $this->state());
    }

    // El provider enumera las reglas de `TaskFields::rules()`: obligatoriedad
    // y largo del título, tipo de la descripción, catálogo de prioridad,
    // formato de fecha y responsable dentro del equipo.
    public static function invalidMetadata(): array
    {
        return [
            [['title' => ''], 'title'],
            [['title' => str_repeat('x', 256)], 'title'],
            [['description' => ['invalid']], 'description'],
            [['priority' => 'urgent'], 'priority'],
            [['due_date' => 'invalid'], 'due_date'],
            [['assigned_to' => 999999], 'assigned_to'],
        ];
    }

    // Un usuario que existe pero que no está en el equipo de la tarea no
    // puede ser responsable. El 422 (y no un 403) encaja con el resto de
    // la validación: es un dato que no pasa la regla, no un permiso que se
    // niegue.
    //
    // Asignar a alguien de otro equipo expondría su nombre y su carga de
    // trabajo en un tablero al que no pertenece.
    public function test_assignees_from_other_teams_are_rejected_without_writes(): void
    {
        $outsider = User::factory()->create();
        $before = $this->state();
        $this->actingAs($this->user)->patchJson($this->url(), [...$this->payload(), 'assigned_to' => $outsider->id])
            ->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
        $this->assertSame($before, $this->state());
    }

    // El assert compara el array COMPLETO de errores, no solo que exista la
    // clave: el frontend los muestra en el orden en que llegan, así que el
    // orden de los campos es parte del contrato.
    //
    // Nótese el mensaje de `assigned_to`: en la actualización la primera
    // regla que se evalúa es `integer`, y por eso el error esperado habla
    // del tipo y no de la existencia del responsable.
    public function test_edit_reports_validation_errors_in_field_and_rule_order(): void
    {
        $before = $this->state();
        $this->actingAs($this->user)->patchJson($this->url(), [
            'title' => '', 'description' => [], 'priority' => 'urgent', 'due_date' => 'invalid', 'assigned_to' => 'invalid',
        ])->assertUnprocessable()->assertJsonPath('errors', [
            'title' => ['The title field is required.'],
            'description' => ['The description field must be a string.'],
            'priority' => ['The selected priority is invalid.'],
            'due_date' => ['The due date field must be a valid date.'],
            'assigned_to' => ['The assigned to field must be an integer.'],
        ]);
        $this->assertSame($before, $this->state());
    }

    // Solo se mandan título y prioridad, y los campos opcionales quedan en
    // null. Esta es la diferencia entre un endpoint de reemplazo y uno de
    // parche: la edición no conserva lo que el request dejó de mencionar.
    //
    // Es la contraparte del test anterior: allá se limpia con un null
    // explícito, acá por omisión, y las dos formas tienen que llevar al
    // mismo resultado.
    public function test_omitting_optional_fields_clears_them_on_edit(): void
    {
        $this->actingAs($this->user)->patchJson($this->url(), ['title' => 'Edited', 'priority' => 'alta'])
            ->assertRedirect($this->boardUrl());
        $this->assertDatabaseHas('tasks', ['id' => $this->task->id, 'description' => null, 'limit_date' => null, 'assigned_to' => null]);
    }

    // El ciclo de vida de la tarea: archivar la saca del tablero sin
    // borrarla, y restaurarla la devuelve al mismo lugar.
    //
    // El assert de props de Inertia es el que muestra el contrato de
    // visibilidad: la tarea desaparece de `columns` y aparece en
    // `archivedTasks`. Al restaurar, el intercambio es completo.
    //
    // La comparación de atributos descarta `archived_at` y `updated_at` (los
    // dos campos que el archivado sí tiene que cambiar) y exige que TODO
    // lo demás siga igual: columna, posición, título, responsable.
    public function test_archive_hides_a_task_without_deleting_it_and_restore_returns_it_to_its_column(): void
    {
        $before = $this->task->fresh()->getAttributes();
        $this->actingAs($this->user)->patchJson($this->url('archive'))
            ->assertRedirect($this->boardUrl())->assertSessionHas('success', 'Tarea archivada.');
        $this->assertNotNull($this->task->fresh()->archived_at);
        $this->get($this->boardUrl())->assertInertia(fn (Assert $page) => $page
            ->component('projects/show')->has('columns.0.tasks', 0)->has('archivedTasks', 1)
            ->where('archivedTasks.0.id', $this->task->id));
        $archived = $this->task->fresh()->getAttributes();
        unset($archived['archived_at'], $archived['updated_at']);
        $expected = $before;
        unset($expected['archived_at'], $expected['updated_at']);
        $this->assertSame($expected, $archived);
        $this->patchJson($this->url('restore'))->assertRedirect($this->boardUrl())->assertSessionHas('success', 'Tarea restaurada.');
        $this->assertNull($this->task->fresh()->archived_at);
        $this->get($this->boardUrl())->assertInertia(fn (Assert $page) => $page
            ->has('columns.0.tasks', 1)->where('columns.0.tasks.0.id', $this->task->id)->has('archivedTasks', 0));
        foreach (['project_id', 'boards_column_id', 'order', 'title', 'description', 'priority', 'limit_date', 'assigned_to'] as $field) {
            $this->assertSame($before[$field], $this->task->fresh()->getAttributes()[$field]);
        }
    }

    // Archivar dos veces y restaurar dos veces tiene que ser inocuo. La
    // clave está en el salto de tiempo: si el segundo archivado volviera a
    // escribir `archived_at`, la marca de tiempo cambiaría y el snapshot lo
    // detectaría. El salto convierte "no cambió" en una afirmación con
    // contenido.
    //
    // En el controlador esto se resuelve filtrando por `whereNull` y
    // `whereNotNull`: la segunda escritura no tiene a quién aplicarse.
    public function test_archive_and_restore_are_idempotent(): void
    {
        $this->actingAs($this->user)->patchJson($this->url('archive'))->assertRedirect();
        $before = $this->state();
        $this->travel(2)->minutes();
        $this->patchJson($this->url('archive'))->assertRedirect();
        $this->assertSame($before, $this->state());
        $this->patchJson($this->url('restore'))->assertRedirect();
        $before = $this->state();
        $this->travel(2)->minutes();
        $this->patchJson($this->url('restore'))->assertRedirect();
        $this->assertSame($before, $this->state());
    }

    // Dos rechazos distintos, en el mismo test y con el mismo snapshot:
    //
    //   - Mover la tarea archivada falla con `board_revision`. El
    //     controlador detecta la tarea archivada ANTES de validar y usa ese
    //     error como señal genérica de "tu vista del tablero está vieja";
    //     además la revisión que se manda (0) ya quedó atrás, porque al
    //     archivar el tablero avanzó a 1.
    //   - Incluir la tarea archivada en el reordenamiento de una tarea
    //     activa falla en `ordered_task_ids.1`. Acá la revisión que se manda
    //     es la correcta, así que el error no es de concurrencia sino de
    //     contenido: la regla de existencia ignora las tareas archivadas y
    //     el índice del error señala cuál de las ids falló.
    //
    // El snapshot final confirma que ninguno de los dos rechazos dejó
    // escrituras en la tabla de tareas.
    public function test_archived_tasks_cannot_be_moved_or_included_in_active_task_reordering(): void
    {
        $active = $this->project->task()->create(['boards_column_id' => $this->task->boards_column_id, 'title' => 'Active task']);
        $this->actingAs($this->user)->patchJson($this->url('archive'))->assertRedirect();
        $before = $this->state();
        $this->patchJson($this->url('move'), ['boards_column_id' => $this->task->boards_column_id, 'ordered_task_ids' => [$this->task->id], 'board_revision' => 0])->assertUnprocessable()->assertJsonValidationErrors('board_revision');
        $this->patchJson($this->url('move', $active), ['boards_column_id' => $active->boards_column_id, 'ordered_task_ids' => [$active->id, $this->task->id], 'board_revision' => 1])->assertUnprocessable()->assertJsonValidationErrors('ordered_task_ids.1');
        $this->assertSame($before, $this->state());
    }

    // Borrar es la única acción definitiva del ciclo de vida: desaparece la
    // fila y nada más se mueve. La tarea vecina conserva sus atributos y el
    // proyecto sobrevive con su tablero de cuatro columnas.
    //
    // El provider corre el mismo escenario con la tarea archivada y activa:
    // el borrado tiene que comportarse igual en los dos casos, porque desde
    // la lista de archivados también se puede eliminar.
    #[DataProvider('archiveStates')]
    public function test_deletion_removes_only_the_selected_task(bool $archived): void
    {
        $other = $this->project->task()->create(['boards_column_id' => $this->task->boards_column_id, 'title' => 'Keep task', 'order' => 5]);
        $otherBefore = $other->fresh()->getAttributes();
        $this->actingAs($this->user);
        if ($archived) {
            $this->patchJson($this->url('archive'))->assertRedirect();
        }
        $this->deleteJson($this->url())->assertRedirect($this->boardUrl())->assertSessionHas('success', 'Tarea eliminada.');
        $this->assertDatabaseMissing('tasks', ['id' => $this->task->id]);
        $this->assertSame($otherBefore, $other->fresh()->getAttributes());
        $this->assertDatabaseHas('projects', ['id' => $this->project->id]);
        $this->assertDatabaseCount('boards_columns', 4);
    }

    // Las dos variantes del escenario: la tarea visible en el tablero y la
    // que ya está archivada.
    public static function archiveStates(): array
    {
        return [[false], [true]];
    }

    // Las cuatro acciones (editar, archivar, restaurar, eliminar) con tres
    // rechazos distintos:
    //
    //   - invitado → 401 (falta autenticación);
    //   - tarea de otro equipo → 404 (el servidor no confirma que exista);
    //   - autenticado fuera del equipo → 403 (no tiene permiso).
    //
    // `auth()->forgetGuards()` entre iteraciones es lo que hace posible el
    // bucle: sin él, el usuario autenticado de una vuelta seguiría en la
    // sesión de la siguiente y el caso de invitado no se probaría de verdad.
    //
    // El snapshot final cubre las cuatro acciones: ninguna dejó escrituras.
    public function test_all_actions_reject_foreign_tasks_nonmembers_and_guests_without_writes(): void
    {
        $foreign = Team::factory()->create()->projects()->create(['created_by' => $this->user->id, 'name' => 'Foreign']);
        $column = $foreign->columns()->create(['name' => 'Private']);
        $task = $foreign->task()->create(['boards_column_id' => $column->id, 'title' => 'Private task']);
        $before = $this->state();
        foreach ([['PATCH', ''], ['PATCH', 'archive'], ['PATCH', 'restore'], ['DELETE', '']] as [$method, $suffix]) {
            $this->json($method, $this->url($suffix), [])->assertUnauthorized();
            $this->actingAs($this->user)->json($method, $this->url($suffix, $task), [])->assertNotFound();
            $this->actingAs(User::factory()->create())->json($method, $this->url($suffix), [])->assertForbidden();
            auth()->forgetGuards();
        }
        $this->assertSame($before, $this->state());
    }

    // Payload base de la edición: los cinco campos editables con valores
    // válidos. Los tests que necesitan algo distinto sobrescriben solo lo
    // que les importa y heredan el resto de esta base.
    private function payload(): array
    {
        return ['title' => 'Original task', 'description' => 'Keep details', 'priority' => 'media', 'due_date' => '2020-01-01', 'assigned_to' => $this->user->id];
    }

    // La URL de la tarea incluye el sufijo de la acción (`archive`,
    // `restore`, `move`); el sufijo vacío es la edición, y el borrado usa la
    // misma URL con otro verbo HTTP.
    private function url(string $suffix = '', ?Task $task = null): string
    {
        return '/'.$this->team->slug.'/dev/tasks/'.($task ?? $this->task)->id.($suffix ? '/'.$suffix : '');
    }

    // URL del tablero, el destino al que vuelve cualquier acción sobre una
    // tarea.
    private function boardUrl(): string
    {
        return '/'.$this->team->slug.'/dev/projects/'.$this->project->id;
    }

    // Foto de la tabla `tasks` serializada y ordenada por id. El orden
    // explícito evita que el motor devuelva las filas en otro orden y
    // genere un falso negativo.
    private function state(): string
    {
        return DB::table('tasks')->orderBy('id')->get()->toJson();
    }
}
