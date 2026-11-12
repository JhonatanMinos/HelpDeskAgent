<?php

namespace App\Services;

use App\Jobs\RefreshStoreStatusJob;
use App\Models\ComputerAsset;
use App\Models\Employee;
use App\Models\PingLog;
use App\Models\Store;
use App\Models\Team;
use App\Repositories\StoreRepository;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Servicio de las sucursales de un equipo.
 *
 * Es la frontera del dominio del módulo: las lecturas se delegan en el
 * repositorio y las escrituras viven aquí, con sus invariantes. El equipo de
 * una sucursal sale siempre de la URL —nunca del formulario— y el borrado es
 * lógico, con la misma forma que el resto del módulo: la fila y su historial
 * sobreviven, lo que desaparece son las referencias de inventario que apuntaban
 * a la sucursal.
 *
 * @phpstan-import-type StoreDashboard from StoreRepository
 */
class StoreService
{
    /**
     * Atributos que el formulario de sucursales puede cambiar.
     *
     * El equipo, el estado de conectividad y la última comprobación no se
     * editan desde el formulario: los decide la aplicación. La lista actúa
     * como una segunda barrera, para que ningún dato ajeno al formulario
     * llegue a la tabla aunque la capa de la petición cambie.
     *
     * @var list<string>
     */
    private const EDITABLE_ATTRIBUTES = [
        'store_code',
        'name',
        'company',
        'base_ip',
        'address',
        'neighborhood',
        'city',
        'postal_code',
        'state',
        'lat',
        'lng',
    ];

    /**
     * Columnas de texto que el esquema declara obligatorias.
     *
     * El formulario las admite vacías —una sucursal puede no tener dirección
     * conocida todavía— pero la columna no acepta null: lo que falta se guarda
     * como cadena vacía.
     *
     * @var list<string>
     */
    private const REQUIRED_TEXT_ATTRIBUTES = [
        'address',
        'neighborhood',
        'city',
        'postal_code',
        'state',
    ];

    public function __construct(protected StoreRepository $storeRepository) {}

    /** @return LengthAwarePaginator<int, Store> */
    public function getBranches(?string $search = null, ?Team $team = null): LengthAwarePaginator
    {
        return $this->storeRepository->getAll($search, $team);
    }

    /** @return StoreDashboard */
    public function getDashboard(?Team $team = null): array
    {
        return $this->storeRepository->getDashboard($team);
    }

    public function refreshStatusNow(?int $storeId = null, ?Team $team = null): void
    {
        $query = $team ? $team->stores() : Store::query();

        if ($storeId !== null) {
            $query->whereKey($storeId);
        }

        $query->each(fn (Store $store) => RefreshStoreStatusJob::dispatch($store));
    }

    /** @return array<string, PingLog> */
    public function pingStoreSync(Store $store, NetworkDiagnosticService $diagnostics): array
    {
        return $diagnostics->pingStore($store);
    }

    /**
     * Alta de una sucursal.
     *
     * El equipo es el de la URL: el formulario nunca lo envía y el servicio
     * tampoco lo acepta como dato de entrada.
     *
     * @param  array<string, mixed>  $data
     */
    public function createBranch(Team $team, array $data): Store
    {
        return DB::transaction(fn (): Store => Store::create([
            ...$this->branchAttributes($data, true),
            'team_id' => $team->id,
        ]));
    }

    /**
     * Edición de una sucursal.
     *
     * Solo se tocan los atributos que el formulario envío: el resto —el
     * equipo, el estado de conectividad— se queda como estaba.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateBranch(Store $branch, array $data): Store
    {
        return DB::transaction(function () use ($branch, $data): Store {
            $branch->fill($this->branchAttributes($data, false));
            $branch->save();

            return $branch;
        });
    }

    /**
     * Borrado lógico de una sucursal.
     *
     * La fila y su historial sobreviven —los dispositivos y los tickets que
     * apuntan a ella también—, pero las personas y los equipos que estaban
     * ahí se liberan de la referencia: quedan en el inventario sin sucursal en
     * lugar de apuntando a una que ya no aparece en ninguna consulta.
     */
    public function deleteBranch(Store $branch): void
    {
        DB::transaction(function () use ($branch): void {
            Employee::query()
                ->where('team_id', $branch->team_id)
                ->where('store_id', $branch->id)
                ->update(['store_id' => null]);

            ComputerAsset::query()
                ->where('team_id', $branch->team_id)
                ->where('store_id', $branch->id)
                ->update(['store_id' => null]);

            $branch->delete();
        });
    }

    /**
     * Normaliza los datos del formulario a los atributos de una sucursal.
     *
     * En el alta las columnas de texto obligatorias se escriben siempre: el
     * esquema no les acepta null, así que lo que el formulario no envía se
     * guarda como cadena vacía. En la edición solo se tocan las que llegan en
     * el payload —las que no llegan se quedan como estaban— y un null
     * explícito se traduce igual a cadena vacía.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function branchAttributes(array $data, bool $creating): array
    {
        $attributes = array_intersect_key($data, array_flip(self::EDITABLE_ATTRIBUTES));

        foreach (self::REQUIRED_TEXT_ATTRIBUTES as $attribute) {
            if (! array_key_exists($attribute, $attributes)) {
                if ($creating) {
                    $attributes[$attribute] = '';
                }

                continue;
            }

            if ($attributes[$attribute] === null) {
                $attributes[$attribute] = '';
            }
        }

        return $attributes;
    }
}
