<?php

namespace App\Http\Requests\Inventory;

use App\Models\Team;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Exists;

class StoreComputerAssetRequest extends FormRequest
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

        return InventoryRules::forComputerAsset(
            $team,
            false,
            // Solo un texto puede ser un estado: un valor no escalar (por
            // ejemplo un objeto JSON) debe caer en la regla `in:` y devolver
            // 422, no romper la construcción de las reglas con un TypeError.
            $this->stringInput('status'),
            $this->effectiveAssigneeId(),
        );
    }

    /**
     * Un input de texto del payload, o null si no viene o no es un texto.
     */
    protected function stringInput(string $key): ?string
    {
        $value = $this->input($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Responsable efectivo del equipo: en el alta es el que viene en el payload.
     */
    protected function effectiveAssigneeId(): ?int
    {
        $value = $this->input('assigned_employee_id');

        return $value === null || $value === '' ? null : (int) $value;
    }
}
