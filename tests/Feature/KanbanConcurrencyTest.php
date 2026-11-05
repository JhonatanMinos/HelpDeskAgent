<?php

namespace Tests\Feature;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Services\BoardRevision;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDO;
use Tests\TestCase;

class KanbanConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_reader_blocking_commit_rejects_move_and_leaves_connection_reusable(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'kanban-reader-');
        $original = DB::getDefaultConnection();
        config(['database.connections.kanban_reader' => [
            'driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        $reader = new PDO('sqlite:'.$path);
        $reader->exec('PRAGMA journal_mode = DELETE');
        $reader->exec('CREATE TABLE projects (id INTEGER PRIMARY KEY, board_revision INTEGER NOT NULL)');
        $reader->exec('CREATE TABLE moves (id INTEGER PRIMARY KEY)');
        $reader->exec('INSERT INTO projects VALUES (1, 0)');
        DB::setDefaultConnection('kanban_reader');

        try {
            $connection = DB::connection();
            $connection->statement('PRAGMA busy_timeout = 1234');
            $reader->beginTransaction();
            $this->assertSame(0, (int) $reader->query('SELECT board_revision FROM projects WHERE id = 1')->fetchColumn());
            $callbackRan = false;
            try {
                app(BoardRevision::class)->mutate(1, function () use (&$callbackRan): void {
                    DB::table('moves')->insert(['id' => 1]);
                    $callbackRan = true;
                }, 0);
                $this->fail('The reader should block the move commit.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('board_revision', $exception->errors());
            }
            $this->assertTrue($callbackRan, 'The write must reach commit before contention.');
            $this->assertSame(0, $connection->transactionLevel());
            $this->assertFalse($connection->getPdo()->inTransaction());
            $this->assertSame(1234, (int) $connection->selectOne('PRAGMA busy_timeout')->timeout);
            $reader->commit();
            $this->assertSame(0, (int) $connection->table('projects')->value('board_revision'));
            $this->assertSame(0, $connection->table('moves')->count());
            app(BoardRevision::class)->mutate(1, fn () => DB::table('moves')->insert(['id' => 2]), 0);
            $this->assertSame(1, (int) $connection->table('projects')->value('board_revision'));
            $this->assertSame([2], $connection->table('moves')->pluck('id')->all());
            $unrelated = new \PDOException('unrelated database failure');
            $unrelated->errorInfo = ['HY000', 1, 'unrelated database failure'];
            try {
                app(BoardRevision::class)->mutate(1, function () use ($unrelated): void {
                    throw $unrelated;
                }, 1);
                $this->fail('Unrelated PDO errors must propagate.');
            } catch (\PDOException $exception) {
                $this->assertSame($unrelated, $exception);
            }
            $this->assertSame(1, (int) $connection->table('projects')->value('board_revision'));
            $this->assertSame(0, $connection->transactionLevel());
            $this->assertFalse($connection->getPdo()->inTransaction());
        } finally {
            if ($reader->inTransaction()) {
                $reader->rollBack();
            }
            DB::setDefaultConnection($original);
            DB::purge('kanban_reader');
            $reader = null;
            unlink($path);
        }
    }

    public function test_separate_sqlite_connections_reject_a_contended_move_without_writes(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'kanban-sqlite-');
        $original = DB::getDefaultConnection();
        config(['database.connections.kanban_contention' => [
            'driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        $holder = new PDO('sqlite:'.$path);
        $holder->exec('CREATE TABLE projects (id INTEGER PRIMARY KEY, board_revision INTEGER NOT NULL)');
        $holder->exec('CREATE TABLE moves (id INTEGER PRIMARY KEY)');
        $holder->exec('INSERT INTO projects VALUES (1, 0)');
        DB::setDefaultConnection('kanban_contention');

        try {
            $connection = DB::connection();
            $connection->statement('PRAGMA busy_timeout = 1234');
            $holder->exec('BEGIN IMMEDIATE');
            $holder->exec('UPDATE projects SET board_revision = 1 WHERE id = 1');
            $started = microtime(true);
            try {
                app(BoardRevision::class)->mutate(1, fn () => DB::table('moves')->insert(['id' => 1]), 0);
                $this->fail('The competing move should be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('board_revision', $exception->errors());
            }
            $this->assertLessThan(2, microtime(true) - $started);
            $this->assertSame(1234, (int) $connection->selectOne('PRAGMA busy_timeout')->timeout);
            $holder->exec('COMMIT');
            $this->assertSame(1, (int) $connection->table('projects')->value('board_revision'));
            $this->assertSame(0, $connection->table('moves')->count());
            try {
                app(BoardRevision::class)->mutate(1, fn () => DB::table('moves')->insert(['id' => 1]), 0);
                $this->fail('The stale move should be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('board_revision', $exception->errors());
            }
            app(BoardRevision::class)->mutate(1, fn () => DB::table('moves')->insert(['id' => 1]), 1);
            $this->assertSame(2, (int) $connection->table('projects')->value('board_revision'));
            $this->assertSame(1, $connection->table('moves')->count());
            try {
                app(BoardRevision::class)->mutate(1, fn () => DB::table('missing_table')->insert(['id' => 1]), 2);
                $this->fail('Unrelated SQL errors must not be converted into conflicts.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('missing_table', $exception->getMessage());
            }
            $this->assertSame(2, (int) $connection->table('projects')->value('board_revision'));
        } finally {
            if ($holder->inTransaction()) {
                $holder->exec('ROLLBACK');
            }
            DB::setDefaultConnection($original);
            DB::purge('kanban_contention');
            $holder = null;
            unlink($path);
        }
    }

    public function test_lifecycle_mutations_invalidate_a_previously_read_revision(): void
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
        $project = $team->projects()->create(['created_by' => $user->id, 'name' => 'Board']);
        $project->seedDefaultColumns();
        $column = $project->columns()->first();
        $task = $project->task()->create(['boards_column_id' => $column->id, 'title' => 'Moved']);
        $other = $project->task()->create(['boards_column_id' => $column->id, 'title' => 'Other']);
        $this->actingAs($user);
        $url = fn ($action, $id) => route('dev.tasks.'.$action, ['current_team' => $team->slug, 'task' => $id]);

        foreach (['archive', 'restore'] as $action) {
            $revision = $project->fresh()->board_revision;
            $this->patchJson($url($action, $other->id))->assertRedirect();
            $before = $project->task()->orderBy('id')->get()->toArray();
            $this->patchJson($url('move', $task->id), [
                'boards_column_id' => $column->id, 'ordered_task_ids' => [$task->id], 'board_revision' => $revision,
            ])->assertUnprocessable()->assertJsonValidationErrors('board_revision');
            $this->assertSame($before, $project->task()->orderBy('id')->get()->toArray());
            $this->assertSame($revision + 1, $project->fresh()->board_revision);
        }

        $revision = $project->fresh()->board_revision;
        $this->deleteJson($url('destroy', $other->id))->assertRedirect();
        $this->patchJson($url('move', $task->id), [
            'boards_column_id' => $column->id, 'ordered_task_ids' => [$task->id], 'board_revision' => $revision,
        ])->assertUnprocessable()->assertJsonValidationErrors('board_revision');
        $this->assertSame($revision + 1, $project->fresh()->board_revision);
        $this->patchJson($url('move', $other->id), [
            'boards_column_id' => $column->id, 'ordered_task_ids' => [$other->id], 'board_revision' => $revision,
        ])->assertUnprocessable()->assertJsonValidationErrors('board_revision');
    }

    public function test_stale_order_containing_an_archived_task_reports_revision_conflict(): void
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
        $project = $team->projects()->create(['created_by' => $user->id, 'name' => 'Board']);
        $project->seedDefaultColumns();
        $column = $project->columns()->first();
        $task = $project->task()->create(['boards_column_id' => $column->id, 'title' => 'Moved']);
        $other = $project->task()->create(['boards_column_id' => $column->id, 'title' => 'Other']);
        $this->actingAs($user)->patchJson(route('dev.tasks.archive', ['current_team' => $team->slug, 'task' => $other->id]))->assertRedirect();
        $this->patchJson(route('dev.tasks.move', ['current_team' => $team->slug, 'task' => $task->id]), [
            'boards_column_id' => $column->id, 'ordered_task_ids' => [$task->id, $other->id], 'board_revision' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('board_revision');
        $this->assertSame(1, $project->fresh()->board_revision);
    }
}
