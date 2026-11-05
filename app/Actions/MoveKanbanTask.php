<?php

namespace App\Actions;

use App\Models\Task;
use App\Services\BoardRevision;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MoveKanbanTask
{
    public function execute(Task $task, array $data): void
    {
        app(BoardRevision::class)->mutate($task->project_id, function () use ($task, $data): void {
            $taskRule = Rule::exists('tasks', 'id')->where('project_id', $task->project_id);
            if (Task::supportsArchiving()) {
                $taskRule->whereNull('archived_at');
            }
            Validator::make($data, [
                'boards_column_id' => [Rule::exists('boards_columns', 'id')->where('project_id', $task->project_id)],
                'ordered_task_ids.*' => [$taskRule],
            ])->validate();

            $orderedTaskIds = array_map('intval', $data['ordered_task_ids']);
            $otherTaskIds = array_diff($orderedTaskIds, [$task->id]);

            if (! in_array($task->id, $orderedTaskIds, true)) {
                throw ValidationException::withMessages([
                    'ordered_task_ids' => 'The moved task must be included in the ordered task list.',
                ]);
            }

            $hasTaskOutsideDestination = Task::query()
                ->where('project_id', $task->project_id)
                ->whereIn('id', $otherTaskIds)
                ->where('boards_column_id', '!=', $data['boards_column_id'])
                ->exists();

            if ($hasTaskOutsideDestination) {
                throw ValidationException::withMessages([
                    'ordered_task_ids' => 'The ordered tasks must belong to the destination column.',
                ]);
            }

            $currentTask = Task::query()->where('project_id', $task->project_id)->whereKey($task->id)->first();
            if (! $currentTask || (Task::supportsArchiving() && $currentTask->archived_at !== null)) {
                throw ValidationException::withMessages(['board_revision' => 'El tablero cambió. Actualízalo e intenta nuevamente.']);
            }

            $destination = Task::query()->where('project_id', $task->project_id)
                ->where('boards_column_id', $data['boards_column_id'])
                ->when(Task::supportsArchiving(), fn ($query) => $query->whereNull('archived_at'))
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
            $expectedIds = array_unique([...$destination, (int) $task->id]);
            sort($expectedIds);
            $submittedIds = $orderedTaskIds;
            sort($submittedIds);
            if ($expectedIds !== $submittedIds) {
                throw ValidationException::withMessages(['ordered_task_ids' => 'The ordered task list must contain every active destination task.']);
            }

            $currentTask->update(['boards_column_id' => $data['boards_column_id']]);

            foreach ($orderedTaskIds as $index => $taskId) {
                Task::query()
                    ->where('project_id', $task->project_id)
                    ->where('boards_column_id', $data['boards_column_id'])
                    ->whereKey($taskId)
                    ->update(['order' => $index]);
            }
        }, (int) $data['board_revision']);
    }
}
