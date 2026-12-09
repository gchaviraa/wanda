<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Arreglos de confiabilidad y velocidad de Wanda: updates repetidos de
 * Telegram, Markdown rechazado, sesiones que caducan, llave de Gemini fuera
 * de la URL y herramientas en paralelo.
 */
class ArreglosRapidosTest extends TestCase
{
    private const API = 'https://cg.test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.allowed_users'  => '111',
            'app.wanda_api_url'  => self::API,
            'app.gemini_api_key' => 'llave-secreta-gemini',
            'app.telegram_webhook_secret' => 'secreto-de-prueba',
        ]);
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'secreto-de-prueba');
    }

    private function update(string $texto, ?int $updateId = null): array
    {
        return array_filter([
            'update_id' => $updateId,
            'message'   => ['chat' => ['id' => 111], 'from' => ['username' => 'prueba'], 'text' => $texto],
        ], fn ($v) => $v !== null);
    }

    /** Respuesta de Gemini para el clasificador. */
    private function clasificacion(array $data): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => json_encode($data)]]]]]];
    }

    private function enviosATelegram(string $metodo = 'sendMessage')
    {
        return Http::recorded()
            ->map(fn ($par) => $par[0])
            ->filter(fn (Request $r) => str_contains($r->url(), "api.telegram.org") && str_ends_with($r->url(), "/{$metodo}"))
            ->values();
    }

    private function peticionesA(string $fragmento)
    {
        return Http::recorded()
            ->map(fn ($par) => $par[0])
            ->filter(fn (Request $r) => str_contains($r->url(), $fragmento))
            ->values();
    }

    public function test_un_update_repetido_no_modifica_el_stock_dos_veces(): void
    {
        Http::fake([
            'api.telegram.org/*'           => Http::response(['ok' => true]),
            'generativelanguage.googleapis.com/*' => Http::response($this->clasificacion([
                'accion' => 'modificar_stock', 'num_componente' => 'IRFB4227PBF', 'cantidad_stock' => 5,
            ])),
            self::API . '/api/wanda/inventario/stock' => Http::response([
                'componente' => 'IRFB4227PBF', 'stock_antes' => 1, 'stock_ahora' => 6,
            ]),
        ]);

        $this->postJson('/api/telegram/webhook', $this->update('agrega 5 al IRFB4227PBF', 9001))->assertOk();
        $this->postJson('/api/telegram/webhook', $this->update('agrega 5 al IRFB4227PBF', 9001))->assertOk();

        $this->assertCount(1, $this->peticionesA('/api/wanda/inventario/stock'));
    }

    public function test_updates_distintos_si_se_procesan(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true]),
            '*'                  => Http::response([], 500),
        ]);

        $this->postJson('/api/telegram/webhook', $this->update('cancelar', 1))->assertOk();
        $this->postJson('/api/telegram/webhook', $this->update('cancelar', 2))->assertOk();

        $this->assertCount(2, $this->enviosATelegram());
    }

    public function test_si_telegram_rechaza_el_markdown_se_reenvia_como_texto_plano(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::sequence()
                ->push(['ok' => false, 'description' => "Bad Request: can't parse entities"], 400)
                ->push(['ok' => true]),
            '*' => Http::response([], 500),
        ]);

        $this->postJson('/api/telegram/webhook', $this->update('cancelar'))->assertOk();

        $envios = $this->enviosATelegram();
        $this->assertCount(2, $envios);
        $this->assertSame('Markdown', $envios[0]['parse_mode']);
        $this->assertArrayNotHasKey('parse_mode', $envios[1]->data());
        $this->assertSame($envios[0]['text'], $envios[1]['text']);
    }

    public function test_el_cuestionario_caduca_y_no_se_traga_la_siguiente_pregunta(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'generativelanguage.googleapis.com/*' => Http::response($this->clasificacion(['accion' => 'nuevo_movimiento'])),
        ]);

        $this->postJson('/api/telegram/webhook', $this->update('quiero registrar un gasto'))->assertOk();

        // Dentro del plazo, "gasto" es la respuesta al paso "tipo"
        $this->travel(10)->minutes();
        $this->postJson('/api/telegram/webhook', $this->update('gasto'))->assertOk();
        $this->assertStringContainsString('¿Cuánto?', $this->enviosATelegram()->last()['text']);

        // Abandonado más de 15 minutos: el siguiente mensaje vuelve a pasar por Gemini
        $this->travel(16)->minutes();
        $antes = $this->peticionesA('generativelanguage.googleapis.com')->count();
        $this->postJson('/api/telegram/webhook', $this->update('cómo vamos este mes'))->assertOk();

        $this->assertSame($antes + 1, $this->peticionesA('generativelanguage.googleapis.com')->count());
    }

    public function test_la_llave_de_gemini_va_en_el_header_y_el_clasificador_no_piensa(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'generativelanguage.googleapis.com/*' => Http::response($this->clasificacion(['accion' => 'desconocido'])),
        ]);

        $this->postJson('/api/telegram/webhook', $this->update('hola'))->assertOk();

        $gemini = $this->peticionesA('generativelanguage.googleapis.com')->first();
        $this->assertStringNotContainsString('llave-secreta-gemini', $gemini->url());
        $this->assertSame(['llave-secreta-gemini'], $gemini->header('x-goog-api-key'));
        $this->assertSame(0, $gemini['generationConfig']['thinkingConfig']['thinkingBudget']);
        $this->assertSame('application/json', $gemini['generationConfig']['responseMimeType']);
    }

    public function test_muestra_escribiendo_mientras_trabaja(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'generativelanguage.googleapis.com/*' => Http::response($this->clasificacion(['accion' => 'desconocido'])),
        ]);

        $this->postJson('/api/telegram/webhook', $this->update('hola'))->assertOk();

        $this->assertSame('typing', $this->enviosATelegram('sendChatAction')->first()['action']);
    }

    public function test_varias_herramientas_en_una_vuelta_se_consultan_y_regresan_en_orden(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->clasificacion(['accion' => 'resumen']))
                ->push(['candidates' => [['content' => ['role' => 'model', 'parts' => [
                    ['functionCall' => ['name' => 'obtener_resumen_mensual', 'args' => ['mes' => 4, 'anio' => 2026]]],
                    ['functionCall' => ['name' => 'obtener_resumen_mensual', 'args' => ['mes' => 5, 'anio' => 2026]]],
                    ['functionCall' => ['name' => 'no_existe', 'args' => []]],
                ]]]]])
                ->push(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'Abril vs mayo']]]]]]),
            self::API . '/api/wanda/resumen*' => function (Request $r) {
                parse_str(parse_url($r->url(), PHP_URL_QUERY), $q);
                return Http::response(['mes' => (int) $q['mes'], 'ingresos' => 100 * $q['mes']]);
            },
        ]);

        $this->postJson('/api/telegram/webhook', $this->update('compárame abril y mayo'))->assertOk();

        $this->assertCount(2, $this->peticionesA('/api/wanda/resumen'));

        // La tercera llamada a Gemini lleva los resultados en el orden pedido
        $ultima     = $this->peticionesA('generativelanguage.googleapis.com')->last();
        $respuestas = collect($ultima['contents'])->last()['parts'];
        $this->assertSame(4, $respuestas[0]['functionResponse']['response']['mes']);
        $this->assertSame(5, $respuestas[1]['functionResponse']['response']['mes']);
        $this->assertSame('Herramienta no encontrada', $respuestas[2]['functionResponse']['response']['error']);

        $this->assertSame('Abril vs mayo', $this->enviosATelegram()->last()['text']);
    }
}
