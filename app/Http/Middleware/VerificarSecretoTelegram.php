<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Confirma que el request al webhook viene de Telegram: Telegram manda en el
 * header X-Telegram-Bot-Api-Secret-Token el secret_token que se registró con
 * setWebhook (php artisan wanda:registrar-webhook). Sin esto, quien conociera
 * un chat_id permitido podía falsificar mensajes, porque los chat_id no son
 * secretos.
 *
 * Falla CERRADO: si TELEGRAM_WEBHOOK_SECRET no está configurado, se rechaza
 * todo. Nunca se escribe el valor del header ni del secreto en el log.
 */
class VerificarSecretoTelegram
{
    public const HEADER = 'X-Telegram-Bot-Api-Secret-Token';

    public function handle(Request $request, Closure $next): Response
    {
        $secreto = (string) config('app.telegram_webhook_secret');
        $recibido = (string) $request->header(self::HEADER, '');

        if ($secreto === '') {
            logger()->error('Wanda: TELEGRAM_WEBHOOK_SECRET no está configurado; se rechazan todos los requests al webhook.');

            return response()->json(['ok' => false], 403);
        }

        if ($recibido === '' || !hash_equals($secreto, $recibido)) {
            logger()->warning('Wanda: request al webhook con secret_token inválido', [
                'ip'          => $request->ip(),
                'traia_header' => $recibido !== '',
            ]);

            return response()->json(['ok' => false], 403);
        }

        return $next($request);
    }
}
