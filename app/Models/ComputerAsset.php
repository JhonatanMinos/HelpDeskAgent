<?php

namespace App\Models;

use App\Enums\ComputerAssetStatus;
use App\Enums\ComputerAssetType;
use Database\Factories\ComputerAssetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * App\Models\ComputerAsset.
 *
 * @description Registra un equipo de cómputo del inventario, con su tipo, su estado y a quién está asignado.
 *
 * El equipo es la unidad que se entrega. Su `status` y su
 * `assigned_employee_id` son dos datos que se validan juntos: un equipo
 * `assigned` sin responsable, o un equipo libre con responsable, contradicen
 * el inventario. La regla vive en `ComputerAssetStatus::requiresAssignee()` y
 * en el service, no en la vista.
 *
 * --- Atributos de la base de datos ---
 *
 * @property int $id Identificador del equipo.
 * @property int $team_id Identificador del equipo propietario.
 * @property int|null $store_id Sucursal donde se encuentra, si se conoce.
 * @property int|null $assigned_employee_id Empleado que lo tiene asignado.
 * @property ComputerAssetType $type Tipo de equipo de cómputo.
 * @property ComputerAssetStatus $status Estado del equipo en el inventario.
 * @property string|null $brand Marca del equipo.
 * @property string|null $model Modelo del equipo.
 * @property string|null $serial_number Número de serie.
 * @property Carbon|null $purchased_at Fecha de compra.
 * @property string|null $notes Notas libres.
 * @property Carbon|null $created_at Fecha de creación del registro.
 * @property Carbon|null $updated_at Fecha de última actualización.
 *
 * --- Relaciones ---
 * @property-read Team $team Equipo propietario del inventario.
 * @property-read Store|null $store Sucursal donde se encuentra, si se conoce.
 * @property-read Employee|null $assignee Empleado que lo tiene asignado, si existe.
 */
#[Fillable([
    'team_id',
    'store_id',
    'assigned_employee_id',
    'type',
    'status',
    'brand',
    'model',
    'serial_number',
    'purchased_at',
    'notes',
])]
class ComputerAsset extends Model
{
    /** @use HasFactory<ComputerAssetFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'type' => ComputerAssetType::class,
            'status' => ComputerAssetStatus::class,
            'purchased_at' => 'date',
        ];
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigned_employee_id');
    }
}
