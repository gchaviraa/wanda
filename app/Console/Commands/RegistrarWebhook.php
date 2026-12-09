<?php

namespace App\Console\Commands;

use App\Http\Middleware\VerificarSecretoTelegram;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Registra el webhook de Telegram con el secret_token de la configuración.
 * Reemplaza al curl del README: así el secreto no se pega en una URL del
 * navegador ni queda en el historial. No imprime ni el secreto ni el token.
 */
class RegistrarWebhook extends Command
{
    protected $signature = 'wanda:registrar-webhook {url : URL pública del webhook, ej. https://wanda.midominio.com/api/telegram/webhook}';

    protected $description = 'Registra el webhook de Telegram con TELEGRAM_WEBHOOK_SECRET';

    public function handle(): int
    {
        $url     = (string) $this->argument('url');
        $token   = (string) config('app.telegram_token');
        $secreto = (string) config('app.telegram_webhook_secret');

        if (!str_starts_with($url, 'https://')) {
            $this->error('La URL debe empezar con https:// (Telegram no acepta http).');
            return self::FAILURE;
        }

        if ($token === '') {
            $this->error('TELEGRAM_TOKEN no está configurado.');
            return self::FAILURE;
        }

        // Lo que Telegram acepta como secret_token: 1 a 256 caracteres A-Z a-z 0-9 _ -
        if (!preg_match('/^[A-Za-z0-9_-]{1,256}$/', $secreto)) {
            $this->error('TELEGRAM_WEBHOOK_SECRET está vacío o tiene caracteres no válidos (solo letras, números, _ y -, máximo 256).');
            $this->line('Genera uno con: php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"');
            $this->line('Ponlo en el .env y corre php artisan optimize antes de este comando.');
            return self::FAILURE;
        }

        try {
            $response = Http::timeout(15)->asForm()->post("https://api.telegram.org/bot{$token}/setWebhook", [
                'url'          => $url,
                'secret_token' => $secreto,
            ]);
        } catch (\Exception $e) {
            // Sin $e->getMessage(): la URL lleva el token del bot.
            $this->error('No se pudo conectar con Telegram.');
            return self::FAILURE;
        }

        if (!$response->successful() || !$response->json('ok')) {
            $this->error('Telegram rechazó el registro: ' . ($response->json('description') ?? "HTTP {$response->status()}"));
            return self::FAILURE;
        }

        $this->info('Webhook registrado: ' . $url);
        $this->line('Telegram mandará el header ' . VerificarSecretoTelegram::HEADER . ' en cada mensaje.');

        try {
            $info = Http::timeout(15)->get("https://api.telegram.org/bot{$token}/getWebhookInfo")->json('result') ?? [];
            $this->line('URL registrada: ' . ($info['url'] ?? '?'));
            $this->line('Mensajes pendientes: ' . ($info['pending_update_count'] ?? '?'));
            if (!empty($info['last_error_message'])) {
                $this->warn('Último error de entrega: ' . $info['last_error_message']);
            }
        } catch (\Exception $e) {
            $this->warn('Registrado, pero no se pudo consultar getWebhookInfo.');
        }

        return self::SUCCESS;
    }
}
