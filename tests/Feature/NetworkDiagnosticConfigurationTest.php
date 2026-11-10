<?php

use App\Services\NetworkDiagnosticService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Resolución de la configuración del diagnóstico de red.
 *
 * Este archivo no prueba que el ping funcione: prueba cómo se decide qué se
 * le pide al sistema operativo. El binario real de `ping` no puede usarse en
 * una prueba porque depende de la red del host y de la implementación
 * instalada (GNU, BSD, Windows), así que se lo sustituye por un script falso
 * que registra los argumentos que recibe. Sobre esa grabación se afirma la
 * línea de comandos completa, que es el contrato observable del servicio.
 *
 * Invariantes que este archivo fija:
 *
 *   1. La configuración se resuelve una sola vez, en el constructor, con un
 *      orden de precedencia explícito: argumento del constructor, luego
 *      `config/network.php`, y solo entonces el valor por defecto.
 *   2. Un argumento `null` significa "no lo fijes" y deja que el config
 *      responda; cualquier otro valor gana, incluido el `0`.
 *   3. El timeout se traduce de milisegundos a segundos enteros redondeando
 *      hacia arriba y con un piso de un segundo, así que nunca sale un
 *      `-W 0` hacia el sistema operativo.
 *   4. El contrato público de `pingIp` no cambia: devuelve siempre las claves
 *      `is_online` y `latency_ms`, también cuando la operación falla.
 */

// El `beforeEach` arma un entorno donde el `ping` del sistema operativo es un
// script falso y controlable, para que ninguna prueba dependa de la red real
// ni de la variante de `ping` instalada en la máquina.
beforeEach(function () {
    // `mktemp -d` crea un directorio aislado fuera del repositorio: la prueba
    // no deja artefactos en el árbol de trabajo y dos ejecuciones simultáneas
    // no se pisan.
    $temporaryDirectory = new Process(['mktemp', '-d', sys_get_temp_dir().'/helpdesk-ping-test.XXXXXX']);
    $temporaryDirectory->mustRun();
    $this->pingScratch = trim($temporaryDirectory->getOutput());
    $this->pingPath = [getenv('PATH'), $_ENV['PATH'] ?? null, $_SERVER['PATH'] ?? null];

    // El script falso graba cada argumento que recibe, uno por línea. Esa
    // grabación es la prueba: permite afirmar qué banderas se le pasan al
    // binario (`-c`, `-W` y la IP) sin depender de parsear una cadena.
    file_put_contents($this->pingScratch.'/ping', "#!/bin/sh\nprintf '%s\\n' \"\$@\" > ".escapeshellarg($this->pingScratch.'/arguments')."\nprintf 'time=2.5 ms\\n'\n");
    chmod($this->pingScratch.'/ping', 0755);

    // Anteponer el directorio del script falso al PATH hace que cualquier
    // proceso hijo resuelva `ping` contra el script falso y nunca contra el
    // binario real del host.
    $path = $this->pingScratch.PATH_SEPARATOR.$this->pingPath[0];
    putenv('PATH='.$path);
    $_ENV['PATH'] = $_SERVER['PATH'] = $path;
});

// La limpieza restaura el entorno con la mayor fidelidad posible: si una de
// las vías de entorno no tenía `PATH`, se la quita en lugar de inventar un
// valor, y el directorio temporal se elimina para no dejar rastros.
afterEach(function () {
    if (! isset($this->pingPath)) {
        return;
    }

    // Se comparan las tres vías de entorno una por una porque PHP las expone
    // de forma independiente y no siempre están sincronizadas entre sí.
    [$environment, $env, $server] = $this->pingPath;
    putenv($environment === false ? 'PATH' : 'PATH='.$environment);
    if ($env === null) {
        unset($_ENV['PATH']);
    } else {
        $_ENV['PATH'] = $env;
    }
    if ($server === null) {
        unset($_SERVER['PATH']);
    } else {
        $_SERVER['PATH'] = $server;
    }

    File::deleteDirectory($this->pingScratch);
});

