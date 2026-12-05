<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\SuratJalan;
use App\Models\LogPengiriman;
use App\Models\PoProduk;
use App\Services\EcommerceApiService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ShipmentController extends Controller
{
    public function index(Request $request)
    {
        $selectedPoNo = $request->get('no_po');

        $suratJalanList = SuratJalan::with('poProduk')->latest()->get();
        $shipments      = LogPengiriman::with(['poProduk.suratJalan'])->latest()->get();

        // Tampilkan PO yang sudah Lulus QC (APPROVED) atau sudah dipotong stoknya (STOK_DIPOTONG) dan belum punya Surat Jalan
        $poActive = PoProduk::with(['detailAlokasi.produkJadi', 'logProduksi', 'logPengiriman'])
            ->where('nama_pelanggan', '!=', 'STOK INTERNAL GUDANG')
            ->whereIn('status_po', [
                PoProduk::STATUS_PENDING,
                PoProduk::STATUS_PROSES,
                PoProduk::STATUS_STOK_DIPOTONG,
            ])
            ->whereNull('no_ref')
            ->whereDoesntHave('logPengiriman')
            ->latest()
            ->get()
            ->filter(fn (PoProduk $po) => $po->canIssueSuratJalan())
            ->values();

        if ($selectedPoNo !== null && $selectedPoNo !== '') {
            $existsInReady = $poActive->contains(fn (PoProduk $po) => (string) $po->no_po_produk === (string) $selectedPoNo);
            if (!$existsInReady) {
                $selectedPoNo = null;
            }
        } else {
            $selectedPoNo = null;
        }

        $today = Carbon::today()->toDateString();
        $pengirimanHarian = $shipments->filter(function ($item) use ($today) {
            $tgl = $item->Tanggal
                ? Carbon::parse($item->Tanggal)->toDateString()
                : Carbon::parse($item->created_at)->toDateString();
            return $tgl === $today;
        })->count();

        $pengirimanSelesai = $shipments->where('status_pengiriman', 'SELESAI')->count();

        return view('logistics.shipments', compact(
            'suratJalanList',
            'shipments',
            'poActive',
            'selectedPoNo',
            'pengirimanHarian',
            'pengirimanSelesai'
        ));
    }

    /**
     * TERBIT SURAT JALAN & CETAK
     * Hanya menerima PO berstatus STOK_DIPOTONG / Lulus QC yang belum memiliki Surat Jalan.
     * Jika nomor resi atau foto bukti pengiriman langsung diisi, status log pengiriman
     * langsung menjadi DIKIRIM dan otomatis disinkronkan ke E-Commerce (jika PO E-Commerce).
     */
    public function storeSuratJalan(Request $request)
    {
        $request->validate([
            'tgl_terbit'         => 'nullable|date',
            'nama_penerima'      => 'required|string|max:255',
            'nama_kurir'         => 'required|string|max:255',
            'no_resi'            => 'nullable|string|max:100',
            'bukti_serah_terima' => 'nullable|file|image|mimes:jpeg,png,jpg,webp|max:4096',
            'ket'                => 'nullable|string|max:500',
            'no_po_produk'       => 'required|exists:po_produk,no_po_produk',
        ]);

        $createdLog = null;

        try {
            $buktiPath = null;
            if ($request->hasFile('bukti_serah_terima')) {
                $file = $request->file('bukti_serah_terima');
                $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
                $filename = 'bukti_kirim_' . time() . '_' . Str::lower(Str::random(6)) . '.' . $ext;
                $targetDir = public_path('uploads/bukti_terima');
                if (!is_dir($targetDir)) {
                    mkdir($targetDir, 0755, true);
                }
                $file->move($targetDir, $filename);
                $buktiPath = 'uploads/bukti_terima/' . $filename;
            }

            DB::transaction(function () use ($request, $buktiPath, &$createdLog) {
                $po = PoProduk::with(['logProduksi', 'logPengiriman', 'detailAlokasi'])
                    ->lockForUpdate()
                    ->findOrFail($request->no_po_produk);

                $kodePo = 'PO-' . str_pad((string) $po->no_po_produk, 4, '0', STR_PAD_LEFT);

                if ($po->isInternalStockPo()) {
                    throw ValidationException::withMessages([
                        'no_po_produk' => 'PO internal gudang tidak dapat diterbitkan Surat Jalan.',
                    ]);
                }

                if ($po->no_ref !== null || $po->logPengiriman->isNotEmpty() || in_array($po->status_po, [PoProduk::STATUS_DIKIRIM, PoProduk::STATUS_SELESAI], true)) {
                    throw ValidationException::withMessages([
                        'no_po_produk' => "Ditolak! {$kodePo} sudah memiliki Surat Jalan dan sedang/sudah dikirim.",
                    ]);
                }

                if (!$po->canIssueSuratJalan()) {
                    throw ValidationException::withMessages([
                        'no_po_produk' => "Ditolak! {$kodePo} belum lulus QC / belum siap dikirim (status: {$po->status_po}). Selesaikan proses Penggorengan Batch & QC (atau potong stok ready) terlebih dahulu.",
                    ]);
                }

                if ($po->status_po !== PoProduk::STATUS_STOK_DIPOTONG) {
                    $po->allocateAvailableStock();
                }

                $tglTerbit = $request->tgl_terbit ?? now()->format('Y-m-d');
                $kurir     = trim((string) ($request->nama_kurir ?: 'Kurir Internal Condet'));
                $noResi    = trim((string) ($request->no_resi ?? ''));
                $catatan   = trim((string) ($request->ket ?? ''));

                $sj = SuratJalan::create([
                    'tgl_terbit'    => $tglTerbit,
                    'nama_penerima' => trim($request->nama_penerima),
                    'nama_kurir'    => $kurir,
                    'ket'           => $catatan !== '' ? $catatan : 'Diterbitkan otomatis dari PO Pelanggan',
                ]);

                $po->update([
                    'no_ref'    => $sj->no_ref,
                    'status_po' => PoProduk::STATUS_DIKIRIM,
                ]);

                // Jika nomor resi atau foto bukti sudah diisi saat terbit SJ, langsung berstatus DIKIRIM
                $initialShipmentStatus = ($noResi !== '' || $buktiPath !== null) ? 'DIKIRIM' : 'DIPROSES';

                $createdLog = LogPengiriman::create([
                    'Tanggal'            => $tglTerbit,
                    'no_po_produk'       => $po->no_po_produk,
                    'no_resi'            => $noResi !== '' ? $noResi : null,
                    'bukti_serah_terima' => $buktiPath,
                    'catatan_pengiriman' => $catatan !== '' ? $catatan : null,
                    'status_pengiriman'  => $initialShipmentStatus,
                    'dikirim_pada'       => $initialShipmentStatus === 'DIKIRIM' ? now() : null,
                ]);
            });
        } catch (ValidationException $e) {
            return redirect()->back()->withErrors($e->errors())->withInput();
        }

        $msg = 'Surat Jalan Berhasil Diterbitkan! Log pengiriman aktif dan status PO otomatis menjadi DIKIRIM.';

        if ($createdLog && $createdLog->status_pengiriman === 'DIKIRIM') {
            $syncResult = EcommerceApiService::syncShipmentStatus($createdLog);
            if ($syncResult['status'] === 'success') {
                $msg .= ' Status DIKIRIM, nomor resi & bukti otomatis dikirim ke E-Commerce.';
            } elseif ($syncResult['status'] === 'error') {
                $msg .= ' (Catatan: Sinkronisasi otomatis ke E-Commerce tertunda: ' . $syncResult['message'] . ' — gunakan tombol Sinkron E-Commerce untuk mengirim ulang.)';
            }
        }

        return redirect()->route('shipments.index')
                         ->with('success', $msg);
    }

    /**
     * KONFIRMASI PENGIRIMAN DIKIRIM / SELESAI, INPUT NO. RESI & UPLOAD BUKTI PENGIRIMAN
     * Status hanya dapat bergerak maju (DIPROSES -> DIKIRIM -> SELESAI) dan terkunci setelah SELESAI.
     * Otomatis mengirim status, nomor resi, dan foto bukti ke E-Commerce untuk PO E-Commerce.
     */
    public function updateShipmentStatus(Request $request, $id)
    {
        $request->validate([
            'status_pengiriman'  => 'required|in:DIPROSES,DIKIRIM,SELESAI',
            'no_resi'            => 'nullable|string|max:100',
            'bukti_serah_terima' => 'nullable|file|image|mimes:jpeg,png,jpg,webp|max:4096',
            'bukti_teks'         => 'nullable|string|max:500',
            'catatan_pengiriman' => 'nullable|string|max:500',
        ]);

        $statusOrder = [
            'DIPROSES' => 1,
            'DIKIRIM'  => 2,
            'SELESAI'  => 3,
        ];

        $finalStatus = $request->status_pengiriman;
        $updatedLog = null;

        try {
            DB::transaction(function () use ($request, $id, $statusOrder, &$finalStatus, &$updatedLog) {
                $log = LogPengiriman::lockForUpdate()->findOrFail($id);
                $oldStatus = $log->status_pengiriman;

                if ($oldStatus === 'SELESAI') {
                    throw ValidationException::withMessages([
                        'status_pengiriman' => 'Pengiriman yang sudah berstatus SELESAI sudah terkunci dan tidak dapat diubah lagi.',
                    ]);
                }

                $oldRank = $statusOrder[$oldStatus] ?? 1;
                $newRank = $statusOrder[$request->status_pengiriman] ?? 1;

                if ($newRank < $oldRank) {
                    throw ValidationException::withMessages([
                        'status_pengiriman' => "Status pengiriman tidak dapat dimundurkan dari {$oldStatus} ke {$request->status_pengiriman}.",
                    ]);
                }

                $buktiPath = $log->bukti_serah_terima;
                $nextStatus = $request->status_pengiriman;
                $finalStatus = $nextStatus;

                $catatanInput = trim((string) ($request->input('catatan_pengiriman') ?? $request->input('bukti_teks') ?? ''));
                $noResiInput  = trim((string) ($request->input('no_resi') ?? ''));

                if ($request->hasFile('bukti_serah_terima')) {
                    $file = $request->file('bukti_serah_terima');
                    $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
                    $filename = 'bukti_terima_' . time() . '_' . Str::lower(Str::random(6)) . '.' . $ext;
                    $targetDir = public_path('uploads/bukti_terima');
                    if (!is_dir($targetDir)) {
                        mkdir($targetDir, 0755, true);
                    }
                    $file->move($targetDir, $filename);
                    $buktiPath = 'uploads/bukti_terima/' . $filename;
                } elseif ($catatanInput !== '' && !$log->isBuktiFile() && empty($buktiPath)) {
                    // Backward-compatibility: simpan teks bukti jika belum ada file gambar
                    $buktiPath = $catatanInput;
                }

                $updatePayload = [
                    'status_pengiriman'  => $nextStatus,
                    'bukti_serah_terima' => $buktiPath,
                ];

                if ($noResiInput !== '') {
                    $updatePayload['no_resi'] = $noResiInput;
                }

                if ($catatanInput !== '') {
                    $updatePayload['catatan_pengiriman'] = $catatanInput;
                }

                if (in_array($nextStatus, ['DIKIRIM', 'SELESAI'], true) && empty($log->dikirim_pada)) {
                    $updatePayload['dikirim_pada'] = now();
                }

                if ($nextStatus === 'SELESAI' && empty($log->selesai_pada)) {
                    $updatePayload['selesai_pada'] = now();
                }

                $log->update($updatePayload);

                if ($nextStatus === 'SELESAI' && $oldStatus !== 'SELESAI') {
                    PoProduk::where('no_po_produk', $log->no_po_produk)
                        ->update(['status_po' => PoProduk::STATUS_SELESAI]);
                }

                $updatedLog = $log->fresh(['poProduk.suratJalan']);
            });
        } catch (ValidationException $e) {
            $firstError = collect($e->errors())->flatten()->first() ?? 'Perubahan status pengiriman tidak valid.';
            return redirect()->back()->with('error', $firstError)->withErrors($e->errors());
        }

        $msg = $finalStatus === 'SELESAI'
            ? 'Konfirmasi Pengiriman Berhasil! Bukti serah terima tercatat dan status PO menjadi SELESAI (terkunci).'
            : "Status pengiriman berhasil diperbarui menjadi {$finalStatus}.";

        if ($updatedLog && in_array($finalStatus, ['DIKIRIM', 'SELESAI'], true)) {
            $syncResult = EcommerceApiService::syncShipmentStatus($updatedLog);
            if ($syncResult['status'] === 'success') {
                $msg .= ' Data pengiriman & bukti otomatis diperbarui di E-Commerce.';
            } elseif ($syncResult['status'] === 'error') {
                $msg .= ' (Catatan: Sinkronisasi otomatis ke E-Commerce gagal: ' . $syncResult['message'] . ' — silakan klik tombol Sinkron E-Commerce.)';
            }
        }

        return redirect()->route('shipments.index')
                         ->with('success', $msg);
    }

    /**
     * Kirim ulang / paksa sinkronisasi status pengiriman & bukti ke E-Commerce
     */
    public function syncToEcommerce($id)
    {
        $log = LogPengiriman::with(['poProduk.suratJalan'])->findOrFail($id);
        $result = EcommerceApiService::syncShipmentStatus($log);

        if ($result['status'] === 'success') {
            return redirect()->route('shipments.index')->with('success', $result['message']);
        }

        if ($result['status'] === 'skipped') {
            return redirect()->route('shipments.index')->with('success', $result['message']);
        }

        return redirect()->route('shipments.index')->with('error', 'Gagal sinkron ke E-Commerce: ' . ($result['message'] ?? 'Kesalahan tidak diketahui.'));
    }
}