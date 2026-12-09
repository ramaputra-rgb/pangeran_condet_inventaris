<?php

namespace App\Services;

use App\Models\PoProduk;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Pusat notifikasi ke admin: menyusun pesan dan memilih kanal.
 *
 * Urutan kanal:
 *  1. WhatsApp (Fonnte) sebagai kanal utama.
 *  2. Telegram sebagai cadangan:
 *     - TELEGRAM_MODE=fallback (default): hanya dikirim jika WA gagal / tidak aktif
 *       (misal kuota Fonnte habis atau device terputus).
 *     - TELEGRAM_MODE=always: selalu dikirim bersamaan dengan WA.
 */
class AdminNotifier
{
    public static function isConfigured(): bool
    {
        return WhatsAppNotifier::isConfigured() || TelegramNotifier::isConfigured();
    }

    /**
     * Notifikasi pesanan baru dari E-Commerce yang baru tercatat sebagai PO.
     *
     * @return array{whatsapp: bool, telegram: bool}
     */
    public static function notifyNewEcommerceOrder(PoProduk $po): array
    {
        $po->loadMissing('detailAlokasi.produkJadi');

        return self::send(self::buildEcommerceOrderMessage($po), [
            'no_po_produk'  => $po->no_po_produk,
            'nomor_pesanan' => $po->nomor_pesanan_ecommerce,
        ]);
    }

    /**
     * Kirim pesan ke admin lewat WA, dengan Telegram sebagai cadangan.
     * Format teks: *tebal* (format WhatsApp; dikonversi otomatis untuk Telegram).
     *
     * @return array{whatsapp: bool, telegram: bool} kanal mana yang berhasil
     */
    public static function send(string $message, array $context = []): array
    {
        $waSent = WhatsAppNotifier::send($message, $context);

        $mode = strtolower((string) config('services.telegram.mode', 'fallback'));
        $needTelegram = $mode === 'always' || !$waSent;

        $tgSent = $needTelegram ? TelegramNotifier::send($message, $context) : false;

        if (!$waSent && $tgSent) {
            Log::info('[AdminNotifier] WA tidak terkirim, notifikasi dikirim lewat Telegram (cadangan).', $context);
        } elseif (!$waSent && !$tgSent && self::isConfigured()) {
            Log::error('[AdminNotifier] Notifikasi admin gagal terkirim di semua kanal (WA & Telegram).', $context);
        }

        return ['whatsapp' => $waSent, 'telegram' => $tgSent];
    }

    public static function buildEcommerceOrderMessage(PoProduk $po): string
    {
        $kodePo = 'PO-' . str_pad((string) $po->no_po_produk, 4, '0', STR_PAD_LEFT);
        $fmtDate = fn ($d) => $d ? Carbon::parse($d)->translatedFormat('d M Y') : '-';

        $itemLines = $po->detailAlokasi->map(function ($det) {
            $nama = trim(($det->produkJadi->nama_produk ?? 'Produk') . ' ' . ($det->produkJadi->varian ?? ''));
            return '• ' . $nama . ' — ' . number_format((int) $det->jml_alokasi, 0, ',', '.') . ' pcs';
        })->implode("\n");

        $lines = [
            '*🛒 Pesanan E-Commerce Baru*',
            '',
            'No. Pesanan: *' . $po->nomor_pesanan_ecommerce . '*',
            'Kode PO: ' . $kodePo,
            'Pelanggan: ' . $po->nama_pelanggan,
        ];

        if ($po->nama_penerima && $po->nama_penerima !== $po->nama_pelanggan) {
            $lines[] = 'Penerima: ' . $po->nama_penerima;
        }

        $lines[] = 'Alamat: ' . ($po->alamat_pelanggan ?: '-');
        $lines[] = '';
        $lines[] = '*Item:*';
        $lines[] = $itemLines !== '' ? $itemLines : '-';
        $lines[] = 'Total: *' . number_format((int) $po->jumlah_po, 0, ',', '.') . ' pcs*';
        $lines[] = '';
        $lines[] = 'Tgl PO: ' . $fmtDate($po->tgl_po) . ' · Jatuh tempo: ' . $fmtDate($po->tgl_jatuh_tempo_po);
        $lines[] = '';
        // Pakai APP_URL agar link tetap benar walau e-commerce memanggil API lewat alamat internal
        $lines[] = 'Cek di sistem: ' . rtrim((string) config('app.url'), '/') . route('po-produk.index', [], false);

        return implode("\n", $lines);
    }
}
