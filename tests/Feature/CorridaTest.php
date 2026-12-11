<?php

namespace Tests\Feature;

use App\Prompts\WandaPrompt;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Las corridas de varios meses las calcula control-general (resumen-rango);
 * Gemini solo pide el rango y presenta lo que regresa la API.
 */
class CorridaTest extends TestCase
{
    private const API = 'https://cg.test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.allowed_users'           => '111',
            'app.wanda_api_url'           => self::API,
            'app.telegram_webhook_secret' => 'secreto-de-prueba',
        ]);
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'secreto-de-prueba');
    }

    private function gemini(array $parts): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => $parts]]]];
    }

    public function test_la_corrida_se_pide_en_una_sola_llamada_y_los_totales_llegan_intactos_a_gemini(): void
    {
        $totales = ['ingresos' => 1234.56, 'gastos' => 1000.01, 'balance' => 234.55];

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->gemini([['text' => json_encode(['accion' => 'resumen'])]]))
                ->push($this->gemini([['functionCall' => ['name' => 'obtener_corrida', 'args' => [
                    'desde' => '2026-01', 'hasta' => '2026-06', 'comparar' => 'anterior',
                ]]]]))
                ->push($this->gemini([['text' => 'Corrida enero-junio']])),
            self::API . '/api/wanda/resumen-rango*' => Http::response(['meses' => [], 'totales' => $totales]),
        ]);

        $this->postJson('/api/telegram/webhook', [
            'message' => ['chat' => ['id' => 111], 'from' => ['username' => 'prueba'], 'text' => 'dame la corrida de enero a junio vs el semestre anterior'],
        ])->assertOk();

        $rango = Http::recorded()->map(fn ($p) => $p[0])->filter(fn (Request $r) => str_contains($r->url(), '/api/wanda/resumen-rango'))->values();
        $this->assertCount(1, $rango);
        parse_str(parse_url($rango[0]->url(), PHP_URL_QUERY), $q);
        $this->assertSame(['desde' => '2026-01', 'hasta' => '2026-06', 'comparar' => 'anterior'], $q);

        $ultima = Http::recorded()->map(fn ($p) => $p[0])->filter(fn (Request $r) => str_contains($r->url(), 'generativelanguage'))->last();
        $respuesta = collect($ultima['contents'])->last()['parts'][0]['functionResponse'];
        $this->assertSame('obtener_corrida', $respuesta['name']);
        $this->assertSame($totales, $respuesta['response']['totales']);
    }

    public function test_el_prompt_prohibe_que_gemini_haga_cuentas_y_ya_no_pide_mes_por_mes(): void
    {
        $sistema = WandaPrompt::sistemaFinanciero('10/12/2026');

        $this->assertStringContainsString('obtener_corrida', $sistema);
        $this->assertStringContainsString('NUNCA sumes', $sistema);
        $this->assertStringNotContainsString('consulta cada mes por separado', $sistema);
        $this->assertContains('obtener_corrida', array_column(WandaPrompt::herramientas(), 'name'));
    }
}
