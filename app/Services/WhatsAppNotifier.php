<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Kirim pesan WhatsApp ke admin lewat gateway Fonnte.
 *
 * Kegagalan kirim tidak boleh menggagalkan proses utama, jadi semua error
 * hanya dicatat ke log dan method mengembalikan false.
 * Pemilihan kanal & cadangan diatur oleh AdminNotifier.
 */
class WhatsAppNotifier
{
    public static function isConfigured(): bool
    {
        return (bool) config('services.fonnte.enabled')
            && trim((string) config('services.fonnte.token')) !== ''
            && trim((string) config('services.fonnte.targets')) !== '';
    }

    /**
     * Kirim pesan ke semua nomor admin yang dikonfigurasi.
     * Format teks: *tebal* (format WhatsApp).
     */
    public static function send(string $message, array $context = []): bool
    {
        if (!self::isConfigured()) {
            return false;
        }

        $targets = collect(explode(',', (string) config('services.fonnte.targets')))
            ->map(fn ($n) => preg_replace('/[^0-9]/', '', $n))
            ->filter()
            ->unique()
            ->implode(',');

        if ($targets === '') {
            return false;
        }

        try {
            $response = Http::asForm()
                ->timeout((int) config('services.fonnte.timeout', 10))
                ->withHeaders(['Authorization' => (string) config('services.fonnte.token')])
                ->post((string) config('services.fonnte.url'), [
                    'target'      => $targets,
                    'message'     => $message,
                    'countryCode' => '62',
                ]);

            $ok = $response->successful() && (bool) $response->json('status', false);

            if (!$ok) {
                Log::warning('[WhatsAppNotifier] Fonnte menolak pengiriman WA.', $context + [
                    'http_status' => $response->status(),
                    'reason'      => $response->json('reason') ?? $response->body(),
                ]);
            }

            return $ok;
        } catch (Throwable $e) {
            Log::warning('[WhatsAppNotifier] Gagal menghubungi Fonnte: ' . $e->getMessage(), $context);
            return false;
        }
    }
}
