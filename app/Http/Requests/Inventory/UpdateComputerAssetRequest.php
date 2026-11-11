<?php

namespace App\Http\Requests\Inventory;

use App\Models\ComputerAsset;
use App\Models\Team;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Exists;

class UpdateComputerAssetRequest extends FormRequest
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

        $asset = $this->route('computerAsset');

        // El 404 se responde antes de validar: un equipo de otro equipo no
        // debe distinguirse de uno que no existe, ni siquiera por la forma del
        // error de validación.
        if ($asset instanceof ComputerAsset) {
            abort_unless($asset->team_id === $team->id, 404);
        }

        return InventoryRules::forComputerAsset(
            $team,
            true,
            $this->effectiveStatus($asset),
            $this->effectiveAssigneeId($asset),
        );
    }

    /**
     * Estado efectivo del equipo: el del payload o, si no viene, el que ya tenía.
     */
    protected function effectiveStatus(?ComputerAsset $asset): ?string
    {
        $status = $this->input('status');

        if (is_string($status) && $status !== '') {
            return $status;
        }

        return $asset?->status->value;
    }

    /**
     * Responsable efectivo del equipo: el del payload o, si no viene, el que ya tenía.
     */
    protected function effectiveAssigneeId(?ComputerAsset $asset): ?int
    {
        if ($this->has('assigned_employee_id')) {
            $value = $this->input('assigned_employee_id');

            return $value === null || $value === '' ? null : (int) $value;
        }

        return $asset?->assigned_employee_id;
    }
}
