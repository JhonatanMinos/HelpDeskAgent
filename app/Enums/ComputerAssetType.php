<?php

namespace App\Enums;

/**
 * Tipo de equipo de cómputo inventariado.
 *
 * El conjunto es cerrado a propósito: el inventario se filtra y se cuenta por
 * tipo, y un tipo libre haría imposible responder "cuántas laptops hay".
 * Un equipo que no encaja en ninguna categoría se registra como `other`.
 */
enum ComputerAssetType: string
{
    case Laptop = 'laptop';
    case Desktop = 'desktop';
    case Server = 'server';
    case Monitor = 'monitor';
    case Printer = 'printer';
    case Other = 'other';

    /**
     * Get the display label for the type.
     */
    public function label(): string
    {
        return match ($this) {
            self::Laptop => 'Laptop',
            self::Desktop => 'Desktop',
            self::Server => 'Servidor',
            self::Monitor => 'Monitor',
            self::Printer => 'Impresora',
            self::Other => 'Otro',
        };
    }
}
