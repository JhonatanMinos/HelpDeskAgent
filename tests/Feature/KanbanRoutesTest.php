<?php

namespace Tests\Feature;

use App\Enums\TeamRole;
use App\Models\BoardColumn;
use App\Models\Project;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use App\Services\BoardRevision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Rutas del tablero kanban (tareas, columnas y movimientos).
 *
 * Este archivo cubre tres contratos distintos del mismo tablero:
 *
 *   1. **Autorización en dos niveles.** El equipo de la URL tiene que coincidir
 *      con el equipo del recurso (403 / 404), y además los recursos relacionados
 *      —columna de destino, tareas del listado ordenado— tienen que pertenecer al
 *      mismo proyecto (422). Son dos rechazos por motivos distintos y con
 *      códigos distintos, y confundirlos es un bug de seguridad.
 *
 *   2. **Protocolo de revisión.** Cada movimiento manda el `board_revision` que
 *      el cliente leyó. Si alguien más escribió en el tablero en el meantime, la
 *      revisión quedó vieja y el movimiento se rechaza con 422 en vez de pisar
 *      el trabajo ajeno. La revisión se consume: no se puede reusar.
 *
 *   3. **Compatibilidad de esquema.** La app tiene que funcionar con y sin la
 *      migración de archivado, así que un test baja la migración y comprueba que
 *      el tablero sigue funcionando en el esquema viejo.
 *
 * La mayoría de los tests terminan con `assertDatabaseHas` sobre el estado
 * esperado: no alcanza con que la respuesta sea 4xx, la fila tiene que quedar
 * exactamente como estaba.
 */
class KanbanRoutesTest extends TestCase
{
    use RefreshDatabase;

    // El equipo de la URL y el recurso no coinciden → 403 y nada escrito.
    public function test_task_creation_is_denied_for_a_project_outside_the_route_team(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $foreignTeam = Team::factory()->create();
        $foreignProject = $this->projectFor($foreignTeam, $user);
        $column = $this->columnFor($foreignProject);

        $response = $this->actingAs($user)->postJson(
            route('dev.tasks.store', ['current_team' => $team->slug, 'project' => $foreignProject->id]),
            $this->taskPayload($column),
        );

        $response->assertForbidden();
        $this->assertDatabaseMissing('tasks', ['title' => 'Protected task']);
    }

    // El equipo es el mismo, pero la columna es de otro proyecto → 422. Ojo con
    // la diferencia: acá el fallo es de datos, no de permisos. La columna existe
    // y es válida, solo que no pertenece al proyecto de la URL.
    public function test_task_creation_rejects_a_column_from_another_project(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $otherProject = $this->projectFor($team, $user);
        $foreignColumn = $this->columnFor($otherProject);

        $response = $this->actingAs($user)->postJson(
            route('dev.tasks.store', ['current_team' => $team->slug, 'project' => $project->id]),
            $this->taskPayload($foreignColumn),
        );

        $response->assertUnprocessable();
        $this->assertDatabaseMissing('tasks', ['title' => 'Protected task']);
    }

    // La contraparte positiva: con una columna del propio proyecto, la creación
    // funciona. Sin este test, una ruta que siempre devolviera 422 pasaría.
    public function test_task_creation_still_works_for_a_column_in_the_project(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $column = $this->columnFor($project);

        $response = $this->actingAs($user)->postJson(
            route('dev.tasks.store', ['current_team' => $team->slug, 'project' => $project->id]),
            $this->taskPayload($column),
        );

        $response->assertRedirect();
        $this->assertDatabaseHas('tasks', [
            'project_id' => $project->id,
            'boards_column_id' => $column->id,
            'title' => 'Protected task',
        ]);
    }

