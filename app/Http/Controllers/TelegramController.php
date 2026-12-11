<?php

namespace App\Http\Controllers;

use App\Prompts\WandaPrompt;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class TelegramController extends Controller
{
    private $token;
    private $wandaUrl;
    private $wandaToken;
    private $geminiKey;

    public function __construct()
    {
        $this->token      = config('app.telegram_token');
        $this->wandaUrl   = config('app.wanda_api_url');
        $this->wandaToken = config('app.wanda_token');
        $this->geminiKey  = config('app.gemini_api_key');
    }

    // ─────────────────────────────────────────────────────
    // WEBHOOK PRINCIPAL
    // Punto de entrada de todos los mensajes de Telegram.
    // ─────────────────────────────────────────────────────

    public function webhook(Request $request)
    {
        $message = $request->input('message');
        if (!$message) return response()->json(['ok' => true]);

        $chatId = data_get($message, 'chat.id');
        if ($chatId === null) return response()->json(['ok' => true]);

        // Lista blanca. Falla CERRADO: si ALLOWED_USERS está vacío o mal puesto,
        // nadie entra (antes, vacío = todos entraban).
        $allowedUsers = $this->usuariosPermitidos();

        if (empty($allowedUsers)) {
            logger()->error('Wanda: ALLOWED_USERS está vacío o no se pudo leer; se rechaza a todos los chats.');
        }

        if (!in_array((string) $chatId, $allowedUsers, true)) {
            logger()->warning('Wanda: chat no autorizado', [
                'chat_id'  => $chatId,
                'username' => data_get($message, 'from.username'),
            ]);
            $this->sendMessage($chatId, "🚫 No tienes acceso a Wanda.");
            return response()->json(['ok' => true]);
        }

        // Telegram reenvía el mismo update si no recibe un 200 a tiempo. Sin
        // esto, "agrega 5 al X" o un movimiento se podían aplicar dos veces.
        $updateId = $request->input('update_id');
        if ($updateId !== null && !$this->cache()->add("wanda:update:{$updateId}", true, now()->addDay())) {
            logger()->info('Wanda: update repetido ignorado', ['update_id' => $updateId]);
            return response()->json(['ok' => true]);
        }

        $texto = trim($message['text'] ?? '');

        // "cancelar" termina cualquier flujo activo
        if (strtolower($texto) === 'cancelar') {
            $this->borrarSesion($chatId);
            $this->sendMessage($chatId, "❌ Operación cancelada.");
            return response()->json(['ok' => true]);
        }

        // Si hay un cuestionario en curso, continuar con él
        $sesion = $this->getSesion($chatId);
        if ($sesion && $sesion['flujo'] === 'nuevo_movimiento') {
            $this->procesarMovimiento($chatId, $texto, $sesion);
            return response()->json(['ok' => true]);
        }

        // Pedirle a Gemini que interprete el mensaje
        $this->enviarEscribiendo($chatId);
        $resultado = $this->preguntarGemini($texto);
        $accion    = $resultado['accion'];

        switch ($accion) {
            case 'resumen':
            case 'resumen_anual':
                $this->consultarFinanciero($chatId, $texto);
                break;

            case 'nuevo_movimiento':
                $this->setSesion($chatId, ['flujo' => 'nuevo_movimiento', 'paso' => 'tipo']);
                $this->sendMessage($chatId, "📝 *Nuevo movimiento*\n\n¿Qué tipo es?\n\nEscribe *ingreso*, *gasto*, *pago_tarjeta*, *transferencia_savings* o *retiro_savings*\n\n_(Escribe *cancelar* en cualquier momento para salir)_");
                break;

            case 'inventario':
                if (empty($resultado['busqueda']) && empty($resultado['categoria'])) {
                    $this->sendMessage($chatId, "🔍 ¿Qué componente quieres buscar?");
                } else {
                    $this->responderInventario($chatId, $resultado);
                }
                break;

            case 'modificar_stock':
                if (empty($resultado['num_componente']) || $resultado['cantidad_stock'] === null) {
                    $this->sendMessage($chatId, "⚠️ Necesito el número de componente y la cantidad. Ejemplo: *agrega 5 al IRFB4227PBF*");
                } else {
                    $this->modificarStock($chatId, $resultado['num_componente'], $resultado['cantidad_stock']);
                }
                break;

            default:
                $this->sendMessage($chatId, "👋 Hola, soy Wanda\n\nPuedo ayudarte con:\n\n📊 *Ver resumen* — ingresos y gastos del mes o del año\n📅 *Cortes mensuales* — si un mes ya está cerrado y sus cifras\n💰 *Pendientes de cobro* — cuánto deben los clientes y el balance neto\n📝 *Nuevo movimiento* — registrar un ingreso o gasto\n🔍 *Inventario* — buscar stock de componentes\n📦 *Modificar stock* — agregar o quitar unidades\n\n_(Escribe *cancelar* para cancelar cualquier operación)_");
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Chat IDs permitidos, de config('app.allowed_users') (nunca env() aquí: con
     * config:cache env() devuelve vacío). Tolera espacios: "111, 222 ,333".
     */
    private function usuariosPermitidos(): array
    {
        $ids = array_map('trim', explode(',', (string) config('app.allowed_users')));

        return array_values(array_filter($ids, fn ($id) => $id !== ''));
    }

    // ─────────────────────────────────────────────────────
    // GEMINI
    // Interpreta el mensaje del usuario y decide qué hacer.
    // ─────────────────────────────────────────────────────

    private const GEMINI_MODELO = 'gemini-2.5-flash';

    /**
     * La llave va en el header x-goog-api-key y no en la URL: si la conexión
     * falla, el mensaje de la excepción incluye la URL y se escribía en el log.
     */
    private function llamarGemini(array $payload, int $timeout)
    {
        return Http::timeout($timeout)
            ->retry(3, 500)
            ->withHeaders(['x-goog-api-key' => $this->geminiKey])
            ->post('https://generativelanguage.googleapis.com/v1beta/models/' . self::GEMINI_MODELO . ':generateContent', $payload);
    }

    private function preguntarGemini($mensaje)
    {
        $prompt = WandaPrompt::clasificar($mensaje, now()->format('d/m/Y'));

        try {
            // Clasificar no necesita "pensar": sin thinking responde en una
            // fracción del tiempo. responseMimeType obliga a devolver JSON puro.
            $response = $this->llamarGemini([
                'contents'         => [['parts' => [['text' => $prompt]]]],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'thinkingConfig'   => ['thinkingBudget' => 0],
                ],
            ], 10);

            $texto = $response->json()['candidates'][0]['content']['parts'][0]['text'] ?? '{"accion":"desconocido"}';
            $texto = trim(str_replace(['```json', '```'], '', $texto));
            $data  = json_decode($texto, true) ?: [];

            $resultado = [
                'accion'       => $data['accion']      ?? 'desconocido',
                'mes'          => $data['mes']          ?? null,
                'anio'         => $data['anio']         ?? null,
                'mes_relativo' => $data['mes_relativo'] ?? false,
                'busqueda'     => $data['busqueda']     ?? null,
                'num_componente'  => $data['num_componente']  ?? null,
                'cantidad_stock'  => $data['cantidad_stock']  ?? null,
                'categoria'       => $data['categoria']       ?? null,
                'subcategoria'        => $data['subcategoria']        ?? null,
                'capacitancia_valor'  => $data['capacitancia_valor']  ?? null,
                'capacitancia_unidad' => $data['capacitancia_unidad'] ?? null,
                'voltaje'             => $data['voltaje']             ?? null,
                'resistencia_valor'   => $data['resistencia_valor']   ?? null,
                'resistencia_unidad'  => $data['resistencia_unidad']  ?? null,
                'potencia_watts'      => $data['potencia_watts']      ?? null,
            ];

            //logger('Gemini resultado: ' . json_encode($resultado));

            return $resultado;

        } catch (\Exception $e) {
            logger('Gemini error: ' . $e->getMessage());
            return ['accion' => 'desconocido', 'mes' => null, 'anio' => null, 'mes_relativo' => false, 'busqueda' => null];
        }
    }

    private function generarComentario($data)
    {
        $prompt = WandaPrompt::comentarioResumen($data);

        try {
            $response = $this->llamarGemini(['contents' => [['parts' => [['text' => $prompt]]]]], 10);

            return trim($response->json()['candidates'][0]['content']['parts'][0]['text'] ?? '');

        } catch (\Exception $e) {
            return '';
        }
    }

    // ─────────────────────────────────────────────────────
    // CONSULTA FINANCIERA CON FUNCTION CALLING
    // Gemini decide qué datos necesita y Wanda los consulta.
    // ─────────────────────────────────────────────────────

    private function consultarFinanciero($chatId, $texto)
    {
        $mensajes = [
            ['role' => 'user', 'parts' => [['text' => $texto]]]
        ];

        try {
            // Máximo 5 iteraciones para evitar loops infinitos
            for ($i = 0; $i < 5; $i++) {

                // Aquí sí se deja el "pensamiento" de Gemini: hoy él compara y
                // suma meses en las corridas, y quitarlo arriesga cifras mal.
                $this->enviarEscribiendo($chatId);
                $response = $this->llamarGemini([
                    'system_instruction' => ['parts' => [['text' => WandaPrompt::sistemaFinanciero(now()->format('d/m/Y'))]]],
                    'contents'           => $mensajes,
                    'tools'              => [['function_declarations' => WandaPrompt::herramientas()]],
                ], 30);

                $candidate = $response->json()['candidates'][0]['content'] ?? null;
                if (!$candidate) break;

                $mensajes[] = $this->normalizarFunctionCallArgs($candidate);

                $parts        = $candidate['parts'] ?? [];
                $textoPart    = collect($parts)->first(fn($p) => isset($p['text']));
                $funcionParts = collect($parts)->filter(fn($p) => isset($p['functionCall']));

                // Si Gemini responde con texto es la respuesta final
                if ($textoPart) {
                    $this->sendMessage($chatId, $textoPart['text']);
                    return;
                }

                // Si hay function calls, ejecutarlas todas
                if ($funcionParts->isNotEmpty()) {
                    $llamadas   = $funcionParts->map(fn ($p) => [
                        'name' => $p['functionCall']['name'],
                        'args' => (array) ($p['functionCall']['args'] ?? []),
                    ])->values()->all();
                    $respuestas = $this->ejecutarHerramientas($llamadas);

                    $resultados = [];
                    foreach ($llamadas as $i => $llamada) {
                        $resultados[] = [
                            'functionResponse' => [
                                'name'     => $llamada['name'],
                                'response' => $respuestas[$i],
                            ]
                        ];
                    }

                    // Devolver todos los resultados a Gemini en un solo mensaje
                    $mensajes[] = [
                        'role'  => 'user',
                        'parts' => $resultados,
                    ];
                } else {
                    break;
                }
            }
        } catch (\Exception $e) {
            logger('consultarFinanciero error: ' . $e->getMessage());
            $this->sendMessage($chatId, "⚠️ No pude conectar con el servidor. Intenta de nuevo.");
            return;
        }

        $this->sendMessage($chatId, "⚠️ No pude procesar tu consulta. Intenta de nuevo.");
    }

    /**
     * Cuando Gemini llama una herramienta sin parámetros (ej.
     * obtener_pendientes_cobro), regresa "args": {} en su respuesta. PHP
     * decodifica ese objeto vacío como un arreglo [], y al reenviarlo tal
     * cual en el siguiente turno de la conversación, json_encode lo vuelve
     * a mandar como [] (arreglo) en vez de {} (objeto) — Gemini rechaza esa
     * forma con un 400 "Unknown name args". Aquí se fuerza de vuelta a
     * objeto antes de reenviarlo.
     */
    private function normalizarFunctionCallArgs(array $candidate): array
    {
        if (empty($candidate['parts'])) {
            return $candidate;
        }

        foreach ($candidate['parts'] as $i => $part) {
            if (isset($part['functionCall']['args']) && is_array($part['functionCall']['args']) && empty($part['functionCall']['args'])) {
                $candidate['parts'][$i]['functionCall']['args'] = (object) [];
            }
        }

        return $candidate;
    }

    /**
     * Ejecuta las herramientas que Gemini pidió en una misma vuelta, todas en
     * paralelo (una corrida de 6 meses ya no espera 6 consultas en fila).
     * Devuelve un resultado por llamada, en el mismo orden.
     */
    private function ejecutarHerramientas(array $llamadas): array
    {
        $resultados = [];
        $peticiones = [];

        foreach ($llamadas as $i => $llamada) {
            $peticion = $this->prepararHerramienta($llamada['name'], $llamada['args']);
            if ($peticion === null) {
                $resultados[$i] = ['error' => 'Herramienta no encontrada'];
            } else {
                $peticiones[$i] = $peticion;
            }
        }

        if ($peticiones) {
            $respuestas = Http::pool(function (Pool $pool) use ($peticiones) {
                foreach ($peticiones as $i => [$ruta, $params]) {
                    $pool->as((string) $i)
                        ->timeout(10)
                        ->withHeaders(['X-Wanda-Token' => $this->wandaToken])
                        ->get("{$this->wandaUrl}/api/wanda/{$ruta}", $params);
                }
            });

            foreach ($peticiones as $i => $_) {
                $respuesta = $respuestas[(string) $i] ?? null;
                $resultados[$i] = $respuesta instanceof Response
                    ? ($respuesta->json() ?? ['error' => "Respuesta vacía (HTTP {$respuesta->status()})"])
                    : ['error' => 'No se pudo conectar con control general'];
            }
        }

        ksort($resultados);

        return $resultados;
    }

    /** Ruta de /api/wanda/ y parámetros de cada herramienta, o null si no existe. */
    private function prepararHerramienta(string $nombre, array $args): ?array
    {
        return match ($nombre) {
            'obtener_resumen_mensual'  => ['resumen', ['mes' => $args['mes'] ?? null, 'anio' => $args['anio'] ?? null]],
            'obtener_resumen_anual'    => ['resumen-anual', array_filter([
                'anio'      => $args['anio'] ?? null,
                'categoria' => $args['categoria'] ?? null,
            ])],
            'obtener_cortes_mensuales' => ['cortes', array_filter([
                'anio' => $args['anio'] ?? null,
                'mes'  => $args['mes'] ?? null,
            ])],
            'obtener_pendientes_cobro' => ['pendientes-cobro', []],
            'obtener_corrida'          => ['resumen-rango', array_filter([
                'desde'     => $args['desde'] ?? null,
                'hasta'     => $args['hasta'] ?? null,
                'categoria' => $args['categoria'] ?? null,
                'comparar'  => $args['comparar'] ?? null,
            ])],
            default                    => null,
        };
    }

    // ─────────────────────────────────────────────────────
    // INVENTARIO
    // Busca componentes por nombre o número de parte.
    // ─────────────────────────────────────────────────────

    private function responderInventario($chatId, array $filtros)
    {
        try {
            $params = array_filter([
                'q'                   => $filtros['busqueda']            ?? null,
                'categoria'           => $filtros['categoria']           ?? null,
                'subcategoria'        => $filtros['subcategoria']        ?? null,
                'voltaje'             => $filtros['voltaje']             ?? null,
                'capacitancia_valor'  => $filtros['capacitancia_valor']  ?? null,
                'capacitancia_unidad' => $filtros['capacitancia_unidad'] ?? null,
                'resistencia_valor'   => $filtros['resistencia_valor']   ?? null,
                'resistencia_unidad'  => $filtros['resistencia_unidad']  ?? null,
                'potencia_watts'      => $filtros['potencia_watts']      ?? null,
            ], fn ($v) => $v !== null && $v !== '');

            //logger('Buscando inventario: ' . json_encode($params));

            $response = Http::timeout(10)->withHeaders([
                'X-Wanda-Token' => $this->wandaToken,
            ])->get("{$this->wandaUrl}/api/wanda/inventario", $params);

            //logger('Inventario status: ' . $response->status());
            //logger('Inventario body: ' . $response->body());

            if (!$response->successful()) {
                $this->sendMessage($chatId, "⚠️ " . $this->extraerMensajeError($response, 'No pude conectar con la base de datos. Intenta de nuevo.'));
                return;
            }

            $data = $response->json();

            $etiqueta = $filtros['busqueda'] ?? trim(($filtros['categoria'] ?? '') . ' ' . ($filtros['subcategoria'] ?? ''));

            if ($data['total'] === 0) {
                $this->sendMessage($chatId, "🔍 No encontré ningún componente para \"$etiqueta\".");
                return;
            }

            // La API regresa como máximo `limite` resultados; `total` es el real.
            $mostrados = $data['mostrados'] ?? count($data['resultados']);
            $texto = $mostrados < $data['total']
                ? "🔍 *Resultados para \"$etiqueta\"* (mostrando {$mostrados} de {$data['total']})\n\n"
                : "🔍 *Resultados para \"$etiqueta\"* ({$data['total']} encontrados)\n\n";

            foreach ($data['resultados'] as $item) {
                $specs = $this->formatearSpecs($item);

                $texto .= "📦 *{$item['componente']}*\n";
                if (!empty($item['categoria'])) {
                    $texto .= "Categoría: {$item['categoria']}" . (!empty($item['subcategoria']) ? " ({$item['subcategoria']})" : '') . "\n";
                }
                if ($specs) {
                    $texto .= implode(' · ', $specs) . "\n";
                }
                $texto .= "Num: `{$item['num_componente']}`\n";
                $texto .= "Stock: {$item['stock']} | Caja: {$item['caja_locacion']}\n";
                $texto .= "Proveedor: {$item['proveedor']}\n";
                $texto .= "P/U: {$item['precio']} (Puede variar)\n\n";
            }

            if ($mostrados < $data['total']) {
                $texto .= "_Hay " . ($data['total'] - $mostrados) . " más. Sé más específico (número de parte, valor, voltaje) para encontrarlo._";
            }

            $this->sendMessage($chatId, $texto);

        } catch (\Exception $e) {
            logger('Inventario error: ' . $e->getMessage());
            $this->sendMessage($chatId, "⚠️ No pude conectar con la base de datos. Intenta de nuevo.");
        }
    }

    private function formatearSpecs(array $item): array
    {
        $fmt = fn ($v) => rtrim(rtrim((string) $v, '0'), '.');
        $simbolos = ['Ohm' => 'Ω', 'kOhm' => 'kΩ', 'MOhm' => 'MΩ'];

        $specs = [];

        if (!empty($item['capacitancia_valor'])) {
            $specs[] = $fmt($item['capacitancia_valor']) . ($item['capacitancia_unidad'] ?? '');
        }
        if (!empty($item['voltaje'])) {
            $specs[] = $fmt($item['voltaje']) . 'V';
        }
        if (!empty($item['resistencia_valor'])) {
            $specs[] = $fmt($item['resistencia_valor']) . ($simbolos[$item['resistencia_unidad']] ?? $item['resistencia_unidad'] ?? '');
        }
        if (!empty($item['potencia_watts'])) {
            $specs[] = $fmt($item['potencia_watts']) . 'W';
        }

        return $specs;
    }

    // ─────────────────────────────────────────────────────
    // NUEVO MOVIMIENTO
    // Cuestionario paso a paso para registrar un movimiento.
    // ─────────────────────────────────────────────────────

    private function procesarMovimiento($chatId, $texto, $sesion)
    {
        $omitir = strtolower($texto) === 'omitir';

        switch ($sesion['paso']) {
            case 'tipo':
                $tipo = strtolower($texto);
                if (!in_array($tipo, ['ingreso', 'gasto', 'pago_tarjeta', 'transferencia_savings', 'retiro_savings'])) {
                    $this->sendMessage($chatId, "⚠️ Escribe *ingreso*, *gasto*, *pago_tarjeta*, *transferencia_savings* o *retiro_savings*.");
                    return;
                }
                $sesion['tipo'] = $tipo;
                $sesion['paso'] = 'cantidad';
                $this->setSesion($chatId, $sesion);
                $this->sendMessage($chatId, "💰 ¿Cuánto? (solo el número, ejemplo: 350)");
                break;

            case 'cantidad':
                if (!is_numeric($texto) || $texto <= 0) {
                    $this->sendMessage($chatId, "⚠️ Escribe solo el monto, ejemplo: *350*");
                    return;
                }
                $sesion['cantidad'] = $texto;
                $sesion['paso']     = 'descripcion';
                $this->setSesion($chatId, $sesion);
                $this->sendMessage($chatId, "📄 ¿Descripción? (o escribe *omitir*)");
                break;

            case 'descripcion':
                $sesion['descripcion'] = $omitir ? null : $texto;

                // pago_tarjeta y los movimientos de Savings son "internos": no
                // tienen categoría, subcategoría, proyecto ni método de pago
                // (mismo criterio que el formulario web — esInterno).
                if (in_array($sesion['tipo'], ['pago_tarjeta', 'transferencia_savings', 'retiro_savings'])) {
                    $sesion['paso'] = 'fecha';
                    $this->setSesion($chatId, $sesion);
                    $this->sendMessage($chatId, "📅 ¿Fecha? Escribe *hoy* o una fecha (ejemplo: 2026-05-15)");
                } else {
                    $sesion['paso'] = 'categoria';
                    $this->setSesion($chatId, $sesion);
                    $this->sendMessage($chatId, "🏷️ ¿Categoría? (o escribe *omitir*)");
                }
                break;

            case 'categoria':
                $sesion['categoria'] = $omitir ? null : $texto;
                $sesion['paso']      = 'subcategoria';
                $this->setSesion($chatId, $sesion);
                $this->sendMessage($chatId, "🏷️ ¿Subcategoría? (o escribe *omitir*)");
                break;

            case 'subcategoria':
                $sesion['subcategoria'] = $omitir ? null : $texto;
                $sesion['paso']         = 'proyecto';
                $this->setSesion($chatId, $sesion);
                $this->sendMessage($chatId, "📁 ¿Proyecto? (o escribe *omitir*)");
                break;

            case 'proyecto':
                $sesion['proyecto'] = $omitir ? null : $texto;
                $sesion['paso']     = 'metodo_pago';
                $this->setSesion($chatId, $sesion);
                $this->sendMessage($chatId, "💳 ¿Método de pago? Escribe *debito*, *credito*, o *omitir*");
                break;

            case 'metodo_pago':
                if ($omitir) {
                    $sesion['metodo_pago'] = null;
                } else {
                    $metodo = ucfirst(strtolower($texto));
                    if (!in_array($metodo, ['Debito', 'Credito'])) {
                        $this->sendMessage($chatId, "⚠️ Escribe *debito*, *credito*, o *omitir*.");
                        return;
                    }
                    $sesion['metodo_pago'] = $metodo;
                }
                $sesion['paso'] = 'fecha';
                $this->setSesion($chatId, $sesion);
                $this->sendMessage($chatId, "📅 ¿Fecha? Escribe *hoy* o una fecha (ejemplo: 2026-05-15)");
                break;

            case 'fecha':
                if (strtolower($texto) === 'hoy') {
                    $sesion['fecha'] = now()->toDateString();
                } else {
                    if (!strtotime($texto)) {
                        $this->sendMessage($chatId, "⚠️ Fecha inválida. Escribe *hoy* o una fecha como *2026-05-15*");
                        return;
                    }
                    $sesion['fecha'] = date('Y-m-d', strtotime($texto));
                }
                $this->guardarMovimiento($chatId, $sesion);
                break;
        }
    }

    private function guardarMovimiento($chatId, $sesion)
    {
        try {
            $response = Http::timeout(10)->withHeaders([
                'X-Wanda-Token' => $this->wandaToken,
            ])->post("{$this->wandaUrl}/api/wanda/movimiento", [
                'tipo'         => $sesion['tipo'],
                'cantidad'     => $sesion['cantidad'],
                'fecha'        => $sesion['fecha'],
                'descripcion'  => $sesion['descripcion']  ?? null,
                'categoria'    => $sesion['categoria']    ?? null,
                'subcategoria' => $sesion['subcategoria'] ?? null,
                'proyecto'     => $sesion['proyecto']     ?? null,
                'metodo_pago'  => $sesion['metodo_pago']  ?? null,
            ]);

            if ($response->successful()) {
                $tipo     = ucfirst($sesion['tipo']);
                $cantidad = number_format($sesion['cantidad'], 2);
                $this->sendMessage($chatId, "✅ *$tipo de \$$cantidad registrado correctamente*\n📅 Fecha: {$sesion['fecha']}");
            } else {
                $this->sendMessage($chatId, "⚠️ " . $this->extraerMensajeError($response, 'No se pudo guardar el movimiento. Intenta de nuevo.'));
            }
        } catch (\Exception $e) {
            $this->sendMessage($chatId, "⚠️ No se pudo conectar con el servidor. Intenta de nuevo.");
        }

        $this->borrarSesion($chatId);
    }

    // ─────────────────────────────────────────────────────
    // MODIFICAR STOCK
    // Agrega o quita unidades de un componente del inventario.
    // ─────────────────────────────────────────────────────

    private function modificarStock($chatId, $numComponente, $cantidad)
    {
        try {
            $response = Http::timeout(10)->withHeaders([
                'X-Wanda-Token' => $this->wandaToken,
            ])->post("{$this->wandaUrl}/api/wanda/inventario/stock", [
                'num_componente' => $numComponente,
                'cantidad'       => $cantidad,
            ]);

            if (!$response->successful()) {
                $data = $response->json();

                if (isset($data['error']) && $data['error'] === 'Stock insuficiente') {
                    $this->sendMessage($chatId, "⚠️ Stock insuficiente. Stock actual: {$data['stock_actual']}");
                } elseif (isset($data['error']) && $data['error'] === 'Componente no encontrado') {
                    $this->sendMessage($chatId, "⚠️ No encontré el componente *$numComponente*.");
                } else {
                    $this->sendMessage($chatId, "⚠️ " . $this->extraerMensajeError($response, 'No se pudo modificar el stock. Intenta de nuevo.'));
                }
                return;
            }

            $data      = $response->json();
            $accion    = $cantidad > 0 ? "agregaron $cantidad" : "quitaron " . abs($cantidad);

            $this->sendMessage($chatId, "✅ Se $accion unidades de *{$data['componente']}*\n📦 Stock anterior: {$data['stock_antes']}\n📦 Stock actual: {$data['stock_ahora']}");

        } catch (\Exception $e) {
            logger('modificarStock error: ' . $e->getMessage());
            $this->sendMessage($chatId, "⚠️ No se pudo conectar con el servidor. Intenta de nuevo.");
        }
    }

    // ─────────────────────────────────────────────────────
    // SESIONES
    // Estado del cuestionario, una entrada de caché por chat. Caduca sola
    // tras SESION_MINUTOS sin respuesta: antes vivía para siempre en
    // sesiones.json y un registro abandonado se tragaba la siguiente
    // pregunta como si fuera la respuesta del cuestionario.
    // ─────────────────────────────────────────────────────

    private const SESION_MINUTOS = 15;

    private function cache(): CacheRepository
    {
        return Cache::store(config('app.wanda_cache_store', 'file'));
    }

    private function getSesion($chatId)
    {
        return $this->cache()->get("wanda:sesion:{$chatId}");
    }

    private function setSesion($chatId, $sesion)
    {
        $this->cache()->put("wanda:sesion:{$chatId}", $sesion, now()->addMinutes(self::SESION_MINUTOS));
    }

    private function borrarSesion($chatId)
    {
        $this->cache()->forget("wanda:sesion:{$chatId}");
    }

    // ─────────────────────────────────────────────────────
    // ERRORES
    // Saca el motivo real de una respuesta fallida de la API de control
    // general (guard personalizado con 'error', o validación estándar de
    // Laravel con 'errors'), para no responderle siempre lo mismo al usuario.
    // ─────────────────────────────────────────────────────

    private function extraerMensajeError($response, string $default): string
    {
        $data = $response->json();

        if (!empty($data['error'])) {
            return $data['error'];
        }

        if (!empty($data['errors'])) {
            $primero = collect($data['errors'])->flatten()->first();
            if ($primero) return $primero;
        }

        return $default;
    }

    // ─────────────────────────────────────────────────────
    // TELEGRAM
    // Envía un mensaje al usuario.
    // ─────────────────────────────────────────────────────

    /**
     * Si Telegram rechaza el Markdown (un "_" o "*" suelto en un nombre de
     * componente, una descripción o el texto de Gemini), se reenvía como texto
     * plano en vez de perder el mensaje sin aviso.
     */
    /** Telegram rechaza mensajes de más de 4096 caracteres; se deja margen. */
    private const MAX_CARACTERES = 4000;

    private function sendMessage($chatId, $text)
    {
        foreach ($this->partirMensaje((string) $text) as $parte) {
            $this->enviarParte($chatId, $parte);
        }
    }

    /**
     * Parte un texto largo en pedazos que Telegram acepta, cortando en saltos
     * de línea (o en espacios si una sola línea es demasiado larga) para no
     * romper palabras.
     */
    private function partirMensaje(string $text): array
    {
        $partes = [];

        while (mb_strlen($text) > self::MAX_CARACTERES) {
            $pedazo = mb_substr($text, 0, self::MAX_CARACTERES);
            $corte  = mb_strrpos($pedazo, "\n");

            if ($corte === false || $corte < self::MAX_CARACTERES / 2) {
                $corte = mb_strrpos($pedazo, ' ');
            }
            if ($corte === false || $corte === 0) {
                $corte = self::MAX_CARACTERES;
            }

            $partes[] = rtrim(mb_substr($text, 0, $corte));
            $text     = ltrim(mb_substr($text, $corte));
        }

        if ($text !== '') {
            $partes[] = $text;
        }

        return $partes;
    }

    private function enviarParte($chatId, string $text): void
    {
        $url = "https://api.telegram.org/bot{$this->token}/sendMessage";

        try {
            $response = Http::timeout(10)->post($url, [
                'chat_id'    => $chatId,
                'text'       => $text,
                'parse_mode' => 'Markdown',
            ]);

            if ($response->successful()) {
                return;
            }

            logger()->warning('Wanda: Telegram rechazó el mensaje con Markdown; se reenvía como texto plano', [
                'status'      => $response->status(),
                'description' => $response->json('description'),
            ]);

            $plano = Http::timeout(10)->post($url, ['chat_id' => $chatId, 'text' => $text]);

            if (!$plano->successful()) {
                logger()->error('Wanda: no se pudo enviar el mensaje a Telegram', [
                    'status'      => $plano->status(),
                    'description' => $plano->json('description'),
                ]);
            }
        } catch (\Exception $e) {
            // Sin el mensaje de la excepción: la URL lleva el token del bot.
            logger()->error('Wanda: no se pudo conectar con Telegram', ['excepcion' => get_class($e)]);
        }
    }

    /** "Escribiendo…" en el chat mientras Wanda trabaja (dura ~5 s o hasta el siguiente mensaje). */
    private function enviarEscribiendo($chatId): void
    {
        try {
            Http::timeout(5)->post("https://api.telegram.org/bot{$this->token}/sendChatAction", [
                'chat_id' => $chatId,
                'action'  => 'typing',
            ]);
        } catch (\Exception $e) {
            // Solo es un indicador visual; si falla, se sigue.
        }
    }
}