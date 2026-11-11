<?php

namespace App\Services;

use App\Enums\ComputerAssetStatus;
use App\Enums\EmailAccountType;
use App\Models\ComputerAsset;
use App\Models\EmailAccount;
use App\Models\Employee;
use App\Models\Team;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Servicio del eje de inventario: equipos, empleados y cuentas de correo.
 *
 * El servicio es la frontera del dominio del eje: aquí viven las reglas que
 * no dependen del formulario. Las referencias cruzadas se comprueban contra el
 * equipo —no contra la tabla global— y el estado de un equipo y su responsable
 * se validan juntos, de modo que la invariante se sostiene aunque el alta
 * venga de una consola, de un job o de otro servicio.
 *
 * El borrado no propaga en cascada: las claves foráneas de la migración
 * declaran `nullOnDelete`, así que al eliminar un empleado sus referencias
 * —equipos y cuentas de correo— quedan en null y el inventario conserva el
 * histórico de lo que se entregó. El servicio solo borra; la cascada la
 * resuelve el motor.
 */
class InventoryService
{
    /** @param array<string, mixed> $data */
    public function createComputerAsset(Team $team, array $data): ComputerAsset
    {
        $this->validateAssetRelations($team, $data);

        $status = $this->assetStatus($data['status'] ?? null);
        $assigneeId = $data['assigned_employee_id'] ?? null;

        $this->assertAssetConsistency($status, $assigneeId);

        return DB::transaction(fn (): ComputerAsset => ComputerAsset::create([
            ...$data,
            'team_id' => $team->id,
        ]));
    }

    /** @param array<string, mixed> $data */
    public function updateComputerAsset(ComputerAsset $asset, array $data, Team $team): ComputerAsset
    {
        $this->validateAssetRelations($team, $data);

        $status = array_key_exists('status', $data)
            ? $this->assetStatus($data['status'])
            : $asset->status;

        $assigneeId = array_key_exists('assigned_employee_id', $data)
            ? $data['assigned_employee_id']
            : $asset->assigned_employee_id;

        if ($status->requiresAssignee() && $assigneeId === null) {
            throw ValidationException::withMessages([
                'assigned_employee_id' => 'Un equipo asignado debe tener un responsable.',
            ]);
        }

        if (! $status->requiresAssignee() && $assigneeId !== null) {
            if (array_key_exists('assigned_employee_id', $data)) {
                throw ValidationException::withMessages([
                    'assigned_employee_id' => 'Un equipo con responsable solo puede estar en estado asignado.',
                ]);
            }

            // El cambio de estado libera al responsable: el equipo deja de
            // estar en manos de alguien y su referencia queda en null.
            $data['assigned_employee_id'] = null;
        }

        return DB::transaction(function () use ($asset, $data): ComputerAsset {
            $asset->fill($data);
            $asset->save();

            return $asset;
        });
    }

    public function deleteComputerAsset(ComputerAsset $asset): void
    {
        $asset->delete();
    }

    /** @param array<string, mixed> $data */
    public function createEmployee(Team $team, array $data): Employee
    {
        $this->validateEmployeeRelations($team, $data);
        $this->assertEmployeeAccountIsUnclaimed($team, $data['user_id'] ?? null);

        return DB::transaction(fn (): Employee => Employee::create([
            ...$data,
            'team_id' => $team->id,
        ]));
    }

    /** @param array<string, mixed> $data */
    public function updateEmployee(Employee $employee, array $data, Team $team): Employee
    {
        $this->validateEmployeeRelations($team, $data);
        $this->assertEmployeeAccountIsUnclaimed($team, $data['user_id'] ?? null, $employee->id);

        return DB::transaction(function () use ($employee, $data): Employee {
            $employee->fill($data);
            $employee->save();

            return $employee;
        });
    }

