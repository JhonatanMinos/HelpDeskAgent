<?php

use App\Http\Middleware\VerifyTelegramWebhook;
use App\Services\TelegramBotOrchestrator;
use App\Services\TelegramService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

/**
 * Contrato de la integración con Telegram.
 *
 * Telegram llega a la aplicación incompleto y apagado por defecto. Estos tests
 * fijan qué significa "apagado" y por qué esa diferencia importa: una
 * integración deshabilitada tiene que ser inerte, no solamente ausente. No
 * alcanza con que la pantalla no muestre nada: el webhook no puede responder,
 * el servicio no puede salir a la red y el comando de registro no puede
 * contactar a la API de Telegram.
 *
 * Invariantes que este archivo protege:
 *
 *   1. con la integración apagada, el webhook responde 404 antes de resolver
 *      el orquestador, y no escribe ni despacha nada;
 *   2. sin token válido o con la feature apagada, TelegramService no hace
 *      ninguna petición saliente y devuelve `false`;
 *   3. con la integración habilitada, el webhook exige el secreto compartido y
 *      solo atiende actualizaciones con texto;
 *   4. el comando `telegram:set-webhook` falla con un mensaje explicativo y
 *      sin contactar a Telegram cuando falta la habilitación o el secreto.
 */

// Preparación común: la integración queda apagada, el cliente HTTP es un doble
// que registra las salidas y el orquestador está enlazado a un closure que
// revienta. Esa última pieza es la importante: si algún camino intenta
// resolver el orquestador con la integración apagada, el test falla de forma
// ruidosa en vez de dejar pasar el efecto secundario.
beforeEach(function () {
    // `Env::getRepository()->set` escribe en el repositorio de variables de
    // entorno, que es de donde lee la configuración de la aplicación.
    Env::getRepository()->set('TELEGRAM_BOT_TOKEN', 'test-token');
    Env::getRepository()->set('TELEGRAM_WEBHOOK_SECRET', 'test-secret');
    config([
        'services.telegram.enabled' => false,
        'services.telegram.bot_token' => 'test-token',
        'services.telegram.webhook_secret' => 'test-secret',
    ]);
    // Http::fake() no bloquea nada: intercepta cada petición saliente y la
    // guarda, de modo que `assertNothingSent()` puede probarlo.
    Http::fake();
    // El servicio se instancia con un token fijo para que las URLs que se
    // construyen sean predecibles.
    $this->app->instance(TelegramService::class, new TelegramService('test-token'));
    $this->app->bind(TelegramBotOrchestrator::class, function () {
        throw new LogicException('Disabled or unauthenticated Telegram must not resolve its orchestrator.');
    });
});

// Con la integración apagada, la ruta del webhook no existe: el middleware
// corta con 404 antes de que el controlador llegue a resolver el orquestador.
// El 404 (y no un 403) evita confirmar que la ruta está publicada. Además se
// comprueba que no quedaron conversaciones, no se salió a la red y no se
// escribió nada.
test('disabled Telegram rejects webhook input before resolving incomplete services', function () {
    $this->postJson(route('telegram.webhook'), [
        'message' => ['chat' => ['id' => 42], 'text' => 'Hello'],
    ], ['X-Telegram-Bot-Api-Secret-Token' => 'test-secret'])->assertNotFound();

    $this->assertDatabaseCount('telegram_conversations', 0);
    $this->assertDatabaseCount('telegram_messages', 0);
    Http::assertNothingSent();
});

// Estar apagado también significa no hablar con el exterior: los dos métodos
// del servicio devuelven `false` sin construir ninguna petición. La diferencia
// con "no hay integración" es justamente esta: el servicio existe y se puede
// llamar, pero no hace nada.
test('disabled Telegram does not send messages or register webhooks', function () {
    $telegram = $this->app->make(TelegramService::class);

    expect($telegram->sendMessage('42', 'Hello'))->toBeFalse()
        ->and($telegram->setWebhook('https://example.test/api/webhooks/telegram', 'test-secret'))->toBeFalse();
    Http::assertNothingSent();
});

