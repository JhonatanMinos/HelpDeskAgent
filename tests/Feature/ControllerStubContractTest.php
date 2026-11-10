<?php

use App\Http\Controllers\DeviceController;
use App\Http\Controllers\ProjectController;
use App\Http\Requests\StoreDeviceRequest;
use App\Http\Requests\UpdateDeviceRequest;
use App\Models\Device;
use App\Models\Project;
use Illuminate\Support\Facades\Route;

/**
 * Contrato de los controladores stub que no están registrados en rutas.
 *
 * `DeviceController` y el método `edit` de `ProjectController` siguen en el
 * árbol, pero ninguna ruta los invoca: son restos de un CRUD que nunca se
 * conectó. Este archivo es una guarda de arquitectura, no una prueba de
 * comportamiento. No verifica que los stubs "funcionen"; verifica que sigan
 * siendo inocuos.
 *
 * La idea que debe llevarse un lector: el código muerto no es neutral. Hoy un
 * stub no tiene ruta; mañana un refactor puede cablearlo sin que nadie repase
 * lo que hace. Declarar en un test qué es lo que ese código no debe hacer es
 * la única forma barata de que esa reactivación sea un fallo visible y no una
 * sorpresa en producción.
 *
 * Invariantes que este archivo fija:
 *   1. Cada stub devuelve `null` y no lanza excepciones.
 *   2. Ninguna llamada persiste ni modifica el modelo que recibe.
 *   3. Ninguna de esas acciones está registrada como ruta en la aplicación.
 */

// Recorre todas las acciones de `DeviceController` y el `edit` de
// `ProjectController` porque un stub aislado es inofensivo, mientras que un
// conjunto de stubs es un resto de funcionalidad que puede reactivarse por
// error. Las tres aserciones cubren modos de fallo distintos: que el stub
// devuelva algo, que guarde el modelo que recibe, o que una ruta lo invoque.
test('unregistered controller stubs retain their null result without changing models', function (string $controllerClass, string $method, array $arguments) {
    $controller = new $controllerClass;
    // Los modelos se construyen en memoria y nunca se guardan: `exists` sigue
    // en false y `getAttributes()` devuelve el estado original. Comparar ese
    // estado antes y después delata cualquier `save()` introducido en el stub.
    $models = array_filter($arguments, fn ($argument) => $argument instanceof Device || $argument instanceof Project);
    $before = array_map(fn ($model) => $model->getAttributes(), $models);

    expect($controller->$method(...$arguments))->toBeNull();
    expect(array_map(fn ($model) => $model->getAttributes(), $models))->toBe($before);
    expect(array_map(fn ($model) => $model->exists, $models))->each->toBeFalse();

    // `getActionName()` devuelve la referencia "Clase@método" con la que una
    // ruta resuelve su controlador. Compararla contra la acción del stub
    // verifica el registro real de rutas, ya compilado, sin depender de la URL.
    $action = $controllerClass.'@'.$method;
    expect(collect(Route::getRoutes())->contains(fn ($route) => $route->getActionName() === $action))->toBeFalse();
})->with([
    // El dataset se declara con closures (`fn () => [...]`) y no con arrays:
    // cada fila se evalúa al momento de correr el test, de modo que cada caso
    // recibe instancias nuevas de `Device` y `Project` en lugar de compartir
    // los mismos objetos entre filas.
    'device index' => fn () => [DeviceController::class, 'index', []],
    'device create' => fn () => [DeviceController::class, 'create', []],
    'device store' => fn () => [DeviceController::class, 'store', [new StoreDeviceRequest]],
    'device show' => fn () => [DeviceController::class, 'show', [new Device]],
    'device edit' => fn () => [DeviceController::class, 'edit', [new Device]],
    'device update' => fn () => [DeviceController::class, 'update', [new UpdateDeviceRequest, new Device]],
    'device destroy' => fn () => [DeviceController::class, 'destroy', [new Device]],
    'project edit' => fn () => [ProjectController::class, 'edit', [new Project]],
]);