    public function deleteEmployee(Employee $employee): void
    {
        DB::transaction(function () use ($employee): void {
            // Los equipos asignados vuelven a la bolsa. Sin este paso quedarían
            // en estado 'asignado' sin responsable, un estado que la propia
            // invariante del eje rechaza: el registro quedaría sin forma de
            // corregirse y el dashboard lo contaría como asignado.
            ComputerAsset::query()
                ->where('assigned_employee_id', $employee->id)
                ->update([
                    'assigned_employee_id' => null,
                    'status' => ComputerAssetStatus::Available->value,
                ]);

            // Las cuentas de correo personales quedan sin dueño. Una cuenta
            // corporativa o un alias exigen un responsable, así que mantener el
            // tipo dejaría el registro en un estado que el eje tampoco acepta;
            // al quedar sin dueño pasan a ser buzones compartidos.
            EmailAccount::query()
                ->where('employee_id', $employee->id)
                ->update([
                    'employee_id' => null,
                    'type' => EmailAccountType::Shared->value,
                ]);

            $employee->delete();
        });
    }

    /** @param array<string, mixed> $data */
    public function createEmailAccount(Team $team, array $data): EmailAccount
    {
        $this->validateEmailAccountRelations($team, $data);
        $this->assertEmailAddressIsFree($team, $data['address'] ?? null);

        $type = $this->emailAccountType($data['type'] ?? null);
        $ownerId = $data['employee_id'] ?? null;

        $this->assertEmailAccountConsistency($type, $ownerId);

        return DB::transaction(fn (): EmailAccount => EmailAccount::create([
            ...$data,
            'team_id' => $team->id,
        ]));
    }

    /** @param array<string, mixed> $data */
    public function updateEmailAccount(EmailAccount $account, array $data, Team $team): EmailAccount
    {
        $this->validateEmailAccountRelations($team, $data);
        $this->assertEmailAddressIsFree($team, $data['address'] ?? null, $account->id);

        $type = array_key_exists('type', $data)
            ? $this->emailAccountType($data['type'])
            : $account->type;

        $ownerId = array_key_exists('employee_id', $data)
            ? $data['employee_id']
            : $account->employee_id;

        $this->assertEmailAccountConsistency($type, $ownerId);

        return DB::transaction(function () use ($account, $data): EmailAccount {
            $account->fill($data);
            $account->save();

            return $account;
        });
    }

    public function deleteEmailAccount(EmailAccount $account): void
    {
        $account->delete();
    }

    /**
     * Contadores del panel de inventario, siempre del equipo indicado.
     *
     * @return array<string, array<string, int>>
     */
    public function dashboard(Team $team): array
    {
        $counts = ComputerAsset::query()
            ->where('team_id', $team->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'assets' => [
                'total' => (int) ComputerAsset::query()->where('team_id', $team->id)->count(),
                'available' => (int) $counts->get(ComputerAssetStatus::Available->value, 0),
                'assigned' => (int) $counts->get(ComputerAssetStatus::Assigned->value, 0),
            ],
            'employees' => [
                'total' => (int) $team->employees()->count(),
            ],
            'emailAccounts' => [
                'total' => (int) $team->emailAccounts()->count(),
            ],
        ];
    }