// El registro del webhook es la puerta de entrada de la integración en
// producción. Con la integración apagada tiene que fallar de forma explícita
// —código de salida de error y un mensaje que lo dice— y no registrar nada en
// Telegram: un comando que terminara en silencio dejaría al operador creyendo
// que el webhook quedó activo.
test('webhook registration explains that Telegram is disabled and makes no requests', function () {
    $this->artisan('telegram:set-webhook')
        ->expectsOutputToContain('Telegram está deshabilitado. No se registró ningún webhook.')
        ->assertExitCode(Command::FAILURE);

    Http::assertNothingSent();
});

// Ya habilitada, la integración sigue siendo ciega sin el secreto compartido:
// sin secreto configurado, o con un secreto distinto al de la cabecera, el
// middleware corta con 403. La comparación es en tiempo constante y ocurre
// antes de resolver el orquestador, así que un request no autenticado no llega
// a tocar nada.
test('enabled webhook rejects missing and invalid secrets before resolving its orchestrator', function () {
    config(['services.telegram.enabled' => true, 'services.telegram.webhook_secret' => '']);
    $this->postJson(route('telegram.webhook'))->assertForbidden();

    config(['services.telegram.webhook_secret' => 'test-secret']);
    $this->postJson(route('telegram.webhook'), [], [
        'X-Telegram-Bot-Api-Secret-Token' => 'wrong-secret',
    ])->assertForbidden();

    Http::assertNothingSent();
});

// El camino completo: con la integración habilitada y el secreto correcto, el
// mensaje llega al orquestador con el chat, el texto y el nombre del remitente
// ya normalizados, y la respuesta es un "ok" plano, que es lo que Telegram
// espera para no reintentar la entrega. Al final se apaga la feature y el
// mismo request pasa a 404: la bandera se consulta en cada request, no se
// cachea al arrancar.
test('enabled authenticated webhook preserves message handling and responds ok', function () {
    config(['services.telegram.enabled' => true]);
    // `once()` con argumentos exactos: no alcanza con que el orquestador
    // reciba algo, tiene que recibir exactamente ese chat, ese texto y ese
    // nombre.
    $orchestrator = Mockery::mock(TelegramBotOrchestrator::class);
    $orchestrator->shouldReceive('handleIncomingMessage')->once()->with('42', 'Hello', 'Alex');
    $this->app->instance(TelegramBotOrchestrator::class, $orchestrator);

    $payload = ['message' => [
        'chat' => ['id' => 42],
        'text' => 'Hello',
        'from' => ['first_name' => 'Alex'],
    ]];
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'test-secret'];
    $this->postJson(route('telegram.webhook'), $payload, $headers)->assertOk()->assertSee('ok');

    config(['services.telegram.enabled' => false]);
    $this->postJson(route('telegram.webhook'), $payload, $headers)->assertNotFound();

    Http::assertNothingSent();
});

// Las actualizaciones sin texto (stickers, fotos, comandos) se responden con
// "ok" pero no se delegan: el orquestador no debe recibir nada. Responder "ok"
// igual es lo que evita que Telegram reintente la entrega indefinidamente.
test('enabled webhook still ignores updates without text', function () {
    config(['services.telegram.enabled' => true]);
    $orchestrator = Mockery::mock(TelegramBotOrchestrator::class);
    $orchestrator->shouldNotReceive('handleIncomingMessage');
    $this->app->instance(TelegramBotOrchestrator::class, $orchestrator);

    $this->postJson(route('telegram.webhook'), [], [
        'X-Telegram-Bot-Api-Secret-Token' => 'test-secret',
    ])->assertOk()->assertSee('ok');
});

// El lado saliente, ahora sí habilitado: se comprueba la URL exacta que se
// arma con el token y el cuerpo del POST (chat, texto y parse_mode). El
// `toBeTrue()` solo confirma que la llamada salió; sin fijar el payload, un
// cambio accidental en los parámetros se llevaría sin avisar.
test('explicitly enabled outbound messages retain their API payload', function () {
    config(['services.telegram.enabled' => true]);

    expect($this->app->make(TelegramService::class)->sendMessage('42', 'Hello'))->toBeTrue();
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.telegram.org/bottest-token/sendMessage'
        && $request['chat_id'] === '42'
        && $request['text'] === 'Hello'
        && $request['parse_mode'] === 'Markdown');
});

