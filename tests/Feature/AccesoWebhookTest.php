<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * La lista blanca ALLOWED_USERS decide quién puede hablar con Wanda. Estas
 * pruebas existen porque una versión anterior dejaba entrar a TODOS cuando la
 * lista estaba vacía (o cuando la configuración estaba en caché).
 */
class AccesoWebhookTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        // El secret_token se prueba en SecretoWebhookTest; aquí siempre es válido.
        config(['app.telegram_webhook_secret' => 'secreto-de-prueba']);
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'secreto-de-prueba');

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true]),
            '*' => Http::response([], 500),
        ]);
    }

    private function mensaje(int|string $chatId, string $texto = 'cancelar'): array
    {
        return ['message' => ['chat' => ['id' => $chatId], 'from' => ['username' => 'prueba'], 'text' => $texto]];
    }

    private function textosEnviadosATelegram(): array
    {
        return Http::recorded()
            ->filter(fn ($par) => str_contains($par[0]->url(), 'api.telegram.org'))
            ->map(fn ($par) => $par[0]['text'] ?? '')
            ->values()
            ->all();
    }

    private function seLlamoAServiciosInternos(): bool
    {
        return Http::recorded()->contains(
            fn ($par) => str_contains($par[0]->url(), 'generativelanguage.googleapis.com')
                || (config('app.wanda_api_url') && str_contains($par[0]->url(), (string) config('app.wanda_api_url')))
        );
    }

    public function test_con_la_lista_vacia_nadie_entra(): void
    {
        config(['app.allowed_users' => '']);

        $this->postJson('/api/telegram/webhook', $this->mensaje(111, 'resumen de abril'))->assertOk();

        $this->assertSame(['🚫 No tienes acceso a Wanda.'], $this->textosEnviadosATelegram());
        $this->assertFalse($this->seLlamoAServiciosInternos(), 'Un chat sin acceso no debe llegar a Gemini ni a la API.');
    }

    public function test_con_la_lista_sin_definir_nadie_entra(): void
    {
        config(['app.allowed_users' => null]);

        $this->postJson('/api/telegram/webhook', $this->mensaje(111, 'resumen de abril'))->assertOk();

        $this->assertSame(['🚫 No tienes acceso a Wanda.'], $this->textosEnviadosATelegram());
        $this->assertFalse($this->seLlamoAServiciosInternos());
    }

    public function test_solo_comas_y_espacios_cuenta_como_vacia(): void
    {
        config(['app.allowed_users' => ' , ,, ']);

        $this->postJson('/api/telegram/webhook', $this->mensaje(111))->assertOk();

        $this->assertSame(['🚫 No tienes acceso a Wanda.'], $this->textosEnviadosATelegram());
    }

    public function test_un_chat_fuera_de_la_lista_es_rechazado_sin_procesar_nada(): void
    {
        config(['app.allowed_users' => '111,222']);

        $this->postJson('/api/telegram/webhook', $this->mensaje(999, 'quiero registrar un gasto'))->assertOk();

        $this->assertSame(['🚫 No tienes acceso a Wanda.'], $this->textosEnviadosATelegram());
        $this->assertFalse($this->seLlamoAServiciosInternos());
    }

    public function test_un_chat_de_la_lista_si_pasa(): void
    {
        config(['app.allowed_users' => '111,222']);

        $this->postJson('/api/telegram/webhook', $this->mensaje(222))->assertOk();

        $this->assertSame(['❌ Operación cancelada.'], $this->textosEnviadosATelegram());
    }

    public function test_tolera_espacios_alrededor_de_los_ids(): void
    {
        config(['app.allowed_users' => ' 111 , 222 ,333 ']);

        foreach ([111, 222, 333] as $id) {
            $this->postJson('/api/telegram/webhook', $this->mensaje($id))->assertOk();
        }

        $this->assertSame(['❌ Operación cancelada.', '❌ Operación cancelada.', '❌ Operación cancelada.'], $this->textosEnviadosATelegram());
    }

    public function test_la_comparacion_es_exacta_no_por_coincidencia_parcial(): void
    {
        config(['app.allowed_users' => '1234']);

        foreach ([123, 12345, 4, '1234 '] as $id) {
            $this->postJson('/api/telegram/webhook', $this->mensaje($id))->assertOk();
        }

        $this->assertSame(array_fill(0, 3, '🚫 No tienes acceso a Wanda.'), array_slice($this->textosEnviadosATelegram(), 0, 3));
    }

    public function test_un_id_negativo_de_grupo_tambien_se_compara_exacto(): void
    {
        config(['app.allowed_users' => '-1001234567890']);

        $this->postJson('/api/telegram/webhook', $this->mensaje(-1001234567890))->assertOk();

        $this->assertSame(['❌ Operación cancelada.'], $this->textosEnviadosATelegram());
    }

    public function test_un_mensaje_sin_chat_no_truena_ni_hace_nada(): void
    {
        config(['app.allowed_users' => '111']);

        $this->postJson('/api/telegram/webhook', ['message' => ['text' => 'hola']])->assertOk();
        $this->postJson('/api/telegram/webhook', [])->assertOk();

        $this->assertSame([], $this->textosEnviadosATelegram());
    }

    public function test_el_controlador_no_lee_env_directo_porque_con_config_cache_devuelve_vacio(): void
    {
        $tokens = token_get_all(file_get_contents(app_path('Http/Controllers/TelegramController.php')));
        $lineasConEnv = [];

        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[0] === T_STRING && $token[1] === 'env' && ($tokens[$i + 1] ?? null) === '(') {
                $lineasConEnv[] = $token[2];
            }
        }

        $this->assertSame([], $lineasConEnv, 'No uses env() en el controlador (líneas arriba): usa config(); con config:cache env() devuelve vacío.');
    }
}