    // Los campos opcionales del formulario del tablero (descripción, fecha,
    // responsable) tienen que persistir tal cual llegan.
    //
    // Detalle: `due_date` se guarda en la columna `limit_date`, y por eso el
    // assert se hace sobre el modelo leído de la base y no sobre el payload.
    // Verificar sobre el modelo es lo que de verdad importa: la base es lo que
    // va a leer el siguiente request.
    public function test_task_creation_persists_the_optional_fields_sent_by_the_board(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $column = $this->columnFor($project);

        $response = $this->actingAs($user)->postJson(
            route('dev.tasks.store', ['current_team' => $team->slug, 'project' => $project->id]),
            [
                ...$this->taskPayload($column),
                'description' => 'Detalle de la tarea',
                'due_date' => '2026-12-31',
                'assigned_to' => $user->id,
            ],
        );

        $response->assertRedirect();
        $this->assertDatabaseHas('tasks', [
            'project_id' => $project->id,
            'description' => 'Detalle de la tarea',
            'assigned_to' => $user->id,
        ]);

        $task = Task::where('project_id', $project->id)->sole();
        $this->assertSame('2026-12-31', $task->limit_date?->toDateString());
    }

    // Asignar la tarea a alguien de otro equipo es un leak de datos: el
    // responsable tiene que ser miembro del equipo de la tarea.
    public function test_task_creation_rejects_an_assignee_outside_the_route_team(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $column = $this->columnFor($project);
        $foreignUser = User::factory()->create();

        $response = $this->actingAs($user)->postJson(
            route('dev.tasks.store', ['current_team' => $team->slug, 'project' => $project->id]),
            [...$this->taskPayload($column), 'assigned_to' => $foreignUser->id],
        );

        $response->assertUnprocessable();
        $this->assertDatabaseMissing('tasks', ['title' => 'Protected task']);
    }

    // El orden de los errores importa para la UI: el frontend los muestra en el
    // orden en que llegan. Por eso el assert compara el array COMPLETO de
    // errores con `assertJsonPath`, y no solo que exista el campo.
    //
    // `assertDatabaseCount('tasks', 0)` cierra el ciclo: una validación que
    // escribe antes de validar dejaría filas.
    public function test_task_creation_reports_validation_errors_in_field_and_rule_order(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);

        $response = $this->actingAs($user)->postJson(
            route('dev.tasks.store', ['current_team' => $team->slug, 'project' => $project->id]),
            ['boards_column_id' => 999999, 'title' => '', 'description' => [], 'priority' => 'urgent', 'due_date' => 'invalid', 'assigned_to' => 'invalid'],
        );

