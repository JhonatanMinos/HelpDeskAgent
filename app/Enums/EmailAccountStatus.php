<?php

namespace App\Enums;

/**
 * Estado de una cuenta de correo corporativo inventariada.
 *
 * `active` es una cuenta en uso. `suspended` está deshabilitada pero el
 * buzón sigue existiendo —el caso típico es una persona de vacations—. `retired`
 * significa que la dirección ya no se usa y se conserva solo como historial.
 */
enum EmailAccountStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Retired = 'retired';

    /**
     * Get the display label for the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Active => 'Activo',
            self::Suspended => 'Suspendido',
            self::Retired => 'De baja',
        };
    }
}
