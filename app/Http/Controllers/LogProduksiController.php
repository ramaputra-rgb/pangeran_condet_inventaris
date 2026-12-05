<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\LogProduksi;
use App\Models\DetailProduksi;
use App\Models\PoProduk;
use App\Models\ProdukJadi;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class LogProduksiController extends Controller
{
    private string $poAuditLogFile = 'audit_log_po_produk.json';

    private function recordPoAuditLog(string $aksi, string $kodePo, string $pelanggan, string $detail, ?string $alasan = null): void
    {
        $user = Auth::user();
        $logs = Storage::exists($this->poAuditLogFile)
            ? json_decode(Storage::get($this->poAuditLogFile), true) ?? []
            : [];

        array_unshift($logs, [
            'datetime'  => now()->format('d M Y H:i:s'),
            'user_name' => $user->name ?? 'System',
            'role'      => strtoupper($user->role ?? 'STAFF'),
            'aksi'      => $aksi,
            'kode_po'   => $kodePo,
            'pelanggan' => $pelanggan,
            'detail'    => $detail,
            'alasan'    => $alasan ?: '-',
        ]);

        $logs = array_slice($logs, 0, 200);
        Storage::put($this->poAuditLogFile, json_encode($logs, JSON_PRETTY_PRINT));
    }

    /**
     * Alokasi otomatis stok & transisi PO ke STOK_DIPOTONG segera setelah batch Lulus QC,
     * agar alur konsisten satu arah: PO -> Penggorengan Batch & QC -> Pengiriman & Surat Jalan
     * (tidak kembali ke batch lagi meski ada Grade B / selisih hasil goreng).
     *
     * @return array{ready_for_shipment: bool, po: ?PoProduk, allocated_qty: int}
     */
    private function finalizePoAfterBatchApproved(LogProduksi $log): array
    {
        if (!$log->no_po_produk) {
            return ['ready_for_shipment' => false, 'po' => null, 'allocated_qty' => 0];
        }

        $po = PoProduk::with(['detailAlokasi.produkJadi', 'logProduksi.detailProduksi', 'logPengiriman'])
            ->lockForUpdate()
            ->find($log->no_po_produk);

        if (!$po || $po->isInternalStockPo() || $po->isAlreadyAllocatedOrShipped()) {
            return ['ready_for_shipment' => false, 'po' => $po, 'allocated_qty' => 0];
        }

        if ($po->hasPendingBatch()) {
            return ['ready_for_shipment' => false, 'po' => $po, 'allocated_qty' => 0];
        }

        // Alokasikan stok fisik yang tersedia (anti-minus) & langsung naikkan status PO ke Siap Kirim
        $allocatedQty = $po->allocateAvailableStock();

        $po->update(['status_po' => PoProduk::STATUS_STOK_DIPOTONG]);

        $kodePo = 'PO-' . str_pad((string) $po->no_po_produk, 4, '0', STR_PAD_LEFT);
        $this->recordPoAuditLog(
            'QC LULUS -> SIAP KIRIM',
            $kodePo,
            (string) $po->nama_pelanggan,
            'Batch BCH-' . str_pad((string) $log->no_batch, 4, '0', STR_PAD_LEFT) . ' lulus QC (' . number_format((int) $log->jml_grade_A) . ' pcs Grade A, ' . number_format((int) $log->jml_grade_B) . ' pcs Grade B). Dialokasikan ' . number_format($allocatedQty) . ' Pcs untuk Pengiriman & Surat Jalan.',
            'Transisi Otomatis Pasca QC'
        );

        return ['ready_for_shipment' => true, 'po' => $po, 'allocated_qty' => $allocatedQty];
    }

    public function index(Request $request)
    {
        $selectedPoNo = $request->get('no_po');

        $logProduksi = LogProduksi::with(['poProduk.suratJalan', 'poProduk.logPengiriman', 'poProduk.logProduksi', 'poProduk.detailAlokasi', 'detailProduksi.produkJadi'])
                        ->latest()
                        ->get();

        // Hanya tampilkan PO yang benar-benar masih membutuhkan penjadwalan batch produksi
        $poList = PoProduk::with(['detailAlokasi.produkJadi', 'logProduksi.detailProduksi', 'logPengiriman'])
                    ->where('nama_pelanggan', '!=', 'STOK INTERNAL GUDANG')
                    ->whereIn('status_po', [PoProduk::STATUS_PENDING, PoProduk::STATUS_PROSES])
                    ->whereNull('no_ref')
                    ->latest()
                    ->get()
                    ->filter(fn (PoProduk $po) => $po->canScheduleBatch())
                    ->values();

        // Jika datang dari link ?no_po=..., pastikan PO tersebut masih valid untuk batch
        if ($selectedPoNo !== null && $selectedPoNo !== '') {
            $isEligibleSelected = $poList->contains(fn (PoProduk $po) => (string) $po->no_po_produk === (string) $selectedPoNo);
            if (!$isEligibleSelected) {
                $requestedPo = PoProduk::with(['detailAlokasi.produkJadi', 'logProduksi.detailProduksi', 'suratJalan', 'logPengiriman'])
                    ->find($selectedPoNo);

                if ($requestedPo && !$requestedPo->isInternalStockPo()) {
                    $kodePo = 'PO-' . str_pad((string) $requestedPo->no_po_produk, 4, '0', STR_PAD_LEFT);
                    if ($requestedPo->canIssueSuratJalan()) {
                        return redirect()->route('shipments.index', ['no_po' => $requestedPo->no_po_produk])
                            ->with('success', "{$kodePo} sudah lulus produksi & siap dikirim. Lanjutkan penerbitan Surat Jalan di halaman Pengiriman.");
                    }
                    if ($requestedPo->isAlreadyAllocatedOrShipped()) {
                        return redirect()->route('shipments.index')
                            ->with('error', "{$kodePo} sudah berada di tahap Pengiriman/Selesai dan tidak dapat masuk ke batch produksi lagi.");
                    }
                }

                $selectedPoNo = null;
            }
        }

        $products = ProdukJadi::all();

        // Mapping pesanan barang rengginang per PO agar otomatis & konsisten (hanya sisa yang belum digoreng)
        $poDataMap = [];
        foreach ($poList as $po) {
            $hasilGorengPerProduk = $po->approvedQtyPerProduct();

            $items = [];
            foreach ($po->detailAlokasi as $alokasi) {
                $idProd = (int) $alokasi->id_produk_jadi;
                $targetQty = (int) $alokasi->jml_alokasi;
                $sudahGoreng = (int) ($hasilGorengPerProduk[$idProd] ?? 0);
                $sisaQty = max(0, $targetQty - $sudahGoreng);
                $stokGudang = (int) ($alokasi->produkJadi->stok ?? 0);

                if ($sisaQty <= 0) {
                    continue;
                }

                $items[] = [
                    'id_produk_jadi' => $idProd,
                    'nama_produk'    => $alokasi->produkJadi->nama_produk ?? ('Produk #' . $idProd),
                    'target_qty'     => $targetQty,
                    'sudah_goreng'   => $sudahGoreng,
                    'sisa_qty'       => $sisaQty,
                    'stok_gudang'    => $stokGudang,
                    'qty_default'    => $sisaQty,
                ];
            }

            $poDataMap[$po->no_po_produk] = [
                'no_po_produk'   => $po->no_po_produk,
                'nama_pelanggan' => $po->nama_pelanggan,
                'nama_penerima'  => $po->nama_penerima ?? $po->nama_pelanggan,
                'tipe_jual'      => $po->tipe_jual,
                'status_po'      => $po->status_po,
                'jumlah_po'      => (int) $po->jumlah_po,
                'items'          => $items,
            ];
        }

        // Mapping data batch untuk modal Selesai Produksi & Input QC
        $batchQcMap = [];
        foreach ($logProduksi as $log) {
            $detailItems = [];
            foreach ($log->detailProduksi as $det) {
                $detailItems[] = [
                    'detail_id'      => $det->id,
                    'id_produk_jadi' => $det->id_produk_jadi,
                    'nama_produk'    => $det->produkJadi->nama_produk ?? ('Produk #' . $det->id_produk_jadi),
                    'target_qty'     => (int) $det->jml_produk_jadi,
                ];
            }

            $isInternal = !$log->no_po_produk || ($log->poProduk && $log->poProduk->nama_pelanggan === 'STOK INTERNAL GUDANG');

            $batchQcMap[$log->no_batch] = [
                'no_batch'     => $log->no_batch,
                'kode_batch'   => 'BATCH-00' . $log->no_batch,
                'tgl_produksi' => \Carbon\Carbon::parse($log->tgl_produksi)->format('d M Y'),
                'sumber'       => $isInternal
                    ? 'Stok Internal Gudang (Tanpa Acuan PO)'
                    : 'PO-00' . $log->no_po_produk . ' — ' . ($log->poProduk->nama_pelanggan ?? '-'),
                'ket'          => $log->ket ?? '',
                'items'        => $detailItems,
            ];
        }

        return view('production.log_produksi', compact(
            'logProduksi',
            'poList',
            'products',
            'selectedPoNo',
            'poDataMap',
            'batchQcMap'
        ));
    }

    /**
     * TAHAP 1: INPUT REQUEST / JADWAL BATCH PRODUKSI DAPUR (BELUM MENAMBAH STOK & GRADE)
     * Mendukung 2 Mode: 'po' (Acuan PO Pelanggan) & 'stok_gudang' (Tanpa Acuan PO)
     */
    public function store(Request $request)
    {
        $mode = $request->input('mode_produksi', 'stok_gudang');

        $rules = [
            'mode_produksi'   => 'required|in:po,stok_gudang',
            'tgl_produksi'    => 'required|date',
            'waktu_produksi'  => 'nullable|string',
            'rentang_tgl_exp' => 'nullable|date',
            'produk_ids'      => 'required|array|min:1',
            'produk_ids.*'    => 'required|distinct|exists:produk_jadi,id_produk_jadi',
            'produk_qty'      => 'required|array|min:1',
            'produk_qty.*'    => 'required|integer|min:1',
            'ket'             => 'nullable|string',
        ];

        if ($mode === 'po') {
            $rules['no_po_produk'] = 'required|exists:po_produk,no_po_produk';
        }

        $request->validate($rules, [
            'produk_ids.*.distinct' => 'Varian produk yang sama tidak boleh dipilih lebih dari satu kali dalam satu batch.',
        ]);

        if ($mode === 'po') {
            $poForCheck = PoProduk::with(['detailAlokasi.produkJadi', 'logProduksi.detailProduksi', 'logPengiriman'])
                ->findOrFail($request->no_po_produk);

            $kodePo = 'PO-' . str_pad((string) $poForCheck->no_po_produk, 4, '0', STR_PAD_LEFT);

            if ($poForCheck->isInternalStockPo()) {
                throw ValidationException::withMessages([
                    'no_po_produk' => 'PO internal gudang tidak dapat dijadwalkan melalui mode Batch PO.',
                ]);
            }

            if ($poForCheck->isAlreadyAllocatedOrShipped()) {
                throw ValidationException::withMessages([
                    'no_po_produk' => "Ditolak! {$kodePo} sudah berada di tahap siap kirim / pengiriman ({$poForCheck->status_po}) dan tidak boleh kembali ke batch produksi.",
                ]);
            }

            if ($poForCheck->hasPendingBatch()) {
                throw ValidationException::withMessages([
                    'no_po_produk' => "Ditolak! {$kodePo} masih memiliki batch produksi yang sedang diproses di dapur. Selesaikan Input Hasil QC terlebih dahulu.",
                ]);
            }

            if (!$poForCheck->canScheduleBatch()) {
                throw ValidationException::withMessages([
                    'no_po_produk' => "Ditolak! Target produksi {$kodePo} sudah terpenuhi sepenuhnya dan harus dilanjutkan ke Pengiriman & Surat Jalan (tidak ke batch lagi).",
                ]);
            }

            if ($poForCheck->detailAlokasi->isNotEmpty()) {
                $submittedByProduct = [];
                foreach ($request->produk_ids as $index => $idProduk) {
                    $prodId = (int) $idProduk;
                    $qty = (int) ($request->produk_qty[$index] ?? 0);
                    if ($prodId > 0 && $qty > 0) {
                        $submittedByProduct[$prodId] = ($submittedByProduct[$prodId] ?? 0) + $qty;
                    }
                }

                $productNames = [];
                foreach ($poForCheck->detailAlokasi as $alokasi) {
                    $prodId = (int) $alokasi->id_produk_jadi;
                    $productNames[$prodId] = $alokasi->produkJadi->nama_produk ?? ('Produk #' . $prodId);
                }

                $remainingByProduct = $poForCheck->remainingProductionQtyPerProduct();

                foreach ($remainingByProduct as $prodId => $minQty) {
                    $submittedQty = (int) ($submittedByProduct[$prodId] ?? 0);

                    if ($submittedQty < $minQty) {
                        throw ValidationException::withMessages([
                            'produk_qty' => "Ditolak! Target qty {$productNames[$prodId]} dikunci sesuai pesanan PO minimal {$minQty} pcs dan tidak boleh diturunkan.",
                        ]);
                    }
                }
            }
        }

        DB::transaction(function () use ($request, $mode) {
            $noPoProduk = null;

            if ($mode === 'po') {
                $noPoProduk = $request->no_po_produk;
            } else {
                // Cek apakah kolom no_po_produk pada tabel log_produksi nullable atau tidak
                $colInfo = DB::select("SHOW COLUMNS FROM log_produksi LIKE 'no_po_produk'");
                $isNullable = !empty($colInfo) && strtoupper($colInfo[0]->Null ?? '') === 'YES';

                if (!$isNullable) {
                    $internalPo = PoProduk::firstOrCreate(
                        ['nama_pelanggan' => 'STOK INTERNAL GUDANG'],
                        [
                            'nama_penerima'      => 'Gudang Produk Jadi Condet',
                            'tipe_jual'          => 'Stok Opname',
                            'jumlah_po'          => 0,
                            'tgl_po'             => now()->toDateString(),
                            'tgl_jatuh_tempo_po' => now()->addYear()->toDateString(),
                            'status_po'          => 'SELESAI',
                            'alamat_pelanggan'   => 'Dapur Produksi Condet',
                        ]
                    );
                    $noPoProduk = $internalPo->no_po_produk;
                }
            }

            $defaultKet = $mode === 'po'
                ? 'Batch penggorengan dapur untuk PO-00' . $noPoProduk
                : 'Batch produksi mandiri untuk stok gudang (Non-PO)';

            // 1. Simpan Header Batch dalam status PENDING (Sedang Proses Produksi Dapur)
            $log = LogProduksi::create([
                'no_po_produk'    => $noPoProduk,
                'tgl_produksi'    => $request->tgl_produksi,
                'waktu_produksi'  => $request->filled('waktu_produksi') ? $request->waktu_produksi : null,
                'rentang_tgl_exp' => $request->rentang_tgl_exp ?? date('Y-m-d', strtotime('+3 months')),
                'jml_grade_A'     => 0,
                'jml_grade_B'     => 0,
                'status_approval' => 'PENDING',
                'ket'             => $request->ket ?: $defaultKet,
            ]);

            // 2. Simpan Rencana / Target Item yang Digoreng (Belum menambah stok sampai QC selesai)
            foreach ($request->produk_ids as $index => $idProduk) {
                $qty = (int) ($request->produk_qty[$index] ?? 0);

                if ($idProduk && $qty > 0) {
                    DetailProduksi::create([
                        'no_batch'        => $log->no_batch,
                        'id_produk_jadi'  => $idProduk,
                        'jml_produk_jadi' => $qty,
                    ]);
                }
            }

            // 3. Jika berasal dari PO, pastikan status PO menjadi PROSES (Sedang Digoreng)
            if ($mode === 'po' && $noPoProduk) {
                $po = PoProduk::find($noPoProduk);
                if ($po && $po->status_po === 'PENDING') {
                    $po->update(['status_po' => 'PROSES']);
                }
            }
        });

        return redirect()->route('log-produksi.index')
                         ->with('success', 'Batch Produksi dijadwalkan! Silakan klik "Selesai & Input QC" setelah proses penggorengan selesai.');
    }

    /**
     * TAHAP 2: UPDATE STATUS SELESAI PRODUKSI & INPUT HASIL QC (GRADE A & GRADE B)
     * Barulah pada tahap ini stok produk jadi bertambah sesuai hasil QC riil.
     */
    public function completeQc(Request $request, $id)
    {
        $request->validate([
            'grade_a_qty'   => 'required|array|min:1',
            'grade_a_qty.*' => 'required|integer|min:0',
            'jml_grade_B'   => 'nullable|integer|min:0',
            'ket'           => 'nullable|string',
        ]);

        $log = LogProduksi::with(['detailProduksi', 'poProduk'])->findOrFail($id);

        if (strtoupper($log->status_approval) === 'APPROVED') {
            return redirect()->back()->with('error', 'Batch ini sudah selesai dan terverifikasi QC.');
        }

        $poTransition = ['ready_for_shipment' => false, 'po' => null, 'allocated_qty' => 0];

        DB::transaction(function () use ($request, $log, &$poTransition) {
            $totalGradeA = 0;
            $gradeB = (int) ($request->jml_grade_B ?? 0);

            foreach ($log->detailProduksi as $detail) {
                $qtyLolosQc = (int) ($request->grade_a_qty[$detail->id] ?? 0);

                // Perbarui jumlah aktual lolos QC pada detail batch
                $detail->update([
                    'jml_produk_jadi' => $qtyLolosQc,
                ]);

                // Tambahkan stok riil Grade A ke Gudang Produk Jadi
                if ($qtyLolosQc > 0) {
                    $produk = ProdukJadi::find($detail->id_produk_jadi);
                    if ($produk) {
                        $produk->increment('stok', $qtyLolosQc);
                    }
                }

                $totalGradeA += $qtyLolosQc;
            }

            // Alokasi stok Remahan (Grade B) jika ada
            if ($gradeB > 0) {
                $produkRemahan = ProdukJadi::where('nama_produk', 'LIKE', '%Remahan%')->first();
                if ($produkRemahan) {
                    $produkRemahan->increment('stok', $gradeB);
                } else {
                    ProdukJadi::create([
                        'nama_produk' => 'Rengginang Remahan (Grade B)',
                        'varian'      => 'Mix',
                        'netto'       => '500g',
                        'harga_jual'  => 15000,
                        'stok'        => $gradeB,
                    ]);
                }
            }

            $log->update([
                'jml_grade_A'     => $totalGradeA,
                'jml_grade_B'     => $gradeB,
                'status_approval' => 'APPROVED',
                'ket'             => $request->ket ?: $log->ket,
            ]);

            $poTransition = $this->finalizePoAfterBatchApproved($log);
        });

        if ($poTransition['ready_for_shipment'] && $poTransition['po']) {
            $kodePo = 'PO-' . str_pad((string) $poTransition['po']->no_po_produk, 4, '0', STR_PAD_LEFT);
            return redirect()->route('shipments.index', ['no_po' => $poTransition['po']->no_po_produk])
                             ->with('success', "Produksi Selesai & Lulus QC! {$kodePo} otomatis dialokasikan (" . number_format((int) $poTransition['allocated_qty']) . ' pcs) dan siap langsung dikirim — silakan terbitkan Surat Jalan.');
        }

        return redirect()->route('log-produksi.index', ['tab' => 'log-produksi'])
                         ->with('success', 'Produksi Selesai & Hasil QC Tersimpan! Batch telah dipindahkan ke Log produksi dan stok Grade A/B ditambahkan ke gudang.');
    }

    public function approveBatch($id)
    {
        $log = LogProduksi::findOrFail($id);
        $poTransition = ['ready_for_shipment' => false, 'po' => null, 'allocated_qty' => 0];

        DB::transaction(function () use ($log, &$poTransition) {
            $log->update(['status_approval' => 'APPROVED']);
            $poTransition = $this->finalizePoAfterBatchApproved($log);
        });

        if ($poTransition['ready_for_shipment'] && $poTransition['po']) {
            $kodePo = 'PO-' . str_pad((string) $poTransition['po']->no_po_produk, 4, '0', STR_PAD_LEFT);
            return redirect()->route('shipments.index', ['no_po' => $poTransition['po']->no_po_produk])
                             ->with('success', "Batch BATCH-00{$id} di-approve! {$kodePo} otomatis siap kirim — silakan terbitkan Surat Jalan.");
        }

        return redirect()->route('log-produksi.index', ['tab' => 'log-produksi'])
                         ->with('success', 'Batch BATCH-00' . $id . ' berhasil di-approve dan masuk ke Log produksi!');
    }

    /**
     * HAPUS BATCH YANG MASIH PENDING (JIKA SALAH INPUT)
     */
    public function destroy($id)
    {
        $log = LogProduksi::findOrFail($id);

        if (strtoupper($log->status_approval) === 'APPROVED') {
            return redirect()->back()->with('error', 'Batch yang sudah Selesai & Lolos QC tidak dapat dihapus karena stok sudah masuk ke gudang.');
        }

        $noPoProduk = $log->no_po_produk;

        DB::transaction(function () use ($log, $noPoProduk) {
            $log->detailProduksi()->delete();
            $log->delete();

            if ($noPoProduk) {
                $po = PoProduk::with('logProduksi')->find($noPoProduk);
                if ($po && $po->status_po === 'PROSES' && $po->logProduksi->isEmpty()) {
                    $po->update(['status_po' => 'PENDING']);
                }
            }
        });

        return redirect()->route('log-produksi.index')
                         ->with('success', 'Batch BATCH-00' . $id . ' berhasil dibatalkan/dihapus.');
    }
}