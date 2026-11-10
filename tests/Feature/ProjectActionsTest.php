<?php

namespace Tests\Feature;

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Acciones sobre un proyecto (editar y eliminar).
 *
 * Estos tests cubren tres capas que se mezclan fácil en un CRUD y que acá se
 * mantienen separadas:
 *
 *   1. **Autorización** — quién puede tocar el proyecto (miembro, invitado, ajeno).
 *   2. **Validación** — qué payload es inválido, y el hecho de que un payload
 *      inválido no escriba nada.
 *   3. **Integridad** — qué pasa con los datos relacionados cuando el proyecto
 *      se borra: el tablero propio desaparece, los tickets quedan huérfanos y los
 *      otros proyectos no se tocan.
 *
 * El patrón que se repite: antes de la acción se toma una foto del estado
 * (`state()`, `boardState()`) y después se compara. Es más fuerte que verificar
 * fila por fila, porque detecta CUALQUIER cambio, incluso uno que el test no
 * anticipó.
 */
class ProjectActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Project $project;

    // setUp() corre antes de cada test: arma el mundo común (usuario, equipo,
    // proyecto con columnas y una task) para que cada test se enfoque en su
    // caso y no repita el andamiaje.
    //
    // `switchTeam` importa: las rutas de esta app están acotadas al equipo
    // activo del usuario, así que sin esto el usuario no tendría contexto para
    // resolver el slug del equipo en la URL.
    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->team = Team::factory()->create();
        $this->team->members()->attach($this->user, ['role' => TeamRole::Member->value]);
        $this->user->switchTeam($this->team);
        $this->project = $this->team->projects()->create([
            'created_by' => $this->user->id,
            'name' => 'Existing project',
            'Initial_requirements' => 'Original requirements',
            'estimated_date_delivery' => '2020-01-01',
            'status' => 'pausado',
        ]);
        $this->project->seedDefaultColumns();
        $this->project->task()->create([
            'boards_column_id' => $this->project->columns()->first()->id,
            'title' => 'Existing task',
        ]);
    }

    // Un miembro del equipo (no owner) edita el proyecto. El payload manda
    // campos que NO debe poder cambiar: status, team_id y created_by.
    //
    // La verificación clave es el `assertDatabaseHas`: los tres campos protegidos
    // deben seguir con su valor original. Si el controlador hiciera un fill
    // masivo sin filtrar, el `status` pasaría a 'completado' y el test fallaría.
    // `boardState()` agrega que la edición de metadata no tocó el tablero.
    public function test_members_can_edit_metadata_without_changing_status_ownership_or_board(): void
    {
        $board = $this->boardState();
        $this->actingAs($this->user)->patchJson($this->url(), [
            'name' => 'Renamed project',
            'requirements' => 'Updated requirements',
            'due_date' => '2020-01-01',
            'status' => 'completado',
            'team_id' => 999,
            'created_by' => 999,
        ])->assertRedirect($this->indexUrl())
            ->assertSessionHas('success', 'Proyecto actualizado.');

        $this->assertDatabaseHas('projects', [
            'id' => $this->project->id,
            'name' => 'Renamed project',
            'Initial_requirements' => 'Updated requirements',
            'status' => 'pausado',
            'team_id' => $this->team->id,
            'created_by' => $this->user->id,
        ]);
        $this->assertSame('2020-01-01', $this->project->fresh()->estimated_date_delivery->toDateString());
        $this->assertSame($board, $this->boardState());
    }

    // "Opcional" no significa "inmutable": enviar null debe limpiar el campo.
    // Sin esto, un usuario no podría quitar requirements ni la fecha estimada.
    public function test_optional_metadata_can_be_cleared(): void
    {
        $this->actingAs($this->user)->patchJson($this->url(), [
            'name' => 'Existing project', 'requirements' => null, 'due_date' => null,
        ])->assertRedirect($this->indexUrl());
        $this->assertDatabaseHas('projects', [
            'id' => $this->project->id, 'Initial_requirements' => null, 'estimated_date_delivery' => null,
        ]);
    }

    // Un test, muchas combinaciones de payload inválido. El atributo
    // #[DataProvider] le pasa al test cada fila del provider, así que un payload
    // roto se agrega como una fila y no como un test nuevo.
    //
    // `assertSame($before, $this->state())` es la parte importante: la
    // validación tiene que rechaza ANTES de escribir. Si escribiera primero y
    // validara después, el estado cambiaría y el test caería.
    #[DataProvider('invalidMetadata')]
    public function test_invalid_metadata_is_rejected_without_writes(array $payload, string $field): void
    {
        $before = $this->state();
        $this->actingAs($this->user)->patchJson($this->url(), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame($before, $this->state());
    }

    // El provider devuelve [payload, campo esperado con error]. Cada fila cubre
    // una regla distinta: required, string vacío, largo máximo, tipo array donde
    // se espera string, y fecha inválida.
    public static function invalidMetadata(): array
    {
        return [
            [[], 'name'],
            [['name' => ''], 'name'],
            [['name' => str_repeat('x', 256)], 'name'],
            [['name' => 'Valid', 'requirements' => ['invalid']], 'requirements'],
            [['name' => 'Valid', 'due_date' => 'not-a-date'], 'due_date'],
        ];
    }

    // Borrar un proyecto tiene que arrastrar solo lo suyo: sus columnas y sus
    // tasks desaparecen, el ticket que lo referenciaba queda con project_id en
    // null (no se borra: el ticket sobrevive, queda desvinculado), y el otro
    // proyecto del mismo equipo no se toca.
    //
    // `assertCount(4, $other->columns)` verifica que el otro tablero conservó
    // sus columnas por defecto: es la contraparte de "no toqué nada de otro lado".
    public function test_deletion_removes_only_its_board_and_preserves_linked_tickets(): void
    {
        $other = $this->team->projects()->create(['created_by' => $this->user->id, 'name' => 'Keep']);
        $other->seedDefaultColumns();
        $otherTask = $other->task()->create([
            'boards_column_id' => $other->columns()->first()->id, 'title' => 'Keep task',
        ]);
        $ticket = Ticket::factory()->create([
            'team_id' => $this->team->id, 'created_by' => $this->user->id, 'project_id' => $this->project->id,
        ]);
        $ticketBefore = $ticket->fresh()->getAttributes();
        $otherBefore = $other->fresh()->getAttributes();
        $taskBefore = $otherTask->fresh()->getAttributes();
        $this->actingAs($this->user)->deleteJson($this->url())
            ->assertRedirect($this->indexUrl())->assertSessionHas('success', 'Proyecto eliminado.');
        $this->assertDatabaseMissing('projects', ['id' => $this->project->id]);
        $this->assertDatabaseMissing('boards_columns', ['project_id' => $this->project->id]);
        $this->assertDatabaseMissing('tasks', ['project_id' => $this->project->id]);
        $this->assertSame($otherBefore, $other->fresh()->getAttributes());
        $this->assertSame($taskBefore, $otherTask->fresh()->getAttributes());
        $ticketBefore['project_id'] = null;
        $this->assertSame($ticketBefore, $ticket->fresh()->getAttributes());
        $this->assertCount(4, $other->columns);
    }

    // Un proyecto de otro equipo devuelve 404, no 422. La diferencia importa:
    // 422 significaría "revisa tus datos", o sea que el servidor confirmó que
    // el recurso existe; 404 no confirma nada.
    //
    // Además, el payload va VACÍO a propósito: si la respuesta fuera 422, el
    // fallo vendría de la validación y no del aislamiento. Que sea 404 con un
    // payload vacío demuestra que el aislamiento se aplica antes de validar.
    public function test_cross_team_actions_are_rejected_before_validation_without_writes(): void
    {
        $foreign = Team::factory()->create()->projects()->create([
            'created_by' => $this->user->id, 'name' => 'Foreign project',
        ]);
        $before = $this->state();
        $this->actingAs($this->user)->patchJson($this->url($foreign), [])->assertNotFound();
        $this->actingAs($this->user)->deleteJson($this->url($foreign))->assertNotFound();
        $this->assertSame($before, $this->state());
    }

    // Dos niveles de autorización, dos códigos distintos:
    //   - sin autenticar → 401 (falta la identidad);
    //   - autenticado pero fuera del equipo → 403 (la identidad es válida, el permiso no).
    //
    // En los cuatro casos el estado de la base tiene que quedar intacto.
    public function test_nonmembers_and_guests_cannot_mutate_projects(): void
    {
        $before = $this->state();
        $this->patchJson($this->url(), ['name' => 'No'])->assertUnauthorized();
        $this->deleteJson($this->url())->assertUnauthorized();
        $this->actingAs(User::factory()->create());
        $this->patchJson($this->url(), ['name' => 'No'])->assertForbidden();
        $this->deleteJson($this->url())->assertForbidden();
        $this->assertSame($before, $this->state());
    }

    // Helpers de URL: la ruta siempre incluye el slug del equipo, porque el
    // equipo es parte de la identidad del recurso, no un parámetro opcional.
    private function url(?Project $project = null): string
    {
        return '/'.$this->team->slug.'/dev/projects/'.($project ?? $this->project)->id;
    }

    private function indexUrl(): string
    {
        return '/'.$this->team->slug.'/dev/projects';
    }

    // Foto del tablero (columnas + tasks) serializada a JSON y ordenada por id.
    // Ordenar importa: sin un orden explícito el resultado de la consulta depende
    // del motor y la comparación daría falsos negativos.
    private function boardState(): array
    {
        return array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(), ['boards_columns', 'tasks']);
    }

    // Foto del estado completo: el proyecto más su tablero. Comparar esto contra
    // un snapshot previo cubre "no se escribió nada" de una sola vez.
    private function state(): array
    {
        return [DB::table('projects')->orderBy('id')->get()->toJson(), ...$this->boardState()];
    }
}