        $response->assertUnprocessable()->assertJsonPath('errors', [
            'boards_column_id' => ['The selected boards column id is invalid.'],
            'title' => ['The title field is required.'],
            'description' => ['The description field must be a string.'],
            'priority' => ['The selected priority is invalid.'],
            'due_date' => ['The due date field must be a valid date.'],
            'assigned_to' => ['The selected assigned to is invalid.'],
        ]);
        $this->assertDatabaseCount('tasks', 0);
    }

    // Mismo aislamiento que en las tareas, aplicado a las columnas: el equipo
    // de la URL no puede crear columnas en un proyecto de otro equipo.
    public function test_column_creation_is_denied_for_a_project_outside_the_route_team(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $foreignTeam = Team::factory()->create();
        $foreignProject = $this->projectFor($foreignTeam, $user);

        $response = $this->actingAs($user)->postJson(
            route('dev.columns.store', ['current_team' => $team->slug, 'project' => $foreignProject->id]),
            ['name' => 'Unauthorized column'],
        );

        $response->assertForbidden();
        $this->assertDatabaseMissing('boards_columns', ['name' => 'Unauthorized column']);
    }

    // La ruta interna de la creación de columnas también tiene que funcionar.
    public function test_column_creation_still_works_for_a_project_in_the_route_team(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);

        $response = $this->actingAs($user)->postJson(
            route('dev.columns.store', ['current_team' => $team->slug, 'project' => $project->id]),
            ['name' => 'Authorized column'],
        );

        $response->assertRedirect();
        $this->assertDatabaseHas('boards_columns', [
            'project_id' => $project->id,
            'name' => 'Authorized column',
        ]);
    }

    // Mover una tarea de otro equipo → 403, y la tarea conserva su columna y
    // su posición. El assert de `order` importa: un movimiento fallido que
    // reescribiera el orden se vería solo comparando la columna.
    public function test_task_move_is_denied_for_a_task_outside_the_route_team(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $foreignTeam = Team::factory()->create();
        $foreignProject = $this->projectFor($foreignTeam, $user);
        $column = $this->columnFor($foreignProject);
        $task = $this->taskFor($foreignProject, $column, 'Foreign task');

        $response = $this->actingAs($user)->patchJson(
            route('dev.tasks.move', ['current_team' => $team->slug, 'task' => $task->id]),
            ['boards_column_id' => $column->id, 'ordered_task_ids' => [$task->id]],
        );

        $response->assertForbidden();
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'boards_column_id' => $column->id,
            'order' => 0,
        ]);
    }

    // La columna de destino tiene que ser del mismo proyecto que la tarea. Si se
    // permitiera, se movería la tarea a un tablero ajeno.
    public function test_task_move_rejects_a_destination_column_from_another_project(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $column = $this->columnFor($project);
        $task = $this->taskFor($project, $column, 'Protected task');
        $otherProject = $this->projectFor($team, $user);
        $foreignColumn = $this->columnFor($otherProject);

        $response = $this->actingAs($user)->patchJson(
            route('dev.tasks.move', ['current_team' => $team->slug, 'task' => $task->id]),
            ['boards_column_id' => $foreignColumn->id, 'ordered_task_ids' => [$task->id]],
        );

        $response->assertUnprocessable();
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'boards_column_id' => $column->id,
            'order' => 0,
        ]);
    }

    // El listado ordenado tampoco puede incluir tareas de otro proyecto: si se
    // aceptara, el cliente podría reordenar columnas ajenas.
    public function test_task_move_rejects_reordering_a_task_from_another_project(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $column = $this->columnFor($project);
        $task = $this->taskFor($project, $column, 'Protected task');
        $otherProject = $this->projectFor($team, $user);
        $otherColumn = $this->columnFor($otherProject);
        $foreignTask = $this->taskFor($otherProject, $otherColumn, 'Other project task');

        $response = $this->actingAs($user)->patchJson(
            route('dev.tasks.move', ['current_team' => $team->slug, 'task' => $task->id]),
            ['boards_column_id' => $column->id, 'ordered_task_ids' => [$task->id, $foreignTask->id]],
        );

        $response->assertUnprocessable();
        $this->assertDatabaseHas('tasks', [
            'id' => $foreignTask->id,
            'boards_column_id' => $otherColumn->id,
            'order' => 0,
        ]);
    }

    // El camino feliz del movimiento: la task pasa a la columna de destino y
    // queda primera, y la task que ya estaba ahí se corre a la segunda posición.
    // Se verifica el `order` de AMBAS, porque reordenar es un efecto de dos
    // filas y basta con que una esté mal para que el tablero quede incoherente.
    public function test_task_move_reorders_tasks_within_the_destination_column(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $sourceColumn = $this->columnFor($project, 'Backlog');
        $destinationColumn = $this->columnFor($project, 'In progress');
        $task = $this->taskFor($project, $sourceColumn, 'Moved task');
        $sibling = $this->taskFor($project, $destinationColumn, 'Destination sibling');

        $response = $this->actingAs($user)->patchJson(
            route('dev.tasks.move', ['current_team' => $team->slug, 'task' => $task->id]),
            ['boards_column_id' => $destinationColumn->id, 'ordered_task_ids' => [$task->id, $sibling->id], 'board_revision' => 0],
        );

        $response->assertRedirect();
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'boards_column_id' => $destinationColumn->id, 'order' => 0]);
        $this->assertDatabaseHas('tasks', ['id' => $sibling->id, 'boards_column_id' => $destinationColumn->id, 'order' => 1]);
    }

    // Un movimiento parcial está prohibido: el listado ordenado tiene que
    // incluir TODAS las tasks de la columna de destino. Si se aceptara un
    // listado incompleto, las tasks omitidas quedarían duplicadas o sin orden.
    //
    // `board_revision` intacto al final: una operación rechazada no puede
    // avanzar la revisión del tablero.
    public function test_partial_move_is_rejected_without_changing_tasks(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $source = $this->columnFor($project, 'Source');
        $destination = $this->columnFor($project, 'Destination');
        $task = $this->taskFor($project, $source, 'Moved');
        $sourceSibling = $this->taskFor($project, $source, 'Source sibling');
        $omitted = $this->taskFor($project, $destination, 'Omitted');
        $sourceSibling->update(['order' => 4]);

        $this->actingAs($user)->patchJson(route('dev.tasks.move', ['current_team' => $team->slug, 'task' => $task->id]), [
            'boards_column_id' => $destination->id, 'ordered_task_ids' => [$task->id], 'board_revision' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('ordered_task_ids');

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'boards_column_id' => $source->id, 'order' => 0]);
        $this->assertDatabaseHas('tasks', ['id' => $omitted->id, 'boards_column_id' => $destination->id, 'order' => 0]);
        $this->assertDatabaseHas('tasks', ['id' => $sourceSibling->id, 'boards_column_id' => $source->id, 'order' => 4]);
        $this->assertSame(0, $project->fresh()->board_revision);
    }

    // El caso clásico de conflicto optimistic: el cliente leyó el tablero con
    // revisión 0, mientras tanto alguien creó otra task (revisión 1) y el
    // movimiento del cliente llega con la revisión vieja.
    //
    // El movimiento se rechaza, no se aplica encima. Y la revisión devuelta
    // tiene que ser la nueva (1), para que el frontend recargue el tablero.
    public function test_stale_move_after_task_creation_is_rejected_without_writes(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $source = $this->columnFor($project, 'Source');
        $destination = $this->columnFor($project, 'Destination');
        $task = $this->taskFor($project, $source, 'Moved');
        $this->actingAs($user)->postJson(route('dev.tasks.store', ['current_team' => $team->slug, 'project' => $project->id]), $this->taskPayload($destination))->assertRedirect();
        $before = Task::orderBy('id')->get()->toArray();
        $this->patchJson(route('dev.tasks.move', ['current_team' => $team->slug, 'task' => $task->id]), [
            'boards_column_id' => $destination->id, 'ordered_task_ids' => [$task->id], 'board_revision' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('board_revision');
        $this->assertSame($before, Task::orderBy('id')->get()->toArray());
        $this->assertSame(1, $project->fresh()->board_revision);
        $this->get(route('dev.projects.show', ['current_team' => $team->slug, 'project' => $project->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('project.board_revision', 1)->has('columns.1.tasks', 1));
    }

    // La revisión es obligatoria (sin ella → 422) y es de un solo uso: reenviar
    // la misma revisión después de un movimiento exitoso se rechaza, porque para
    // entonces el tablero ya cambió.
    //
    // Por eso el segundo `patchJson` usa la revisión 0 de nuevo y espera 422.
    public function test_moves_require_revision_and_cannot_reuse_it(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $column = $this->columnFor($project);
        $task = $this->taskFor($project, $column, 'Moved');
        $url = route('dev.tasks.move', ['current_team' => $team->slug, 'task' => $task->id]);
        $payload = ['boards_column_id' => $column->id, 'ordered_task_ids' => [$task->id]];
        $this->actingAs($user)->patchJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('board_revision');
        $this->patchJson($url, [...$payload, 'board_revision' => 0])->assertRedirect();
        $this->patchJson($url, [...$payload, 'board_revision' => 0])->assertUnprocessable()->assertJsonValidationErrors('board_revision');
        $this->assertSame(1, $project->fresh()->board_revision);
    }

    // El snapshot del tablero tiene que ser consistente aunque haya un escritor
    // en paralelo. `DB::listen` engancha un callback a cada consulta ejecutada:
    // la primera vez que se lee `boards_columns` (el comienzo del snapshot) se
    // dispara una escritura concurrente, imitando a otro usuario que mueve una
    // task en ese instante.
    //
    // El resultado esperado no es un error, sino que el snapshot se reintente y
    // devuelva una vista coherente: revisión 1 y la task concurrente visible.
    // Este test es el que define el contrato del retry.
    public function test_board_retries_if_a_writer_commits_during_the_snapshot(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $column = $this->columnFor($project);
        $triggered = false;
        DB::listen(function ($query) use (&$triggered, $project, $column): void {
            if (! $triggered && str_contains(strtolower($query->sql), 'select') && str_contains($query->sql, 'boards_columns')) {
                $triggered = true;
                app(BoardRevision::class)->mutate($project->id, fn () => $project->task()->create([
                    'boards_column_id' => $column->id, 'title' => 'Concurrent task', 'order' => 0,
                ]));
            }
        });

        $this->actingAs($user)->get(route('dev.projects.show', ['current_team' => $team->slug, 'project' => $project->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('project.board_revision', 1)
                ->where('columns.0.tasks.0.title', 'Concurrent task'));
        $this->assertTrue($triggered);
    }

    // Reordenar dentro de la MISMA columna reescribe el orden de todas las tasks
    // involucradas. Los ids llegan como strings porque así los manda el
    // frontend, y el servicio tiene que normalizarlos.
    public function test_same_column_move_reorders_all_tasks(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $column = $this->columnFor($project);
        $task = $this->taskFor($project, $column, 'Moved');
        $sibling = $this->taskFor($project, $column, 'Sibling');
        $omitted = $this->taskFor($project, $column, 'Omitted');
        $omitted->update(['order' => 7]);

        $this->actingAs($user)->patchJson(route('dev.tasks.move', ['current_team' => $team->slug, 'task' => $task->id]), [
            'boards_column_id' => $column->id, 'ordered_task_ids' => [(string) $sibling->id, (string) $task->id, (string) $omitted->id], 'board_revision' => 0,
        ])->assertRedirect();

        $this->assertDatabaseHas('tasks', ['id' => $sibling->id, 'order' => 0]);
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'order' => 1]);
        $this->assertDatabaseHas('tasks', ['id' => $omitted->id, 'order' => 2]);
    }

    // La task que se está moviendo tiene que estar en el listado ordenado. Sin
    // ella, el movimiento sería inconsistente: la task se movería a la columna de
    // destino pero no tendría posición.
    public function test_move_requires_the_moved_task_in_the_ordered_list(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $source = $this->columnFor($project, 'Source');
        $destination = $this->columnFor($project, 'Destination');
        $task = $this->taskFor($project, $source, 'Moved');
        $sibling = $this->taskFor($project, $destination, 'Sibling');

        $this->actingAs($user)->patchJson(route('dev.tasks.move', ['current_team' => $team->slug, 'task' => $task->id]), [
            'boards_column_id' => $destination->id, 'ordered_task_ids' => [$sibling->id], 'board_revision' => 0,
        ])->assertUnprocessable()->assertJsonPath('errors.ordered_task_ids.0', 'The moved task must be included in the ordered task list.');

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'boards_column_id' => $source->id, 'order' => 0]);
    }

    // Las demás tasks del listado tienen que estar YA en la columna de destino.
    // Si se aceptara una task que viene de otra columna, se moverían dos tasks
    // en una sola operación, y el frontend no espera eso.
    public function test_move_rejects_other_tasks_outside_the_destination_column(): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $source = $this->columnFor($project, 'Source');
        $destination = $this->columnFor($project, 'Destination');
        $task = $this->taskFor($project, $source, 'Moved');
        $sibling = $this->taskFor($project, $source, 'Source sibling');

        $this->actingAs($user)->patchJson(route('dev.tasks.move', ['current_team' => $team->slug, 'task' => $task->id]), [
            'boards_column_id' => $destination->id, 'ordered_task_ids' => [$task->id, $sibling->id], 'board_revision' => 0,
        ])->assertUnprocessable()->assertJsonPath('errors.ordered_task_ids.0', 'The ordered tasks must belong to the destination column.');

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'boards_column_id' => $source->id, 'order' => 0]);
        $this->assertDatabaseHas('tasks', ['id' => $sibling->id, 'boards_column_id' => $source->id, 'order' => 0]);
    }

    // La app tiene que funcionar con el esquema viejo (sin la columna
    // `archived_at`). El test baja la migración y comprueba que el tablero
    // sigue andando; el `finally` la vuelve a subir, porque si el assert falla
    // la base quedaría en un estado raro para los tests siguientes.
    public function test_new_task_is_visible_on_its_board_before_the_archive_migration(): void
    {
        $migration = require database_path('migrations/2026_10_29_000001_add_archived_at_to_tasks_table.php');
        $migration->down();
        try {
            $this->assertCreatedTaskAppearsOnBoard(false);
        } finally {
            $migration->up();
        }
    }

    // La misma comprobación, pero con el esquema actual. Ambos tests llaman al
    // mismo helper con un parámetro distinto: eso evita duplicar la lógica y
    // deja claro que la ÚNICA diferencia es la disponibilidad del archivado.
    public function test_new_task_is_visible_on_its_board_after_the_archive_migration(): void
    {
        $this->assertCreatedTaskAppearsOnBoard(true);
    }

    // El escenario completo: crear la task, verla en el tablero, moverla de
    // columna y — solo si el archivado no existe — comprobar que las acciones de
    // archivado fallan con 422 y sin tocar la fila.
    //
    // `taskArchivingAvailable` viaja como prop para que el frontend sepa qué
    // botones mostrar sin tener que adivinarlo.
    private function assertCreatedTaskAppearsOnBoard(bool $archivingAvailable): void
    {
        [$user, $team] = $this->teamWithOwner();
        $project = $this->projectFor($team, $user);
        $column = $this->columnFor($project);
        $board = route('dev.projects.show', ['current_team' => $team->slug, 'project' => $project->id]);
        $this->actingAs($user)->from($board)->post(
            route('dev.tasks.store', ['current_team' => $team->slug, 'project' => $project->id]),
            [...$this->taskPayload($column), 'description' => '', 'due_date' => '', 'assigned_to' => ''],
        )->assertRedirect($board);
        $this->assertDatabaseHas('tasks', ['title' => 'Protected task', 'boards_column_id' => $column->id]);
        $this->get($board)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('projects/show')->has('columns.0.tasks', 1)
            ->where('columns.0.tasks.0.title', 'Protected task')->has('archivedTasks', 0)
            ->where('taskArchivingAvailable', $archivingAvailable));

        $task = Task::where('project_id', $project->id)->firstOrFail();
        $destination = $this->columnFor($project, 'Doing');
        $this->patchJson(route('dev.tasks.move', ['current_team' => $team->slug, 'task' => $task->id]), [
            'boards_column_id' => $destination->id, 'ordered_task_ids' => [$task->id], 'board_revision' => $project->fresh()->board_revision,
        ])->assertRedirect();
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'boards_column_id' => $destination->id]);
        if (! $archivingAvailable) {
            foreach (['archive', 'restore'] as $action) {
                $before = $task->fresh()->getAttributes();
                $this->patchJson(route('dev.tasks.'.$action, ['current_team' => $team->slug, 'task' => $task->id]))
                    ->assertUnprocessable()->assertJsonValidationErrors('task');
                $this->assertSame($before, $task->fresh()->getAttributes());
            }
        }
    }

    // Helper de arranque: un usuario con rol Owner en su propio equipo. Casi
    // todos los tests necesitan exactamente eso, y el Owner es el que puede
    // crear columnas y mover tasks.
    /** @return array{User, Team} */
    private function teamWithOwner(): array
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

        return [$user, $team];
    }

    // Proyecto simple, sin `seedDefaultColumns()`: acá interesa tener un proyecto
    // con una sola columna controlada, no el tablero por defecto.
    private function projectFor(Team $team, User $creator): Project
    {
        return Project::create([
            'team_id' => $team->id,
            'created_by' => $creator->id,
            'name' => 'Project '.uniqid(),
        ]);
    }

    // Columna con nombre parametrizable: los tests que mueven una task entre
    // columnas necesitan distinguir origen y destino.
    private function columnFor(Project $project, string $name = 'Backlog'): BoardColumn
    {
        return BoardColumn::create([
            'project_id' => $project->id,
            'name' => $name,
            'order' => 0,
        ]);
    }

    // Task válida y mínima. Todas arrancan con order 0; los tests que necesitan
    // otra posición la actualizan explícitamente.
    private function taskFor(Project $project, BoardColumn $column, string $title): Task
    {
        return Task::create([
            'project_id' => $project->id,
            'boards_column_id' => $column->id,
            'title' => $title,
            'priority' => 'media',
            'order' => 0,
        ]);
    }

    // Payload mínimo válido de creación. El título 'Protected task' es
    // suficiente para que los asserts por base puedan afirmar que NO existe
    // esa fila cuando la operación debería haber sido rechazada.
    private function taskPayload(BoardColumn $column): array
    {
        return [
            'boards_column_id' => $column->id,
            'title' => 'Protected task',
            'priority' => 'media',
        ];
    }
}
