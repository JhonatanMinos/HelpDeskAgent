<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Configuración global del runner de Pest.
 *
 * Este archivo no contiene tests: es el lugar donde el proyecto decide con
 * qué clase base y con qué traits se ejecutan las pruebas de cada directorio.
 * Todo el suite depende de lo que se declara en este archivo, de modo que
 * cualquier cambio aquí cambia el comportamiento de todos los tests a la vez.
 *
 * Invariantes que este archivo fija:
 *   1. Los tests de `Feature` se ejecutan sobre `Tests\TestCase` y no sobre
 *      `PHPUnit\Framework\TestCase`: sin esa clase no hay aplicación de
 *      Laravel, y con ella se pierde el aislamiento de la base de datos.
 *   2. `RefreshDatabase` se aplica únicamente a `Feature`, de modo que la base
 *      de datos queda limpia en cada test sin obligar a `tests/Unit` a pagar
 *      el arranque de la aplicación.
 *   3. Las expectativas extendidas y los helpers registrados aquí son de
 *      alcance global: alcanzan a todo el suite, no solo al archivo que los
 *      declara.
 */

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

// Configuración propia del proyecto. El bloque anterior es la plantilla de
// Laravel y se conserva como referencia del comportamiento por defecto.
//
// `extend(TestCase::class)` cambia la clase base de los tests de `Feature` por
// `Tests\TestCase`, que construye la aplicación de Laravel y resuelve el
// contenedor de dependencias.
//
// `use(RefreshDatabase::class)` aplica ese trait a la misma clase: la base de
// datos se migra una vez por proceso y cada test queda dentro de una
// transacción que se revierte al terminar. Sin ese trait, un test hereda las
// filas del anterior y el suite empieza a depender del orden de ejecución.
//
// `in('Feature')` acota todo a ese directorio: `tests/Unit` sigue corriendo
// contra `PHPUnit\Framework\TestCase`, sin aplicación de Laravel.
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

// Extensión global de la API de expectativas: `expect()->extend()` registra un
// método que queda disponible en cualquier test del suite, sin importar el
// archivo donde se lo definió.
//
// `toBeOne` viene de la plantilla de Laravel y no lo usa ningún test del
// proyecto. Se conserva registrado por compatibilidad con la plantilla, no
// como una expectativa propia.
expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

// Helper global: Pest carga este archivo antes de ejecutar los tests, así que
// la función queda disponible en cualquier test sin necesidad de importarla.
//
// Es código muerto en este proyecto: ningún test llama a `something()`. Se
// conserva porque forma parte de la plantilla de Laravel y eliminar un helper
// global no aporta nada; su presencia no afecta a la suite.
function something()
{
    // ..
}
