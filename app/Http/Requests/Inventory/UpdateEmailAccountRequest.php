<?php

namespace App\Http\Requests\Inventory;

use App\Models\EmailAccount;
use App\Models\Team;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Exists;

class UpdateEmailAccountRequest extends FormRequest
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

        $routeAccount = $this->route('emailAccount');
        $account = $routeAccount instanceof EmailAccount ? $routeAccount : null;

        // El 404 se responde antes de validar: una cuenta de otro equipo no
        // debe distinguirse de una que no existe, ni siquiera por la forma del
        // error de validación.
        if ($account instanceof EmailAccount) {
            abort_unless($account->team_id === $team->id, 404);
        }

        return InventoryRules::forEmailAccount(
            $team,
            true,
            $this->effectiveType($account),
            $this->effectiveOwnerId($account),
            $account?->id,
        );
    }

    /**
     * Tipo efectivo de la cuenta: el del payload o, si no viene, el que ya tenía.
     */
    protected function effectiveType(?EmailAccount $account): ?string
    {
        $type = $this->input('type');

        if (is_string($type) && $type !== '') {
            return $type;
        }

        return $account?->type->value;
    }

    /**
     * Dueño efectivo de la cuenta: el del payload o, si no viene, el que ya tenía.
     */
    protected function effectiveOwnerId(?EmailAccount $account): ?int
    {
        if ($this->has('employee_id')) {
            $value = $this->input('employee_id');

            return $value === null || $value === '' ? null : (int) $value;
        }

        return $account?->employee_id;
    }
}
