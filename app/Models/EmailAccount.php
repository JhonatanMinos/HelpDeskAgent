<?php

namespace App\Models;

use App\Enums\EmailAccountStatus;
use App\Enums\EmailAccountType;
use Database\Factories\EmailAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * App\Models\EmailAccount.
 *
 * @description Registra una cuenta de correo corporativo del inventario, con su tipo, su estado y a quién pertenece.
 *
 * Las cuentas de correo viven en su propia tabla y no como una columna del
 * empleado porque una persona puede tener varias —corporativa, alias— y porque
 * los buzones compartidos no pertenecen a nadie. La unicidad de la dirección
 * es por equipo: dos equipos distintos pueden tener cada uno su propia cuenta
 * con la misma dirección.
 *
 * --- Atributos de la base de datos ---
 *
 * @property int $id Identificador de la cuenta.
 * @property int $team_id Identificador del equipo propietario.
 * @property int|null $employee_id Empleado dueño de la cuenta, si tiene uno.
 * @property string $address Dirección de correo.
 * @property EmailAccountType $type Tipo de cuenta.
 * @property EmailAccountStatus $status Estado de la cuenta.
 * @property string|null $notes Notas libres.
 * @property Carbon|null $created_at Fecha de creación del registro.
 * @property Carbon|null $updated_at Fecha de última actualización.
 *
 * --- Relaciones ---
 * @property-read Team $team Equipo propietario de la cuenta.
 * @property-read Employee|null $owner Empleado dueño de la cuenta, si tiene uno.
 */
#[Fillable([
    'team_id',
    'employee_id',
    'address',
    'type',
    'status',
    'notes',
])]
class EmailAccount extends Model
{
    /** @use HasFactory<EmailAccountFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'type' => EmailAccountType::class,
            'status' => EmailAccountStatus::class,
        ];
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
