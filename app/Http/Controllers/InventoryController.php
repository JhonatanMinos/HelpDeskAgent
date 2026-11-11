<?php

namespace App\Http\Controllers;

use App\Http\Requests\Inventory\StoreComputerAssetRequest;
use App\Http\Requests\Inventory\StoreEmailAccountRequest;
use App\Http\Requests\Inventory\StoreEmployeeRequest;
use App\Http\Requests\Inventory\UpdateComputerAssetRequest;
use App\Http\Requests\Inventory\UpdateEmailAccountRequest;
use App\Http\Requests\Inventory\UpdateEmployeeRequest;
use App\Models\ComputerAsset;
use App\Models\EmailAccount;
use App\Models\Employee;
use App\Models\Team;
use App\Services\InventoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * \App\Http\Controllers\InventoryController
 *
 * @description Expone el eje de inventario del equipo: panel y listado de equipos, detalle de un equipo y el CRUD de empleados y cuentas de correo.
 *
 * Todo lo que llega por ruta se resuelve contra el equipo de la URL: un
 * registro de otro equipo responde 404 —y no 403— para no confirmar que
 * existe. Las escrituras delegan en `InventoryService`, que es donde viven
 * las reglas del dominio.
 */
class InventoryController extends Controller
{
    public function __construct(protected InventoryService $inventoryService) {}

