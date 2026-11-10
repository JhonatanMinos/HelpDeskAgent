<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

/**
 * Clase base de los tests de Feature.
 *
 * Pest engancha esta clase a todo lo que vive bajo `tests/Feature` (ver
 * `tests/Pest.php`). Su papel no es probar el producto, sino fijar las
 * condiciones en las que el producto se prueba: una aplicación real de
 * Laravel, sin assets compilados y con la posibilidad de desactivar una
 * funcionalidad de Fortify que el proyecto tenga apagada.
 *
 * Invariantes que esta clase fija:
 *   1. Ningún test de Feature depende de `npm run build`: antes de correr,
 *      Vite se sustituye por una implementación que no emite etiquetas.
 *   2. Un test que depende de una funcionalidad opcional de Fortify se salta,
 *      con un motivo explícito, en lugar de fallar cuando la funcionalidad
 *      está deshabilitada.
 *   3. La sustitución de Vite ocurre después de `parent::setUp()`: el
 *      contenedor de dependencias solo existe una vez que la aplicación fue
 *      construida.
 */

abstract class TestCase extends BaseTestCase
{
    // Salto condicional por funcionalidad de Fortify. `Features::enabled()`
    // consulta la lista declarada en `config/fortify.php`, de modo que la
    // decisión se toma sobre la configuración real del proyecto y no sobre un
    // flag dentro del test.
    //
    // Saltar en lugar de fallar es la decisión correcta: el test sigue
    // describiendo una capacidad que el proyecto puede habilitar más adelante
    // y el motivo queda registrado en el reporte de la suite. El mensaje por
    // defecto identifica la funcionalidad faltante, que es lo primero que hay
    // que mirar cuando un test aparece como omitido.
    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    // Punto de entrada común de todos los tests de Feature.
    //
    // `parent::setUp()` construye la aplicación de Laravel y deja el
    // contenedor listo; solo después tiene sentido sustituir una implementación
    // del contenedor. Ejecutar el intercambio antes dejaría el swap sin
    // destino.
    //
    // `withoutVite()` reemplaza la instancia de Vite por una que devuelve una
    // cadena vacía. El motivo es que el suite no debe depender de
    // `npm run build`: sin el manifiesto de Vite, renderizar una vista Blade
    // falla con "Vite manifest not found", un error que se confunde con un
    // problema de frontend y esconde que lo que falta son assets compilados.
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }
}
