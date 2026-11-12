<?php

namespace App\Http\Requests\Branches;

use Closure;
use Illuminate\Validation\Rule;

/**
 * Reglas compartidas por el alta y la edición de una sucursal.
 *
 * El formulario describe una sucursal y la descripción es la misma en los dos
 * casos: lo único que cambia es qué campos son obligatorios —en la edición un
 * campo que el formulario no toca no se valida— y qué registro se ignora al
 * comprobar la unicidad del código.
 *
 * La unicidad del código es global: el esquema declara `stores.store_code`
 * como `unique()` sobre la tabla entera, no sobre el equipo. La regla
 * reproduce esa declaración, de modo que un código repetido es un error de
 * validación y no una violación de la base de datos. Como el borrado de una
 * sucursal es lógico, la fila sigue en la tabla y su código sigue ocupado: la
 * regla no excluye las sucursales eliminadas.
 *
 * El equipo nunca es un dato del formulario: sale de la URL. Estas reglas no
 * aceptan `team_id`, así que un cliente que lo envíe no altera de qué equipo
 * es la sucursal.
 */
class BranchRules
{
    /**
     * Segmentos de empresa que admite el esquema de `stores`.
     *
     * La lista es la fuente única: la validación la usa para rechazar valores
     * ajenos al esquema y el formulario la usa para ofrecer las opciones del
     * selector, de modo que ambas nunca puedan discrepar.
     *
     * @return list<array{value: int, label: string}>
     */
    public static function companyOptions(): array
    {
        return [
            ['value' => 16, 'label' => '16'],
            ['value' => 24, 'label' => '24'],
        ];
    }

    /**
     * Reglas del formulario de sucursales.
     *
     * @param  bool  $update  Si el formulario es de edición: lo que no se toca deja de ser obligatorio.
     * @param  int|null  $ignoreId  Sucursal que se está editando, para no chocar con su propio código.
     * @return array<string, list<string|object|Closure>>
     */
    public static function forBranch(bool $update, ?int $ignoreId = null): array
    {
        $required = $update ? ['sometimes', 'required'] : ['required'];

        $uniqueStoreCode = Rule::unique('stores', 'store_code');

        if ($ignoreId !== null) {
            $uniqueStoreCode->ignore($ignoreId);
        }

        return [
            'store_code' => [...$required, 'string', 'max:255', $uniqueStoreCode],
            'name' => [...$required, 'string', 'max:255'],
            'company' => [...$required, 'integer', Rule::in(array_column(self::companyOptions(), 'value'))],
            'base_ip' => [...$required, 'string', 'max:45', 'ipv4', self::rejectInternalAddresses()],
            'address' => ['nullable', 'string', 'max:255'],
            'neighborhood' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'state' => ['nullable', 'string', 'max:255'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ];
    }

    /**
     * La IP base no puede apuntar a la red interna de la máquina que corre la app.
     *
     * De la IP base se derivan las IPs de los cinco dispositivos de la
     * sucursal, y esas IPs son el destino de los diagnósticos de red —un `ping`
     * y una conexión al puerto de impresión—. Aceptar cualquier texto dejaría
     * que una sucursal apuntara esas comprobaciones a loopback, a la dirección
     * de enlace local o a un rango que no corresponde a una sucursal.
     *
     * La regla rechaza solo esos rangos: una sucursal real vive en una red
     * privada, así que las direcciones RFC1918 son legítimas y deben pasar.
     */
    protected static function rejectInternalAddresses(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            $blocked = [
                // 127.0.0.0/8 — loopback: la propia máquina que ejecuta la app.
                '127.',
                // 169.254.0.0/16 — enlace local, incluye el endpoint de
                // metadatos de los proveedores de nube.
                '169.254.',
                // 0.0.0.0/8 — la dirección no asignada.
                '0.',
            ];

            foreach ($blocked as $prefix) {
                if (str_starts_with($value, $prefix)) {
                    $fail('La IP base debe apuntar a la red de la sucursal, no a la red interna del servidor.');

                    return;
                }
            }
        };
    }
}
