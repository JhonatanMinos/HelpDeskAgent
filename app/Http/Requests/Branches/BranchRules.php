<?php

namespace App\Http\Requests\Branches;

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
     * @return array<string, list<string|object|\Closure>>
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
            'base_ip' => [...$required, 'string', 'max:45'],
            'address' => ['nullable', 'string', 'max:255'],
            'neighborhood' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'state' => ['nullable', 'string', 'max:255'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ];
    }
}