// Contrato: la configuración del runtime se lee al construir el servicio y se
// traduce a las banderas que entiende el binario `ping`. El resultado público
// se afirma como array completo porque las claves exactas (`is_online` y
// `latency_ms`) son parte de la API que consume la interfaz.
// La conversión obliga a comparar valores exactos: 4200 ms se redondean hacia
// arriba a `-W 5`, porque `ping` recibe segundos enteros.
test('ping reads runtime configuration and preserves its public result', function () {
    config(['network.ping_timeout_ms' => 4200, 'network.ping_count' => 6]);

    expect((new NetworkDiagnosticService)->pingIp('192.0.2.10'))->toBe(['is_online' => true, 'latency_ms' => 3]);
    // La lista de argumentos se compara completa y en orden: el orden de las
    // banderas es parte de la línea de comandos que se entrega al sistema
    // operativo, no un detalle de formato.
    expect(file($this->pingScratch.'/arguments', FILE_IGNORE_NEW_LINES))->toBe(['-c', '6', '-W', '5', '192.0.2.10']);
});

// Contrato: los argumentos del constructor ganan sobre el config. El config se
// carga con valores deliberadamente distintos (4200 y 6) para que la aserción
// pueda distinguir "usó el config" de "usó el argumento": si la precedencia se
// invirtiera, la lista de argumentos sería la del config y la prueba fallaría.
test('explicit ping options take precedence over configuration', function () {
    config(['network.ping_timeout_ms' => 4200, 'network.ping_count' => 6]);

    expect((new NetworkDiagnosticService(2500, 4))->pingIp('192.0.2.11'))->toBe(['is_online' => true, 'latency_ms' => 3]);
    expect(file($this->pingScratch.'/arguments', FILE_IGNORE_NEW_LINES))->toBe(['-c', '4', '-W', '3', '192.0.2.11']);
});

// Contrato: los valores por defecto de `config/network.php` (800 ms y 2
// intentos) son comportamiento observable, porque son los que terminan en la
// línea de comandos. La prueba los fija en el config para que un cambio en ese
// archivo se detecte como una diferencia concreta en las banderas, y no como
// un fallo difuso más adelante.
test('ping retains its existing defaults', function () {
    config(['network.ping_timeout_ms' => 800, 'network.ping_count' => 2]);

    (new NetworkDiagnosticService)->pingIp('192.0.2.12');

    expect(file($this->pingScratch.'/arguments', FILE_IGNORE_NEW_LINES))->toBe(['-c', '2', '-W', '1', '192.0.2.12']);
});

// Contrato: una anulación parcial no borra la otra mitad. Un `null` en el
// constructor significa "no lo fijes" y deja que el config responda; cualquier
// valor numérico se respeta tal cual. El dataset recorre las dos mitades por
// separado (solo cantidad, solo timeout) porque el error clásico de esta
// resolución es leer el `null` como "usar el valor por defecto" y perder el
// valor que sí venía del config.
test('a partial override retains the other configured ping option', function (?int $timeout, ?int $count, array $expected) {
    config(['network.ping_timeout_ms' => 4200, 'network.ping_count' => 6]);

    (new NetworkDiagnosticService($timeout, $count))->pingIp('192.0.2.13');

    expect(file($this->pingScratch.'/arguments', FILE_IGNORE_NEW_LINES))->toBe($expected);
})->with([
    // Solo se anula la cantidad: el timeout (4200 ms, redondeados a 5 s)
    // sigue viniendo del config.
    'count only' => [null, 4, ['-c', '4', '-W', '5', '192.0.2.13']],
    // Solo se anula el timeout: la cantidad (6) sigue viniendo del config.
    'timeout only' => [1500, null, ['-c', '6', '-W', '2', '192.0.2.13']],
]);