// El registro del webhook, habilitado: el comando informa la URL que quedó
// registrada y envía a la API esa URL junto con el secreto que Telegram
// exigirá después en cada callback. Se fijan los tres valores porque un
// `secret_token` distinto entre la API y el middleware cortaría todos los
// mensajes sin error visible.
test('explicitly enabled webhook registration retains its command feedback and API payload', function () {
    config(['services.telegram.enabled' => true]);
    $url = route('telegram.webhook');

    $this->artisan('telegram:set-webhook')
        ->expectsOutputToContain("Webhook registrado: {$url}")
        ->assertExitCode(Command::SUCCESS);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.telegram.org/bottest-token/setWebhook'
        && $request['url'] === $url
        && $request['secret_token'] === 'test-secret');
});

// Habilitar no alcanza para registrar: falta el secreto. El comando tiene que
// fallar antes de llamar a la API, porque un webhook registrado sin secreto
// dejaría una puerta abierta que cualquiera podría invocar.
test('enabled webhook registration refuses missing credentials without contacting Telegram', function () {
    config(['services.telegram.enabled' => true, 'services.telegram.webhook_secret' => '']);

    $this->artisan('telegram:set-webhook')
        ->expectsOutputToContain('Falta configurar TELEGRAM_WEBHOOK_SECRET.')
        ->assertExitCode(Command::FAILURE);

    Http::assertNothingSent();
});

// El otro requisito del lado saliente: sin token de bot no hay contra qué
// construir la URL de la API. El servicio se construye explícitamente sin
// token para que la configuración no lo tape, y aun así no sale nada.
test('enabled Telegram without a bot token makes no outbound requests', function () {
    config(['services.telegram.enabled' => true, 'services.telegram.bot_token' => '']);
    $telegram = new TelegramService;

    expect($telegram->sendMessage('42', 'Hello'))->toBeFalse()
        ->and($telegram->setWebhook('https://example.test/api/webhooks/telegram', 'test-secret'))->toBeFalse();
    Http::assertNothingSent();
});

// La invariante más fuerte del archivo: un request rechazado no deja rastro.
// El hash recorre todas las tablas antes y después, así que cualquier
// escritura —aunque no se verifique después— hace fallar el test. Los tres
// escenarios cubren las tres formas de rechazo: integración apagada (404) y,
// ya habilitada, secreto ausente o incorrecto (403).
test('rejected Telegram requests preserve all data and dispatch no jobs', function () {
    Queue::fake();
    // El hash serializa todas las filas de todas las tablas: "no cambió nada"
    // se convierte en una comparación de una sola línea, sin enumerar cada
    // columna que podría haber sido escrita.
    $stateHash = function (): string {
        $state = [];

        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name") as $table) {
            $state[$table->name] = DB::table($table->name)->get()->toArray();
        }

        return hash('sha256', serialize($state));
    };

    // Los tres escenarios se ejecutan en el mismo test porque la garantía es
    // la misma en todos: nada se escribe, nada se despacha y nada sale a la
    // red.
    foreach ([[false, '', 404], [true, '', 403], [true, 'test-secret', 403]] as [$enabled, $secret, $status]) {
        config(['services.telegram.enabled' => $enabled, 'services.telegram.webhook_secret' => $secret]);
        $before = $stateHash();

        $this->postJson(route('telegram.webhook'), [
            'message' => ['chat' => ['id' => 42], 'text' => 'Do not process'],
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'wrong-secret'])->assertStatus($status);

        expect($stateHash())->toBe($before);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }
});

// La ruta del webhook se publica en `routes/api.php` con su middleware
// protector. Compilar las rutas y revisar ese middleware ata el test a la
// definición compilada, que es la que se cachea en producción: si alguien
// quita el guard, el test falla aunque en desarrollo todo pareciera correcto.
test('compiled webhook routes retain the Telegram guard', function () {
    $routes = Route::getRoutes()->compile();

    expect($routes['attributes']['telegram.webhook']['action']['middleware'])
        ->toContain(VerifyTelegramWebhook::class);
});
