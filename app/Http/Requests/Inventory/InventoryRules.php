<?php

namespace App\Http\Requests\Inventory;

use App\Enums\ComputerAssetStatus;
use App\Enums\EmailAccountType;
use App\Models\Team;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Reglas compartidas de los tres recursos del eje de inventario.
 *
 * El eje se apoya en una sola garantía: ninguna referencia cruzada sale del
 * equipo de la URL. Un empleado, una sucursal o una cuenta de correo de otro
 * equipo se validan igual que si no existieran, y por eso la comprobación
 * vive en la regla —`Rule::exists(...)->where('team_id', ...)`— y no en la
 * consulta que la aplicación decide devolver.
 *
 * Las reglas cruzadas —el estado de un equipo y su responsable, el tipo de una
 * cuenta y su dueño— se escriben sobre el atributo que las dispara: una regla
 * condicional para el campo que falta y un closure para el campo que sobra.
 * La solicitud les pasa el valor efectivo de cada uno: lo que se envió o, en
 * una edición parcial, lo que ya tenía el registro.
 */
class InventoryRules
{
    /**
     * Mensajes propios de las reglas cruzadas del eje.
     *
     * Las reglas de Laravel que no dependen del dominio —`exists`, `unique`,
     * `in`— hablan en el idioma por defecto de la aplicación. Las que sí
     * dependen del dominio —un equipo asignado sin responsable, una cuenta
     * corporativa sin dueño— tienen su propio texto, en el mismo idioma que
     * el resto de los mensajes de la aplicación.
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'assigned_employee_id.required' => 'Un equipo asignado debe tener un responsable.',
            'employee_id.required' => 'Una cuenta corporativa o un alias deben tener un responsable.',
        ];
    }

    /**
     * Reglas de un equipo de cómputo.
     *
     * @param  string|null  $effectiveStatus  Estado efectivo: el del payload o, en una edición parcial, el que ya tenía el equipo.
     * @param  int|null  $effectiveAssigneeId  Responsable efectivo: el del payload o, en una edición parcial, el que ya tenía el equipo.
     * @return array<string, list<string|Closure|Exists>>
     */
    public static function forComputerAsset(Team $team, bool $update, ?string $effectiveStatus = null, ?int $effectiveAssigneeId = null): array
    {
        $teamId = $team->id;
        $required = $update ? ['sometimes', 'required'] : ['required'];

        return [
            'type' => [...$required, 'in:laptop,desktop,server,monitor,printer,other'],
            'status' => [...$required, 'in:available,assigned,maintenance,retired'],
            'store_id' => [
                'nullable',
                Rule::exists('stores', 'id')->where(fn ($query) => $teamId ? $query->where('team_id', $teamId) : $query),
            ],
            'assigned_employee_id' => [
                'nullable',
                // `assigned` es la respuesta a "¿quién tiene esto ahora?": un
                // equipo asignado sin responsable contradice el inventario, y
                // el error se reporta en el campo que falta.
                Rule::requiredIf($effectiveStatus === ComputerAssetStatus::Assigned->value && $effectiveAssigneeId === null),
                Rule::exists('employees', 'id')->where(fn ($query) => $teamId ? $query->where('team_id', $teamId) : $query),
                function (string $attribute, mixed $value, Closure $fail) use ($effectiveStatus): void {
                    // Solo el estado `assigned` admite responsable: un equipo
                    // disponible, en mantenimiento o de baja está en la bodega.
                    if ($value !== null && $effectiveStatus !== ComputerAssetStatus::Assigned->value) {
                        $fail('Un equipo con responsable solo puede estar en estado asignado.');
                    }
                },
            ],
            'brand' => ['nullable', 'string', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'purchased_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ];
    }

    /**
     * Reglas de un empleado del inventario.
     *
     * @param  int|null  $ignoreId  Empleado que se está editando, para no chocar con su propia unicidad.
     * @return array<string, list<string|Closure|Exists>>
     */
    public static function forEmployee(Team $team, bool $update, ?int $ignoreId = null): array
    {
        $teamId = $team->id;
        $required = $update ? ['sometimes', 'required'] : ['required'];

        // El vínculo con una cuenta de la app es único —dos empleados no
        // pueden reclamar la misma cuenta— y la unicidad que declara la
        // migración es global, así que la regla también lo es.
        $uniqueUser = Rule::unique('employees', 'user_id');

        if ($ignoreId !== null) {
            $uniqueUser->ignore($ignoreId);
        }

        return [
            'name' => [...$required, 'string', 'max:255'],
            'job_title' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'user_id' => [
                'nullable',
                'exists:users,id',
                $uniqueUser,
                function (string $attribute, mixed $value, Closure $fail) use ($team): void {
                    if ($value === null) {
                        return;
                    }

                    if (! $team->members()->whereKey($value)->exists()) {
                        $fail('La cuenta vinculada debe pertenecer a un miembro del equipo actual.');
                    }
                },
            ],
            'store_id' => [
                'nullable',
                Rule::exists('stores', 'id')->where(fn ($query) => $teamId ? $query->where('team_id', $teamId) : $query),
            ],
            'notes' => ['nullable', 'string'],
        ];
    }

    /**
     * Reglas de una cuenta de correo corporativo.
     *
     * @param  string|null  $effectiveType  Tipo efectivo: el del payload o, en una edición parcial, el que ya tenía la cuenta.
     * @param  int|null  $effectiveOwnerId  Dueño efectivo: el del payload o, en una edición parcial, el que ya tenía la cuenta.
     * @param  int|null  $ignoreId  Cuenta que se está editando, para no chocar con su propia unicidad.
     * @return array<string, list<string|Closure|Exists>>
     */
    public static function forEmailAccount(Team $team, bool $update, ?string $effectiveType = null, ?int $effectiveOwnerId = null, ?int $ignoreId = null): array
    {
        $teamId = $team->id;
        $required = $update ? ['sometimes', 'required'] : ['required'];

        // La dirección es única por equipo: dos equipos distintos sí pueden
        // tener cada uno su propia cuenta con la misma dirección.
        $uniqueAddress = Rule::unique('email_accounts', 'address')
            ->where(fn ($query) => $teamId ? $query->where('team_id', $teamId) : $query);

        if ($ignoreId !== null) {
            $uniqueAddress->ignore($ignoreId);
        }

        return [
            'address' => [...$required, 'string', 'email', 'max:255', $uniqueAddress],
            'type' => [...$required, 'in:corporate,alias,shared'],
            'status' => [...$required, 'in:active,suspended,retired'],
            'employee_id' => [
                'nullable',
                // `corporate` y `alias` pertenecen a una persona concreta: el
                // error se reporta en el campo que falta. Un buzón `shared`
                // puede no tener dueño, y también puede tenerlo.
                Rule::requiredIf($effectiveType !== null && $effectiveType !== EmailAccountType::Shared->value && $effectiveOwnerId === null),
                Rule::exists('employees', 'id')->where(fn ($query) => $teamId ? $query->where('team_id', $teamId) : $query),
            ],
            'notes' => ['nullable', 'string'],
        ];
    }
}