// Contrato: cuando el proceso del sistema operativo no termina a tiempo, el
// fallo se convierte en un aviso en el log y en un resultado "offline", nunca
// en una excepción que escape hacia el llamador. El facade `Log` se mockea
// porque el mensaje exacto (con la IP consultada) y la clave `error` textual
// del contexto forman parte del contrato; `once()` impide además el doble
// aviso.
test('process timeout retains the warning and offline result', function () {
    // El script falso se reemplaza por uno que duerme 5 segundos, de modo que
    // el proceso nunca termina solo. El probe acota el proceso a
    // `segundos * count + 2`, así que con (0, 0) el límite es de 2 segundos y
    // lo que se ejercita es el timeout del proceso, no un binario roto.
    file_put_contents($this->pingScratch.'/ping', "#!/bin/sh\nexec /bin/sleep 5\n");
    Log::shouldReceive('warning')->once()->with('Ping falló para 192.0.2.16', Mockery::on(
        fn ($context) => isset($context['error']) && is_string($context['error']),
    ));

    expect((new NetworkDiagnosticService(0, 0))->pingIp('192.0.2.16'))->toBe(['is_online' => false, 'latency_ms' => null]);
});

// Contrato: un timeout no positivo nunca llega al sistema operativo como `-W
// 0`. La conversión aplica un piso de un segundo, porque un timeout de cero
// significa espera ilimitada en algunas implementaciones de `ping` y el
// diagnóstico quedaría colgado. El dataset usa el config y no el constructor a
// propósito: el `0` tiene que viajar desde el config hasta el `-W`.
test('ping preserves the minimum timeout', function (int $timeout) {
    config(['network.ping_timeout_ms' => $timeout, 'network.ping_count' => 2]);

    (new NetworkDiagnosticService)->pingIp('192.0.2.14');

    // Cero y negativo comparten resultado porque el piso de un segundo se
    // aplica después de cualquier valor: lo que llega al binario es siempre
    // `-W 1`.
    expect(file($this->pingScratch.'/arguments', FILE_IGNORE_NEW_LINES))->toBe(['-c', '2', '-W', '1', '192.0.2.14']);
})->with(['zero' => 0, 'negative' => -1]);

// Contrato: el parseo de la salida de `ping` y la traducción del código de
// salida a `is_online` no cambian al reconfigurar el servicio. El dataset
// cubre los tres desenlaces: una latencia menor a un milisegundo se publica
// como 1 ms (un 0 sería indistinguible de "no se midió"), una salida sin
// patrón de latencia deja `latency_ms` en null sin tirar el estado online, y
// un proceso fallido queda offline y sin latencia.
test('configured ping preserves parsing and failed-process results', function (string $output, int $exit, array $expected) {
    // El script falso se regenera por cada fila del dataset con la salida y el
    // código de salida de esa fila: el parseo se ejercita contra la salida
    // real de un proceso y no contra un doble de prueba.
    config(['network.ping_timeout_ms' => 800, 'network.ping_count' => 2]);
    file_put_contents($this->pingScratch.'/ping', "#!/bin/sh\nprintf '%s\\n' ".escapeshellarg($output)."\nexit $exit\n");

    expect((new NetworkDiagnosticService)->pingIp('192.0.2.15'))->toBe($expected);
})->with([
    // El patrón acepta el '<' que usan algunas implementaciones cuando la
    // medición es menor a un milisegundo.
    'less than one millisecond' => ['time<1 ms', 0, ['is_online' => true, 'latency_ms' => 1]],
    // Salida sin patrón de tiempo: el host responde, pero no hay medición.
    'no latency' => ['ok', 0, ['is_online' => true, 'latency_ms' => null]],
    // Código de salida distinto de cero: el proceso falló y su salida no es
    // confiable, así que la latencia que pudiera traer no se interpreta.
    'failed process' => ['time=2.5 ms', 1, ['is_online' => false, 'latency_ms' => null]],
]);
