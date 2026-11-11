<?php

namespace App\Enums;

/**
 * Tipo de cuenta de correo corporativo inventariada.
 *
 * `corporate` y `alias` pertenecen a una persona concreta. `shared` es un buzón
 * compartido —info, reception, una caja compartida— que no pertenece a nadie y
 * por eso admite un empleado nulo.
 */
enum EmailAccountType: string
{
    case Corporate = 'corporate';
    case Alias = 'alias';
    case Shared = 'shared';

    /**
     * Get the display label for the type.
     */
    public function label(): string
    {
        return match ($this) {
            self::Corporate => 'Corporativo',
            self::Alias => 'Alias',
            self::Shared => 'Buzón compartido',
        };
    }

    /**
     * Determine whether this type requires an owner.
     */
    public function requiresOwner(): bool
    {
        return $this !== self::Shared;
    }
}
