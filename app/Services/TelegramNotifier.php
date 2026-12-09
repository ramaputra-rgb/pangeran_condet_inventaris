<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Kirim pesan Telegram ke admin lewat Telegram Bot API resmi.
 *
 * Kegagalan kirim tidak boleh menggagalkan proses utama, jadi semua error
 * hanya dicatat ke log dan method mengembalikan false.
 */
class TelegramNotifier
{
    public static function isConfigured(): bool
    {
        return (bool) config('services.telegram.enabled')
            && trim((string) config('services.telegram.bot_token')) !== ''
            && self::chatIds() !== [];
    }

    /**
     * @return string[] chat ID admin / grup (grup biasanya diawali "-")
     */
    public static function chatIds(): array
    {
        return collect(explode(',', (string) config('services.telegram.chat_ids')))
            ->map(fn ($id) => trim($id))
            ->filter(fn ($id) => preg_match('/^-?\d+$/', $id) === 1)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Ubah format WhatsApp (*tebal*) menjadi HTML Telegram yang aman.
     */
    public static function toTelegramHtml(string $message): string
    {
        $escaped = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return preg_replace('/\*([^*\n]+)\*/u', '<b>$1</b>', $escaped);
    }

    /**
     * Kirim pesan ke semua chat ID. Berhasil jika minimal satu chat menerima.
     * Format teks: *tebal* (sama seperti WhatsApp), dikonversi otomatis.
     */
    public static function send(string $message, array $context = []): bool
    {
        if (!self::isConfigured()) {
            return false;
        }

        $url = rtrim((string) config('services.telegram.api_url'), '/')
            . '/bot' . config('services.telegram.bot_token') . '/sendMessage';
        $text = self::toTelegramHtml($message);
        $anySuccess = false;

        foreach (self::chatIds() as $chatId) {
            try {
                $response = Http::asJson()
                    ->timeout((int) config('services.telegram.timeout', 10))
                    ->post($url, [
                        'chat_id'                  => $chatId,
                        'text'                     => $text,
                        'parse_mode'               => 'HTML',
                        'disable_web_page_preview' => true,
                    ]);

                if ($response->successful() && (bool) $response->json('ok', false)) {
                    $anySuccess = true;
                } else {
                    Log::warning('[TelegramNotifier] Telegram menolak pengiriman pesan.', $context + [
                        'chat_id'     => $chatId,
                        'http_status' => $response->status(),
                        'reason'      => $response->json('description') ?? $response->body(),
                    ]);
                }
            } catch (Throwable $e) {
                // Jangan catat URL: berisi token bot
                Log::warning('[TelegramNotifier] Gagal menghubungi Telegram: ' . class_basename($e), $context + [
                    'chat_id' => $chatId,
                ]);
            }
        }

        return $anySuccess;
    }
}
