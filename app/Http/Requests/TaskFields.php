<?php

namespace App\Http\Requests;

use App\Models\Team;
use Illuminate\Validation\Rule;

class TaskFields
{
    public static function rules(Team $team, bool $forUpdate): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'priority' => ['required', $forUpdate ? Rule::in(['baja', 'media', 'alta']) : 'in:baja,media,alta'],
            'due_date' => ['nullable', 'date'],
            'assigned_to' => [
                'nullable',
                ...($forUpdate ? ['integer'] : []),
                Rule::exists('team_members', 'user_id')->where('team_id', $team->id),
            ],
        ];
    }

    public static function attributes(array $data): array
    {
        return [
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'priority' => $data['priority'],
            'limit_date' => $data['due_date'] ?? null,
            'assigned_to' => $data['assigned_to'] ?? null,
        ];
    }
}