    /**
     * Las referencias de un equipo nunca salen del equipo: ni la sucursal ni
     * el responsable.
     *
     * @param  array<string, mixed>  $data
     */
    protected function validateAssetRelations(Team $team, array $data): void
    {
        if (array_key_exists('store_id', $data) && $data['store_id'] !== null) {
            if (! $team->stores()->whereKey($data['store_id'])->exists()) {
                throw ValidationException::withMessages(['store_id' => 'La sucursal debe pertenecer al equipo actual.']);
            }
        }

        if (array_key_exists('assigned_employee_id', $data) && $data['assigned_employee_id'] !== null) {
            if (! $team->employees()->whereKey($data['assigned_employee_id'])->exists()) {
                throw ValidationException::withMessages(['assigned_employee_id' => 'El responsable debe ser un empleado del equipo actual.']);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function validateEmployeeRelations(Team $team, array $data): void
    {
        if (array_key_exists('store_id', $data) && $data['store_id'] !== null) {
            if (! $team->stores()->whereKey($data['store_id'])->exists()) {
                throw ValidationException::withMessages(['store_id' => 'La sucursal debe pertenecer al equipo actual.']);
            }
        }

        if (array_key_exists('user_id', $data) && $data['user_id'] !== null) {
            if (! $team->members()->whereKey($data['user_id'])->exists()) {
                throw ValidationException::withMessages(['user_id' => 'La cuenta vinculada debe pertenecer a un miembro del equipo actual.']);
            }
        }
    }

    /**
     * Una cuenta de la app no puede quedar vinculada a dos empleados.
     *
     * La unicidad vive también en la capa de la petición, pero el service es
     * la frontera del dominio: un alta desde una consola o un job tiene que
     * fallar con un error de validación, no con una violación de la base de
     * datos que nadie pueda leer.
     */
    protected function assertEmployeeAccountIsUnclaimed(Team $team, mixed $userId, ?int $ignoreId = null): void
    {
        if ($userId === null) {
            return;
        }

        $claimed = Employee::query()
            ->where('user_id', $userId)
            ->when($ignoreId, fn ($query, $id) => $query->whereKeyNot($id))
            ->exists();

        if ($claimed) {
            throw ValidationException::withMessages([
                'user_id' => 'Esa cuenta ya está vinculada a otro empleado.',
            ]);
        }
    }

    /**
     * Una dirección de correo no se repite dentro del mismo equipo.
     *
     * Dos equipos distintos sí pueden tener cada uno su propia cuenta con la
     * misma dirección, así que la unicidad se comprueba contra el equipo.
     */
    protected function assertEmailAddressIsFree(Team $team, mixed $address, ?int $ignoreId = null): void
    {
        if (! is_string($address) || $address === '') {
            return;
        }

        $taken = EmailAccount::query()
            ->where('team_id', $team->id)
            ->where('address', $address)
            ->when($ignoreId, fn ($query, $id) => $query->whereKeyNot($id))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'address' => 'Esa dirección de correo ya está registrada en este equipo.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function validateEmailAccountRelations(Team $team, array $data): void
    {
        if (array_key_exists('employee_id', $data) && $data['employee_id'] !== null) {
            if (! $team->employees()->whereKey($data['employee_id'])->exists()) {
                throw ValidationException::withMessages(['employee_id' => 'El dueño de la cuenta debe ser un empleado del equipo actual.']);
            }
        }
    }

    /**
     * Estado y responsable se validan juntos: son la misma verdad del inventario.
     */
    protected function assertAssetConsistency(ComputerAssetStatus $status, mixed $assigneeId): void
    {
        if ($status->requiresAssignee() && $assigneeId === null) {
            throw ValidationException::withMessages([
                'assigned_employee_id' => 'Un equipo asignado debe tener un responsable.',
            ]);
        }

        if (! $status->requiresAssignee() && $assigneeId !== null) {
            throw ValidationException::withMessages([
                'assigned_employee_id' => 'Un equipo con responsable solo puede estar en estado asignado.',
            ]);
        }
    }

    /**
     * Una cuenta corporativa o un alias pertenecen a una persona; un buzón
     * compartido puede no tener dueño.
     */
    protected function assertEmailAccountConsistency(EmailAccountType $type, mixed $ownerId): void
    {
        if ($type->requiresOwner() && $ownerId === null) {
            throw ValidationException::withMessages([
                'employee_id' => 'Una cuenta corporativa o un alias deben tener un responsable.',
            ]);
        }
    }

    protected function assetStatus(mixed $status): ComputerAssetStatus
    {
        $resolved = is_string($status) ? ComputerAssetStatus::tryFrom($status) : null;

        if ($resolved === null) {
            throw ValidationException::withMessages(['status' => 'El estado del equipo no es válido.']);
        }

        return $resolved;
    }

    protected function emailAccountType(mixed $type): EmailAccountType
    {
        $resolved = is_string($type) ? EmailAccountType::tryFrom($type) : null;

        if ($resolved === null) {
            throw ValidationException::withMessages(['type' => 'El tipo de cuenta no es válido.']);
        }

        return $resolved;
    }
}
