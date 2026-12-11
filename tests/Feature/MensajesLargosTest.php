<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Telegram rechaza mensajes de más de 4096 caracteres. Antes una búsqueda
 * amplia de inventario ("capacitores") armaba un mensaje enorme que nunca
 * llegaba.
 */
class MensajesLargosTest extends TestCase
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

    private function update(string $texto): array
    {
        return ['message' => ['chat' => ['id' => 111], 'from' => ['username' => 'prueba'], 'text' => $texto]];
    }

    private function textosEnviados(): array
    {
        return Http::recorded()
            ->map(fn ($par) => $par[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'))
            ->map(fn (Request $r) => $r['text'])
            ->values()
            ->all();
    }

    private function item(int $i): array
    {
        return [
            'num_componente' => "CAP-$i", 'componente' => "Capacitor número $i con un nombre largo", 'categoria' => 'Capacitor',
            'subcategoria' => 'Electrolítico', 'capacitancia_valor' => 10, 'capacitancia_unidad' => 'uF', 'voltaje' => 100,
            'resistencia_valor' => null, 'resistencia_unidad' => null, 'potencia_watts' => null,
            'stock' => $i, 'caja_locacion' => "Caja $i", 'proveedor' => 'Mouser', 'precio' => '0.50',
        ];
    }

    private function fakeInventario(array $respuesta): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true]),
            'generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([
                'accion' => 'inventario', 'categoria' => 'Capacitor',
            ])]]]]]]),
            self::API . '/api/wanda/inventario*' => Http::response($respuesta),
        ]);
    }

    public function test_un_mensaje_de_mas_de_4096_caracteres_se_parte_sin_perder_texto(): void
    {
        // Simula una API vieja que no limita: 40 resultados, ~7000 caracteres
        $items = array_map(fn ($i) => $this->item($i), range(1, 40));
        $this->fakeInventario(['total' => 40, 'resultados' => $items]);

        $this->postJson('/api/telegram/webhook', $this->update('capacitores'))->assertOk();

        $textos = $this->textosEnviados();
        $this->assertGreaterThan(1, count($textos));
        foreach ($textos as $t) {
            $this->assertLessThanOrEqual(4096, mb_strlen($t));
        }

        $completo = implode("\n", $textos);
        $this->assertStringContainsString('CAP-1`', $completo);
        $this->assertStringContainsString('CAP-40`', $completo);
    }

    public function test_si_la_api_limita_dice_cuantos_muestra_y_cuantos_faltan(): void
    {
        $items = array_map(fn ($i) => $this->item($i), range(1, 10));
        $this->fakeInventario(['total' => 57, 'mostrados' => 10, 'limite' => 10, 'resultados' => $items]);

        $this->postJson('/api/telegram/webhook', $this->update('capacitores'))->assertOk();

        $texto = implode("\n", $this->textosEnviados());
        $this->assertStringContainsString('mostrando 10 de 57', $texto);
        $this->assertStringContainsString('Hay 47 más', $texto);
    }

    public function test_un_mensaje_corto_se_manda_en_una_sola_parte(): void
    {
        $this->fakeInventario(['total' => 1, 'mostrados' => 1, 'limite' => 10, 'resultados' => [$this->item(1)]]);

        $this->postJson('/api/telegram/webhook', $this->update('capacitores'))->assertOk();

        $this->assertCount(1, $this->textosEnviados());
        $this->assertStringContainsString('(1 encontrados)', $this->textosEnviados()[0]);
    }
}
