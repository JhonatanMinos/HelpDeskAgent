<?php

namespace App\Http\Controllers;

use App\Actions\MoveKanbanTask;
use App\Http\Requests\TaskFields;
use App\Models\Project;
use App\Models\Task;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * \App\Http\Controllers\KanbanController
 *
 * @description Atiende la creación de tareas y columnas, y el movimiento de tareas entre columnas con validación del contexto del equipo y del proyecto.
 */
class KanbanController extends Controller
{
    public function storeTask(Team $current_team, Project $project, Request $request): RedirectResponse
    {
        abort_unless($project->team_id === $current_team->id, 403);
        $data = $request->validate([
            'boards_column_id' => ['required', Rule::exists('boards_columns', 'id')->where('project_id', $project->id)],
            ...TaskFields::rules($current_team, forUpdate: false),
        ]);

        $maxOrder = Task::where('boards_column_id', $data['boards_column_id'])->max('order') ?? -1;

        $project->task()->create([
            'boards_column_id' => $data['boards_column_id'],
            ...TaskFields::attributes($data),
            'order' => $maxOrder + 1,
        ]);

        return redirect()->back()->with('success', 'Tarea creada.');
    }

    /**
     * Recibe la columna destino y el nuevo orden de TODAS las tarjetas de
     * esa columna tras un drag & drop, y lo persiste en un solo request.
     */
    public function moveTask(Team $current_team, Task $task, Request $request, MoveKanbanTask $moveKanbanTask): RedirectResponse
    {
        abort_unless($task->project()->where('team_id', $current_team->id)->exists(), 403);
        abort_if($task->archived_at !== null, 404);
        $taskRule = Rule::exists('tasks', 'id')->where('project_id', $task->project_id);
        if (Task::supportsArchiving()) {
            $taskRule->whereNull('archived_at');
        }

        $data = $request->validate([
            'boards_column_id' => [
                'required',
                Rule::exists('boards_columns', 'id')->where('project_id', $task->project_id),
            ],
            'ordered_task_ids' => ['required', 'array', 'min:1'],
            'ordered_task_ids.*' => [
                'integer',
                'distinct',
                $taskRule,
            ],
        ]);

        $moveKanbanTask->execute($task, $data);

        return back();
    }

    public function storeColumn(Team $current_team, Project $project, Request $request): RedirectResponse
    {
        abort_unless($project->team_id === $current_team->id, 403);

        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);

        $maxOrder = $project->columns()->max('order') ?? -1;

        $project->columns()->create([...$data, 'order' => $maxOrder + 1]);

        return back();
    }
}
