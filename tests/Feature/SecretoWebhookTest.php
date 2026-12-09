<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * El webhook solo acepta requests que traigan el secret_token registrado con
 * setWebhook. Sin esto, quien conociera un chat_id permitido podía falsificar
 * mensajes (los chat_id no son secretos).
 */
class SecretoWebhookTest extends TestCase
{
    private const SECRETO = 'secreto-de-prueba_123';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.allowed_users'           => '111',
            'app.telegram_token'          => 'token-bot',
            'app.telegram_webhook_secret' => self::SECRETO,
        ]);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['url' => 'https://x.test/api/telegram/webhook', 'pending_update_count' => 0]]),
            '*'                  => Http::response([], 500),
        ]);
    }

    private function mensaje(): array
    {
        return ['message' => ['chat' => ['id' => 111], 'from' => ['username' => 'prueba'], 'text' => 'cancelar']];
    }

    private function seRespondioPorTelegram(): bool
    {
        return Http::recorded()->contains(fn ($par) => str_contains($par[0]->url(), '/sendMessage'));
    }

    public function test_sin_header_se_rechaza_y_no_se_procesa(): void
    {
        $this->postJson('/api/telegram/webhook', $this->mensaje())->assertForbidden();

        $this->assertFalse($this->seRespondioPorTelegram());
    }

    public function test_con_header_equivocado_se_rechaza(): void
    {
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'otro')
            ->postJson('/api/telegram/webhook', $this->mensaje())
            ->assertForbidden();

        $this->assertFalse($this->seRespondioPorTelegram());
    }

    public function test_sin_secreto_configurado_se_rechaza_todo_y_queda_en_el_log(): void
    {
        config(['app.telegram_webhook_secret' => '']);
        Log::spy();

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', '')
            ->postJson('/api/telegram/webhook', $this->mensaje())
            ->assertForbidden();

        $this->assertFalse($this->seRespondioPorTelegram());
        Log::shouldHaveReceived('error')->withArgs(fn ($msg) => str_contains($msg, 'TELEGRAM_WEBHOOK_SECRET'));
    }

    public function test_el_rechazo_no_escribe_el_header_en_el_log(): void
    {
        Log::spy();

        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'valor-falsificado')
            ->postJson('/api/telegram/webhook', $this->mensaje())
            ->assertForbidden();

        Log::shouldHaveReceived('warning')->withArgs(
            fn ($msg, $ctx = []) => !str_contains(json_encode([$msg, $ctx]), 'valor-falsificado')
                && !str_contains(json_encode([$msg, $ctx]), self::SECRETO)
        );
    }

    public function test_con_el_header_correcto_pasa_a_la_lista_blanca(): void
    {
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', self::SECRETO)
            ->postJson('/api/telegram/webhook', $this->mensaje())
            ->assertOk();

        $this->assertTrue($this->seRespondioPorTelegram());
    }

    public function test_el_codigo_no_lee_env_directo(): void
    {
        $fuente = file_get_contents(app_path('Http/Middleware/VerificarSecretoTelegram.php'));

        $this->assertStringNotContainsString('env(', $fuente, 'Con config:cache env() devuelve vacío: usar config().');
    }

    public function test_el_comando_registra_el_webhook_con_el_secreto(): void
    {
        $this->artisan('wanda:registrar-webhook', ['url' => 'https://x.test/api/telegram/webhook'])
            ->assertSuccessful()
            ->doesntExpectOutputToContain(self::SECRETO)
            ->doesntExpectOutputToContain('token-bot');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/setWebhook')
            && $r['url'] === 'https://x.test/api/telegram/webhook'
            && $r['secret_token'] === self::SECRETO);
    }

    public function test_el_comando_no_registra_con_un_secreto_invalido(): void
    {
        config(['app.telegram_webhook_secret' => 'tiene espacios!']);

        $this->artisan('wanda:registrar-webhook', ['url' => 'https://x.test/api/telegram/webhook'])->assertFailed();

        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/setWebhook'));
    }

    public function test_el_comando_exige_https(): void
    {
        $this->artisan('wanda:registrar-webhook', ['url' => 'http://x.test/api/telegram/webhook'])->assertFailed();

        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/setWebhook'));
    }
}
