<?php

namespace App\Actions;

use App\Models\Task;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MoveKanbanTask
{
    public function execute(Task $task, array $data): void
    {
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

        DB::transaction(function () use ($data, $orderedTaskIds, $task): void {
            $task->update(['boards_column_id' => $data['boards_column_id']]);

            foreach ($orderedTaskIds as $index => $taskId) {
                Task::query()
                    ->where('project_id', $task->project_id)
                    ->where('boards_column_id', $data['boards_column_id'])
                    ->whereKey($taskId)
                    ->update(['order' => $index]);
            }
        });
    }
}
