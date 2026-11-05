<?php

namespace App\Http\Controllers;

use App\Http\Requests\TaskFields;
use App\Models\Task;
use App\Models\Team;
use App\Services\BoardRevision;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Edits, deletes and reversibly archives tasks belonging to the route's team.
 */
class TaskController extends Controller
{
    public function update(Team $current_team, Task $task, Request $request): RedirectResponse
    {
        $this->ensureTeam($current_team, $task);

        $data = $request->validate(TaskFields::rules($current_team, forUpdate: true));

        app(BoardRevision::class)->mutate($task->project_id, fn () => $task->update(TaskFields::attributes($data)));

        return $this->toBoard($current_team, $task, 'Tarea actualizada.');
    }

    public function destroy(Team $current_team, Task $task): RedirectResponse
    {
        $this->ensureTeam($current_team, $task);
        app(BoardRevision::class)->mutate($task->project_id, fn () => $task->delete());

        return $this->toBoard($current_team, $task, 'Tarea eliminada.');
    }

    public function archive(Team $current_team, Task $task): RedirectResponse
    {
        $this->ensureTeam($current_team, $task);
        $this->ensureArchivingAvailable();
        app(BoardRevision::class)->mutate($task->project_id, fn () => Task::whereKey($task->id)->whereNull('archived_at')->update(['archived_at' => now()]));

        return $this->toBoard($current_team, $task, 'Tarea archivada.');
    }

    public function restore(Team $current_team, Task $task): RedirectResponse
    {
        $this->ensureTeam($current_team, $task);
        $this->ensureArchivingAvailable();
        app(BoardRevision::class)->mutate($task->project_id, fn () => Task::whereKey($task->id)->whereNotNull('archived_at')->update(['archived_at' => null]));

        return $this->toBoard($current_team, $task, 'Tarea restaurada.');
    }

    private function ensureArchivingAvailable(): void
    {
        if (! Task::supportsArchiving()) {
            throw ValidationException::withMessages([
                'task' => 'El archivado no está disponible hasta aplicar la migración de tareas.',
            ]);
        }
    }

    private function ensureTeam(Team $team, Task $task): void
    {
        abort_unless($task->project()->where('team_id', $team->id)->exists(), 404);
    }

    private function toBoard(Team $team, Task $task, string $message): RedirectResponse
    {
        return redirect()->route('dev.projects.show', ['current_team' => $team->slug, 'project' => $task->project_id])
            ->with('success', $message);
    }
}