    public function index(Team $current_team, Request $request): Response
    {
        $filters = $request->only([
            'search',
            'status',
            'type',
            'store_id',
            'assigned_employee_id',
        ]);

        $assets = ComputerAsset::query()
            ->where('team_id', $current_team->id)
            ->with(['store', 'assignee'])
            ->when($filters['search'] ?? null, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('serial_number', 'like', "%{$search}%")
                        ->orWhere('brand', 'like', "%{$search}%")
                        ->orWhere('model', 'like', "%{$search}%");
                });
            })
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($filters['store_id'] ?? null, fn ($query, $storeId) => $query->where('store_id', $storeId))
            ->when($filters['assigned_employee_id'] ?? null, fn ($query, $employeeId) => $query->where('assigned_employee_id', $employeeId))
            ->latest()
            ->paginate(12)
            ->withQueryString();

        return Inertia::render('inventory/index', [
            'assets' => $assets,
            'dashboard' => $this->inventoryService->dashboard($current_team),
            'filters' => $filters,
            'stores' => $current_team->stores()->select('id', 'name')->get(),
            'employees' => $current_team->employees()->select('id', 'name')->orderBy('name')->get(),
        ]);
    }

    public function show(Team $current_team, ComputerAsset $computerAsset): Response
    {
        abort_unless($computerAsset->team_id === $current_team->id, 404);

        $computerAsset->load(['store', 'assignee']);

        return Inertia::render('inventory/show', [
            'asset' => [
                'id' => $computerAsset->id,
                'type' => $computerAsset->type->value,
                'status' => $computerAsset->status->value,
                'brand' => $computerAsset->brand,
                'model' => $computerAsset->model,
                'serial_number' => $computerAsset->serial_number,
                'purchased_at' => $computerAsset->purchased_at?->toDateString(),
                'notes' => $computerAsset->notes,
                'store' => $computerAsset->store ? ['id' => $computerAsset->store->id, 'name' => $computerAsset->store->name] : null,
                'created_at' => $computerAsset->created_at->toDateTimeString(),
                'updated_at' => $computerAsset->updated_at->toDateTimeString(),
            ],
            'assignee' => $computerAsset->assignee ? [
                'id' => $computerAsset->assignee->id,
                'name' => $computerAsset->assignee->name,
                'job_title' => $computerAsset->assignee->job_title,
                'email' => $computerAsset->assignee->email,
            ] : null,
            'stores' => $current_team->stores()->select('id', 'name')->get(),
            'employees' => $current_team->employees()->select('id', 'name')->orderBy('name')->get(),
            // Las cuentas de correo del equipo: la vista de detalle las usa
            // para mostrar y editar a quién pertenece cada dirección.
            'emailAccounts' => $current_team->emailAccounts()
                ->select('id', 'address', 'type', 'status', 'employee_id', 'notes')
                ->orderBy('address')
                ->get()
                ->map(fn ($account) => [
                    'id' => $account->id,
                    'address' => $account->address,
                    'type' => $account->type->value,
                    'status' => $account->status->value,
                    'employee_id' => $account->employee_id,
                    'notes' => $account->notes,
                ]),
        ]);
    }

    public function store(Team $current_team, StoreComputerAssetRequest $request): RedirectResponse
    {
        $asset = $this->inventoryService->createComputerAsset($current_team, $request->validated());

        return redirect()->route('inventory.show', [
            'current_team' => $current_team->slug,
            'computerAsset' => $asset->id,
        ])->with('success', 'Equipo registrado correctamente.');
    }

    public function update(Team $current_team, ComputerAsset $computerAsset, UpdateComputerAssetRequest $request): RedirectResponse
    {
        abort_unless($computerAsset->team_id === $current_team->id, 404);

        $this->inventoryService->updateComputerAsset($computerAsset, $request->validated(), $current_team);

        return back()->with('success', 'Equipo actualizado.');
    }

    public function destroy(Team $current_team, ComputerAsset $computerAsset): RedirectResponse
    {
        abort_unless($computerAsset->team_id === $current_team->id, 404);

        $this->inventoryService->deleteComputerAsset($computerAsset);

        return redirect()->route('inventory.index', ['current_team' => $current_team->slug])
            ->with('success', 'Equipo eliminado correctamente.');
    }

    public function storeEmployee(Team $current_team, StoreEmployeeRequest $request): RedirectResponse
    {
        $this->inventoryService->createEmployee($current_team, $request->validated());

        return redirect()->route('inventory.index', ['current_team' => $current_team->slug])
            ->with('success', 'Empleado registrado correctamente.');
    }

    public function updateEmployee(Team $current_team, Employee $employee, UpdateEmployeeRequest $request): RedirectResponse
    {
        abort_unless($employee->team_id === $current_team->id, 404);

        $this->inventoryService->updateEmployee($employee, $request->validated(), $current_team);

        return back()->with('success', 'Empleado actualizado.');
    }

    public function destroyEmployee(Team $current_team, Employee $employee): RedirectResponse
    {
        abort_unless($employee->team_id === $current_team->id, 404);

        $this->inventoryService->deleteEmployee($employee);

        return redirect()->route('inventory.index', ['current_team' => $current_team->slug])
            ->with('success', 'Empleado eliminado correctamente.');
    }

    public function storeEmailAccount(Team $current_team, StoreEmailAccountRequest $request): RedirectResponse
    {
        $this->inventoryService->createEmailAccount($current_team, $request->validated());

        return redirect()->route('inventory.index', ['current_team' => $current_team->slug])
            ->with('success', 'Cuenta de correo registrada correctamente.');
    }

    public function updateEmailAccount(Team $current_team, EmailAccount $emailAccount, UpdateEmailAccountRequest $request): RedirectResponse
    {
        abort_unless($emailAccount->team_id === $current_team->id, 404);

        $this->inventoryService->updateEmailAccount($emailAccount, $request->validated(), $current_team);

        return back()->with('success', 'Cuenta de correo actualizada.');
    }

    public function destroyEmailAccount(Team $current_team, EmailAccount $emailAccount): RedirectResponse
    {
        abort_unless($emailAccount->team_id === $current_team->id, 404);

        $this->inventoryService->deleteEmailAccount($emailAccount);

        return redirect()->route('inventory.index', ['current_team' => $current_team->slug])
            ->with('success', 'Cuenta de correo eliminada correctamente.');
    }
}
