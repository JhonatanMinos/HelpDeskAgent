<?php

namespace App\Http\Controllers;

use App\Enums\TeamRole;
use App\Http\Requests\Branches\BranchRules;
use App\Http\Requests\Branches\StoreBranchRequest;
use App\Http\Requests\Branches\UpdateBranchRequest;
use App\Models\Store;
use App\Models\Team;
use App\Services\NetworkDiagnosticService;
use App\Services\StoreService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * \App\Http\Controllers\StoreController
 *
 * @description Usa StoreService para listados, estadísticas, actualizaciones y pings, y entrega detalles y registros recientes de las sucursales. checkPrintQueue es una acción pública auxiliar que delega el diagnóstico de impresión, pero no tiene una ruta registrada.
 *
 * El CRUD de sucursales comparte la garantía del resto del módulo: todo lo
 * que llega por ruta se resuelve contra el equipo de la URL, y una sucursal de
 * otro equipo responde 404 —nunca 403— para no confirmar que existe. El
 * borrado es la única acción restringida por rol: una sucursal es la unidad
 * física de operación del equipo y solo su dueño puede retirarla.
 */
class StoreController extends Controller
{
    public function __construct(
        protected StoreService $storeService
    ) {}

    public function index(Team $current_team, Request $request): Response
    {
        $stores = $this->storeService->getBranches(
            $request->search,
            $current_team,
        );
        $dashboard = $this->storeService->getDashboard($current_team);

        return Inertia::render('branches/stores', [
            'dashboard' => $dashboard,
            'stores' => $stores,
            'filters' => $request->only(['search']),
        ]);
    }

    public function create(Team $current_team): Response
    {
        return Inertia::render('branches/create', [
            'branch' => $this->branchPayload(null),
            'companies' => BranchRules::companyOptions(),
        ]);
    }

    public function store(Team $current_team, StoreBranchRequest $request): RedirectResponse
    {
        $branch = $this->storeService->createBranch($current_team, $request->validated());

        return redirect()->route('branches.show', [
            'current_team' => $current_team->slug,
            'branch' => $branch->id,
        ])->with('success', 'Sucursal registrada correctamente.');
    }

    public function show(Team $current_team, Store $branch): Response
    {
        abort_unless($branch->team_id === $current_team->id, 404);

        return Inertia::render('branches/show', [
            'store' => $branch,
            'deviceIps' => $branch->device_ips,
            'printers' => $branch->device,
            'recentPings' => $branch->pingLogs()
                ->latest('checked_at')
                ->limit(10)
                ->get(['device_label', 'is_online', 'latency_ms', 'checked_at']),
        ]);
    }

    public function edit(Team $current_team, Store $branch): Response
    {
        abort_unless($branch->team_id === $current_team->id, 404);

        return Inertia::render('branches/edit', [
            'branch' => $this->branchPayload($branch),
            'companies' => BranchRules::companyOptions(),
        ]);
    }

    public function update(Team $current_team, Store $branch, UpdateBranchRequest $request): RedirectResponse
    {
        abort_unless($branch->team_id === $current_team->id, 404);

        $this->storeService->updateBranch($branch, $request->validated());

        return back()->with('success', 'Sucursal actualizada correctamente.');
    }

    public function destroy(Team $current_team, Store $branch, Request $request): RedirectResponse
    {
        abort_unless($branch->team_id === $current_team->id, 404);

        // Una sucursal es la unidad física de operación del equipo: lleva sus
        // dispositivos, sus tickets y su gente. Retirarla no es una acción de
        // miembro ni de administrador, así que el borrado queda en manos del
        // dueño del equipo.
        $role = $request->user()->teamRole($current_team);
        abort_unless($role !== null && $role->isAtLeast(TeamRole::Owner), 403);

        $this->storeService->deleteBranch($branch);

        return redirect()->route('branches.index', ['current_team' => $current_team->slug])
            ->with('success', 'Sucursal eliminada correctamente.');
    }

    public function refreshStatus(Team $current_team): RedirectResponse
    {
        $this->storeService->refreshStatusNow(team: $current_team);

        return back()->with('success', 'Actualización de estatus en proceso...');
    }

    public function pingNow(Team $current_team, Store $store, NetworkDiagnosticService $diagnostics): RedirectResponse
    {
        abort_unless($store->team_id === $current_team->id, 404);

        $this->storeService->pingStoreSync($store, $diagnostics);

        if ($store->fresh()->status === 'online') {
            return redirect()->back()->with(
                'success',
                "La tienda {$store->name} está en línea."
            );
        }

        return redirect()->back()->with(
            'error',
            "La tienda {$store->name} no está disponible."
        );        /*return response()->json([
            'store_id' => $store->id,
            'status' => $store->fresh()->status,
            'last_seen_at' => $store->fresh()->last_seen_at,
            'devices' => collect($results)->map(fn ($log) => [
                'device' => $log->device_label,
                'ip' => $log->ip,
                'is_online' => $log->is_online,
                'latency_ms' => $log->latency_ms,
            ]),
        ]);*/
    }

    public function checkPrintQueue(Team $current_team, Store $branch, NetworkDiagnosticService $diagnostics): JsonResponse
    {
        abort_unless($branch->team_id === $current_team->id, 404);

        return response()->json(
            $diagnostics->checkPrintChain($branch)
        );
    }

    /**
     * Los datos de la sucursal que consume el formulario.
     *
     * El modelo completo no se entrega a la vista: el formulario necesita un
     * contrato estable —los mismos campos en el alta y en la edición— y no los
     * metadatos del modelo. En el alta la sucursal es un objeto vacío con
     * exactamente las mismas claves, para que el formulario tenga un solo
     * contrato que conocer.
     *
     * @return array{id: int|null, store_code: string|null, name: string|null, company: int|null, base_ip: string|null, address: string|null, neighborhood: string|null, city: string|null, postal_code: string|null, state: string|null, lat: float|null, lng: float|null}
     */
    private function branchPayload(?Store $branch): array
    {
        return [
            'id' => $branch?->id,
            'store_code' => $branch?->store_code,
            'name' => $branch?->name,
            'company' => $branch === null ? null : (int) $branch->company,
            'base_ip' => $branch?->base_ip,
            'address' => $branch?->address,
            'neighborhood' => $branch?->neighborhood,
            'city' => $branch?->city,
            'postal_code' => $branch?->postal_code,
            'state' => $branch?->state,
            'lat' => $branch === null || $branch->lat === null ? null : (float) $branch->lat,
            'lng' => $branch === null || $branch->lng === null ? null : (float) $branch->lng,
        ];
    }
}
