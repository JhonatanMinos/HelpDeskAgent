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
            $this->input('status'),
            $this->effectiveAssigneeId(),
        );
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
