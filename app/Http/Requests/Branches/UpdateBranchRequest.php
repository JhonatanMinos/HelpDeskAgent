<?php

namespace App\Http\Requests\Branches;

use App\Models\Store;
use App\Models\Team;
use Illuminate\Foundation\Http\FormRequest;

class UpdateBranchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string|object|\Closure>> */
    public function rules(): array
    {
        $team = $this->route('current_team');
        abort_unless($team instanceof Team, 404);

        $routeBranch = $this->route('branch');
        $branch = $routeBranch instanceof Store ? $routeBranch : null;

        // El 404 se responde antes de validar: una sucursal de otro equipo no
        // debe distinguirse de una que no existe, ni siquiera por la forma del
        // error de validación.
        if ($branch instanceof Store) {
            abort_unless($branch->team_id === $team->id, 404);
        }

        return BranchRules::forBranch(true, $branch?->id);
    }
}
