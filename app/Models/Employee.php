<?php

namespace App\Models;

use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * App\Models\Employee.
 *
 * @description Registra a una persona en el inventario del equipo, exista o no una cuenta de la app asociada.
 *
 * Un empleado es la persona a la que se le entrega un equipo de cómputo y a la
 * que se le asignan cuentas de correo. Es una entidad propia y no un `User`:
 * la mayoría de las personas inventariadas —cajeros, supervisores de sucursal—
 * nunca usan el helpdesk, así que no pueden depender de una cuenta de la app.
 * El vínculo `user_id` es opcional y cubre el caso contrario: un agente de
 * soporte que además tiene equipos inventariados a su nombre.
 *
 * --- Atributos de la base de datos ---
 *
 * @property int $id Identificador del empleado.
 * @property int $team_id Identificador del equipo propietario.
 * @property int|null $user_id Cuenta de la app vinculada, si existe.
 * @property int|null $store_id Sucursal donde trabaja, si se conoce.
 * @property string $name Nombre de la persona.
 * @property string|null $job_title Puesto o cargo.
 * @property string|null $email Correo de contacto.
 * @property string|null $notes Notas libres.
 * @property Carbon|null $created_at Fecha de creación del registro.
 * @property Carbon|null $updated_at Fecha de última actualización.
 *
 * --- Relaciones ---
 * @property-read Team $team Equipo propietario del empleado.
 * @property-read User|null $user Cuenta de la app vinculada, si existe.
 * @property-read Store|null $store Sucursal donde trabaja, si se conoce.
 * @property-read Collection<int, ComputerAsset> $assets Equipos asignados a la persona.
 * @property-read Collection<int, EmailAccount> $emailAccounts Cuentas de correo de la persona.
 */
#[Fillable([
    'team_id',
    'user_id',
    'store_id',
    'name',
    'job_title',
    'email',
    'notes',
])]
class Employee extends Model
{
    /** @use HasFactory<EmployeeFactory> */
    use HasFactory;

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return HasMany<ComputerAsset, $this> */
    public function assets(): HasMany
    {
        return $this->hasMany(ComputerAsset::class, 'assigned_employee_id');
    }

    /** @return HasMany<EmailAccount, $this> */
    public function emailAccounts(): HasMany
    {
        return $this->hasMany(EmailAccount::class);
    }
}
