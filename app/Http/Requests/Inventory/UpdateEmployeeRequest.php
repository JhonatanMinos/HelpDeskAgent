<?php

namespace App\Http\Requests\Inventory;

use App\Models\Employee;
use App\Models\Team;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Exists;

class UpdateEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return InventoryRules::messages();
    }

    /** @return array<string, list<string|\Closure|Exists>> */
    public function rules(): array
    {
        $team = $this->route('current_team');
        abort_unless($team instanceof Team, 404);

        $routeEmployee = $this->route('employee');
        $employee = $routeEmployee instanceof Employee ? $routeEmployee : null;

        // El 404 se responde antes de validar: un empleado de otro equipo no
        // debe distinguirse de uno que no existe, ni siquiera por la forma del
        // error de validación.
        if ($employee instanceof Employee) {
            abort_unless($employee->team_id === $team->id, 404);
        }

        return InventoryRules::forEmployee($team, true, $employee?->id);
    }
}
