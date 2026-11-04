<?php

namespace App\Http\Requests\Tickets;

use App\Models\Team;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class TicketRules
{
    /** @return array<string, list<string|\Closure|Exists>> */
    public static function forTeam(Team $team, bool $update): array
    {
        $teamId = $team->id;
        $required = $update ? ['sometimes', 'required'] : ['required'];

        return [
            'title' => [...$required, 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'category' => [...$required, 'in:red,hardware,software,impresoras,usuarios,seguridad,configuracion'],
            'priority' => [...$required, 'in:baja,media,alta'],
            ...($update ? ['status' => ['sometimes', 'required', 'in:abierto,en_proceso,esperando_cliente,resuelto,cerrado']] : []),
            'store_id' => [
                'nullable',
                Rule::exists('stores', 'id')->where(fn ($query) => $teamId ? $query->where('team_id', $teamId) : $query),
            ],
            'project_id' => [
                'nullable',
                Rule::exists('projects', 'id')->where(fn ($query) => $teamId ? $query->where('team_id', $teamId) : $query),
            ],
            'assigned_to' => [
                'nullable',
                'exists:users,id',
                function ($attribute, $value, $fail) use ($team) {
                    if ($value === null) {
                        return;
                    }

                    if (! $team->members()->whereKey($value)->exists()) {
                        $fail('El usuario asignado debe pertenecer al equipo actual.');
                    }
                },
            ],
            'due_date' => ['nullable', 'date'],
        ];
    }
}
