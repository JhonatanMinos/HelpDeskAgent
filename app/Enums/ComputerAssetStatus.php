<?php

namespace App\Enums;

/**
 * Estado de un equipo de cómputo inventariado.
 *
 * El estado responde "¿quién tiene esto ahora?", que es la pregunta operativa
 * del inventario: `available` está en la bodega, `assigned` está en manos de
 * una persona, `maintenance` está en reparación y `retired` ya no está en
 * operación.
 */
enum ComputerAssetStatus: string
{
    case Available = 'available';
    case Assigned = 'assigned';
    case Maintenance = 'maintenance';
    case Retired = 'retired';

    /**
     * Get the display label for the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Available => 'Disponible',
            self::Assigned => 'Asignado',
            self::Maintenance => 'En mantenimiento',
            self::Retired => 'De baja',
        };
    }

    /**
     * Determine whether this status requires an assignee.
     *
     * An asset can only be `assigned` when it is actually assigned to someone,
     * and any other status means nobody holds it.
     */
    public function requiresAssignee(): bool
    {
        return $this === self::Assigned;
    }
}
