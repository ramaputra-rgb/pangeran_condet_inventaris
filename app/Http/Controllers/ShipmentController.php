<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\SuratJalan;
use App\Models\LogPengiriman;
use App\Models\PoProduk;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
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
     * Hanya menerima PO berstatus STOK_DIPOTONG yang belum memiliki Surat Jalan.
     */
    public function storeSuratJalan(Request $request)
    {
        $request->validate([
            'tgl_terbit'    => 'nullable|date',
            'nama_penerima' => 'required|string|max:255',
            'nama_kurir'    => 'required|string|max:255',
            'ket'           => 'nullable|string',
            'no_po_produk'  => 'required|exists:po_produk,no_po_produk',
        ]);

        try {
            DB::transaction(function () use ($request) {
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

                $sj = SuratJalan::create([
                    'tgl_terbit'    => $tglTerbit,
                    'nama_penerima' => trim($request->nama_penerima),
                    'nama_kurir'    => $kurir,
                    'ket'           => $request->ket ?? 'Diterbitkan otomatis dari PO Pelanggan',
                ]);

                $po->update([
                    'no_ref'    => $sj->no_ref,
                    'status_po' => PoProduk::STATUS_DIKIRIM,
                ]);

                LogPengiriman::create([
                    'Tanggal'           => $tglTerbit,
                    'no_po_produk'      => $po->no_po_produk,
                    'status_pengiriman' => 'DIPROSES',
                ]);
            });
        } catch (ValidationException $e) {
            return redirect()->back()->withErrors($e->errors())->withInput();
        }

        return redirect()->route('shipments.index')
                         ->with('success', 'Surat Jalan Berhasil Diterbitkan! Log pengiriman aktif dan status PO otomatis menjadi DIKIRIM.');
    }

    /**
     * KONFIRMASI PENGIRIMAN SELESAI & UPLOAD BUKTI SERAH TERIMA
     * Status hanya dapat bergerak maju (DIPROSES -> DIKIRIM -> SELESAI) dan terkunci setelah SELESAI.
     */
    public function updateShipmentStatus(Request $request, $id)
    {
        $request->validate([
            'status_pengiriman'  => 'required|in:DIPROSES,DIKIRIM,SELESAI',
            'bukti_serah_terima' => 'nullable|file|image|mimes:jpeg,png,jpg|max:2048',
            'bukti_teks'         => 'nullable|string',
        ]);

        $statusOrder = [
            'DIPROSES' => 1,
            'DIKIRIM'  => 2,
            'SELESAI'  => 3,
        ];

        $finalStatus = $request->status_pengiriman;

        try {
            DB::transaction(function () use ($request, $id, $statusOrder, &$finalStatus) {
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

                if ($nextStatus === 'SELESAI') {
                    if ($request->hasFile('bukti_serah_terima')) {
                        $file = $request->file('bukti_serah_terima');
                        $filename = 'bukti_terima_' . time() . '.' . $file->getClientOriginalExtension();
                        $file->move(public_path('uploads/bukti_terima'), $filename);
                        $buktiPath = 'uploads/bukti_terima/' . $filename;
                    } elseif ($request->filled('bukti_teks')) {
                        $buktiPath = $request->bukti_teks;
                    }
                }

                $log->update([
                    'status_pengiriman'  => $nextStatus,
                    'bukti_serah_terima' => $buktiPath,
                ]);

                if ($nextStatus === 'SELESAI' && $oldStatus !== 'SELESAI') {
                    PoProduk::where('no_po_produk', $log->no_po_produk)
                        ->update(['status_po' => PoProduk::STATUS_SELESAI]);
                }
            });
        } catch (ValidationException $e) {
            $firstError = collect($e->errors())->flatten()->first() ?? 'Perubahan status pengiriman tidak valid.';
            return redirect()->back()->with('error', $firstError)->withErrors($e->errors());
        }

        $msg = $finalStatus === 'SELESAI'
            ? 'Konfirmasi Pengiriman Berhasil! Bukti serah terima tercatat dan status PO menjadi SELESAI (terkunci).'
            : "Status pengiriman berhasil diperbarui menjadi {$finalStatus}.";

        return redirect()->route('shipments.index')
                         ->with('success', $msg);
    }
}