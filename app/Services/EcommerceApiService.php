<?php

namespace App\Services;

use App\Models\LogPengiriman;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class EcommerceApiService
{
    public static function getBaseUrl(): string
    {
        return rtrim((string) config('services.ecommerce.base_url', 'http://127.0.0.1:8000'), '/');
    }

    public static function getApiKey(): string
    {
        return (string) config('services.ecommerce.api_key', env('INVENTARIS_API_KEY', ''));
    }

    /**
     * Kirim update status pengiriman, nomor resi, kurir, dan foto bukti pengiriman
     * dari sistem Inventaris ke E-Commerce secara otomatis.
     *
     * @return array{status: string, message: string, data?: array}
     */
    public static function syncShipmentStatus(LogPengiriman $log): array
    {
        $log->loadMissing(['poProduk.suratJalan']);
        $po = $log->poProduk;

        if (!$po || empty($po->nomor_pesanan_ecommerce)) {
            return [
                'status'  => 'skipped',
                'message' => 'PO ini bukan pesanan dari E-Commerce sehingga tidak perlu sinkronisasi.',
            ];
        }

        $statusUpper = strtoupper(trim((string) $log->status_pengiriman));
        if (!in_array($statusUpper, ['DIKIRIM', 'SELESAI'], true)) {
            return [
                'status'  => 'skipped',
                'message' => 'Status pengiriman masih DIPROSES; sinkronisasi dikirim saat status DIKIRIM atau SELESAI.',
            ];
        }

        $baseUrl = self::getBaseUrl();
        $apiKey  = self::getApiKey();
        $timeout = (int) config('services.ecommerce.timeout', 15);

        if ($baseUrl === '' || $apiKey === '') {
            $errMsg = 'Konfigurasi ECOMMERCE_API_BASE_URL atau ECOMMERCE_API_KEY belum lengkap.';
            $log->update([
                'ecommerce_sync_status' => 'failed',
                'ecommerce_sync_error'  => $errMsg,
            ]);

            return [
                'status'  => 'error',
                'message' => $errMsg,
            ];
        }

        $sj = $po->suratJalan;
        $kodeSj = $sj ? ('SJ-' . str_pad((string) $sj->no_ref, 4, '0', STR_PAD_LEFT)) : '';

        $berangkatPada = $log->dikirim_pada
            ? $log->dikirim_pada->format('Y-m-d H:i:s')
            : ($log->Tanggal ? Carbon::parse($log->Tanggal)->format('Y-m-d H:i:s') : now()->format('Y-m-d H:i:s'));

        $sampaiPada = null;
        if ($statusUpper === 'SELESAI') {
            $sampaiPada = $log->selesai_pada
                ? $log->selesai_pada->format('Y-m-d H:i:s')
                : now()->format('Y-m-d H:i:s');
        }

        $catatan = trim((string) ($log->catatan_pengiriman ?? ''));
        if ($catatan === '' && !$log->isBuktiFile() && !empty($log->bukti_serah_terima)) {
            $catatan = trim((string) $log->bukti_serah_terima);
        }
        if ($catatan === '' && $sj && !empty($sj->ket)) {
            $catatan = trim((string) $sj->ket);
        }

        $payload = [
            'nomor_pesanan'     => trim((string) $po->nomor_pesanan_ecommerce),
            'no_po_produk'      => (string) $po->no_po_produk,
            'no_surat_jalan'    => $kodeSj,
            'status_pengiriman' => $statusUpper,
            'no_resi'           => trim((string) ($log->no_resi ?? '')),
            'nama_kurir'        => trim((string) ($sj?->nama_kurir ?? '')),
            'nama_penerima'     => trim((string) ($sj?->nama_penerima ?: $po->nama_penerima ?: $po->nama_pelanggan)),
            'berangkat_pada'    => $berangkatPada,
            'catatan'           => $catatan,
        ];

        if ($sampaiPada !== null) {
            $payload['sampai_pada'] = $sampaiPada;
        }

        $endpoint = "{$baseUrl}/api/v1/inventaris/shipment-update";

        try {
            $http = Http::withHeaders([
                'X-Api-Key'                  => $apiKey,
                'Accept'                     => 'application/json',
                'ngrok-skip-browser-warning' => '69420',
            ])->timeout($timeout);

            if (!config('services.ecommerce.ssl_verify', true)) {
                $http = $http->withoutVerifying();
            }

            $filePath = $log->getBuktiFilePath();
            if ($filePath !== null) {
                $response = $http
                    ->attach('bukti_pengiriman', file_get_contents($filePath), basename($filePath))
                    ->post($endpoint, $payload);
            } else {
                $response = $http->post($endpoint, $payload);
            }

            $json = $response->json();
            $isJsonSuccess = is_array($json) && (($json['status'] ?? '') === 'success');

            if ($response->successful() && $isJsonSuccess) {
                $log->update([
                    'ecommerce_sync_status' => 'synced',
                    'ecommerce_synced_at'   => now(),
                    'ecommerce_sync_error'  => null,
                ]);

                Log::info('[EcommerceApiService::syncShipmentStatus] Sinkronisasi pengiriman ke E-Commerce berhasil.', [
                    'nomor_pesanan'     => $payload['nomor_pesanan'],
                    'status_pengiriman' => $statusUpper,
                    'status_ecommerce'  => $json['data']['status_pesanan'] ?? null,
                    'no_resi'           => $payload['no_resi'],
                    'has_photo'         => $filePath !== null,
                ]);

                return [
                    'status'  => 'success',
                    'message' => $json['message'] ?? "Status pengiriman pesanan #{$payload['nomor_pesanan']} berhasil disinkronkan ke E-Commerce.",
                    'data'    => $json['data'] ?? [],
                ];
            }

            $errMsg = is_array($json) && !empty($json['message'])
                ? (string) $json['message']
                : ('HTTP ' . $response->status() . ' (respons bukan JSON valid dari ' . $endpoint . ')');
            $log->update([
                'ecommerce_sync_status' => 'failed',
                'ecommerce_sync_error'  => $errMsg,
            ]);

            Log::error('[EcommerceApiService::syncShipmentStatus] Server E-Commerce menolak / tidak memproses update pengiriman.', [
                'endpoint'      => $endpoint,
                'nomor_pesanan' => $payload['nomor_pesanan'],
                'http_status'   => $response->status(),
                'response'      => $json ?? substr((string) $response->body(), 0, 300),
            ]);

            return [
                'status'  => 'error',
                'message' => $errMsg,
            ];
        } catch (Throwable $e) {
            $errMsg = 'Gagal menghubungi server E-Commerce: ' . $e->getMessage();
            $log->update([
                'ecommerce_sync_status' => 'failed',
                'ecommerce_sync_error'  => $errMsg,
            ]);

            Log::error('[EcommerceApiService::syncShipmentStatus] Exception saat mengirim update ke E-Commerce: ' . $e->getMessage(), [
                'endpoint'      => $endpoint,
                'nomor_pesanan' => $payload['nomor_pesanan'],
            ]);

            return [
                'status'  => 'error',
                'message' => $errMsg,
            ];
        }
    }
}
