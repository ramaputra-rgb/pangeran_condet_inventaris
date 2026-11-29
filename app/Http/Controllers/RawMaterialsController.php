<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\BahanProduksi;
use App\Models\TransaksiBeliBahan;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class RawMaterialsController extends Controller
{
    private string $auditLogFile = 'audit_log_bahan_produksi.json';

    /**
     * Helper Internal: Format angka stok agar rapi (tanpa .00 berlebih)
     */
    private function formatQty(float $val): string
    {
        $formatted = rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.');
        return $formatted === '' ? '0' : $formatted;
    }

    /**
     * Helper Internal: Mencatat Histori Audit Stok & Pengadaan Bahan Baku
     */
    private function recordAuditLog(string $aksi, string $kodeBahan, string $namaBahan, string $detail, ?string $alasan = null): void
    {
        $user = Auth::user();
        $logs = Storage::exists($this->auditLogFile)
            ? (json_decode(Storage::get($this->auditLogFile), true) ?? [])
            : [];

        array_unshift($logs, [
            'datetime'   => now()->format('d M Y H:i:s'),
            'user_name'  => $user->name ?? 'System',
            'role'       => strtoupper($user->role ?? 'STAFF'),
            'aksi'       => $aksi,
            'kode_bahan' => $kodeBahan,
            'nama_bahan' => $namaBahan,
            'detail'     => $detail,
            'alasan'     => trim((string) $alasan) !== '' ? trim((string) $alasan) : '-',
        ]);

        $logs = array_slice($logs, 0, 300);
        Storage::put($this->auditLogFile, json_encode($logs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function index(Request $request)
    {
        $materials = BahanProduksi::all();

        // 1. Hitung Statistik Ringkasan (Top-Bar)
        $totalBahanCount = $materials->count();
        $stokKritisCount = $materials->where('qty_stok', '<=', 5)->count();
        $totalPengadaanBulanIni = TransaksiBeliBahan::whereMonth('created_at', now()->month)
                                    ->whereYear('created_at', now()->year)
                                    ->sum('total_harga');

        // Preview kode transaksi berikutnya untuk form input nota
        $nextNo = (TransaksiBeliBahan::max('no_transaksi_beli') ?? 0) + 1;
        $nextTrsCode = 'TRS - ' . str_pad($nextNo, 3, '0', STR_PAD_LEFT) . ' - ' . now()->format('dmy');

        // 2. Query Riwayat Transaksi Beli Bahan
        $queryTx = TransaksiBeliBahan::with('bahanProduksi')->latest();

        if ($request->filled('periode')) {
            if ($request->periode === 'minggu_ini') {
                $queryTx->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]);
            } elseif ($request->periode === 'bulan_ini') {
                $queryTx->whereMonth('created_at', now()->month)->whereYear('created_at', now()->year);
            }
        }

        $rawTransactions = $queryTx->get();

        // Kelompokkan berdasarkan supplier & waktu transaksi (created_at)
        $groupedTransactions = $rawTransactions->groupBy(function ($item) {
            $waktu = $item->created_at ?? $item->tanggal ?? now();
            return $item->nama_supplier . '_' . Carbon::parse($waktu)->format('Y-m-d_H:i');
        });

        // Siapkan data detail transaksi terstruktur untuk modal pop-up
        $txDetailMap = [];
        foreach ($groupedTransactions as $groupKey => $items) {
            $firstItem = $items->first();
            $dt = Carbon::parse($firstItem->created_at ?? $firstItem->tanggal ?? now());
            $kodeTrs = 'TRS - ' . str_pad($firstItem->no_transaksi_beli, 3, '0', STR_PAD_LEFT) . ' - ' . $dt->format('dmy');

            $detailRows = [];
            $subtotalBarang = 0;
            $totalOngkirGroup = 0;

            foreach ($items as $item) {
                $qty = (float) $item->total_qty;
                $ongkirItem = (float) ($item->total_ongkir ?? 0);
                $hargaItemMurni = max(0, (float) $item->total_harga - $ongkirItem);
                $hargaSatuan = $qty > 0 ? round($hargaItemMurni / $qty) : 0;

                $subtotalBarang += $hargaItemMurni;
                $totalOngkirGroup += $ongkirItem;

                $detailRows[] = [
                    'nama_bahan'   => $item->bahanProduksi->nama_bahan ?? ('Bahan #' . $item->id_bahan),
                    'tipe'         => $item->bahanProduksi->tipe ?? '-',
                    'qty'          => $qty,
                    'satuan'       => $item->bahanProduksi->ukuran ?? 'Unit',
                    'harga_satuan' => $hargaSatuan,
                    'total_harga'  => $hargaItemMurni,
                ];
            }

            $txDetailMap[$groupKey] = [
                'kode_transaksi'  => $kodeTrs,
                'waktu_transaksi' => $dt->format('d/m/Y H:i:s'),
                'waktu_ringkas'   => $dt->format('d M Y H:i'),
                'nama_toko'       => $firstItem->nama_supplier,
                'total_item'      => $items->count(),
                'total_qty'       => $items->sum('total_qty'),
                'subtotal_barang' => round($subtotalBarang),
                'total_ongkir'    => round($totalOngkirGroup),
                'total_harga'     => round($items->sum('total_harga')),
                'items'           => $detailRows,
            ];
        }

        // 3. Ambil Histori Audit Stok Bahan
        $auditLogs = Storage::exists($this->auditLogFile)
            ? (json_decode(Storage::get($this->auditLogFile), true) ?? [])
            : [];

        return view('inventory.raw_materials', compact(
            'materials',
            'groupedTransactions',
            'txDetailMap',
            'nextTrsCode',
            'totalBahanCount',
            'stokKritisCount',
            'totalPengadaanBulanIni',
            'auditLogs'
        ));
    }

    /**
     * 1. INPUT MASTER BAHAN PRODUKSI BARU + CATAT AUDIT
     */
    public function storeMaterial(Request $request)
    {
        $normalizedName = BahanProduksi::normalizeName($request->input('nama_bahan'));
        $request->merge(['nama_bahan' => $normalizedName]);

        $request->validate([
            'nama_bahan' => [
                'required',
                'string',
                'max:255',
                Rule::unique('bahan_produksi', 'nama_bahan'),
            ],
            'tipe'     => 'required|string',
            'ukuran'   => 'required|string',
            'qty_stok' => 'required|numeric|min:0',
            'catatan'  => 'nullable|string|max:255',
        ], [
            'nama_bahan.unique' => 'Data Sudah Terdaftar! Bahan baku "' . BahanProduksi::formatDisplayName($normalizedName) . '" sudah ada di sistem.',
        ]);

        $satuan = trim($request->ukuran);
        $stokAwal = (float) $request->qty_stok;

        $bahan = BahanProduksi::create([
            'nama_bahan' => $normalizedName,
            'tipe'       => $request->tipe,
            'ukuran'     => $satuan,
            'qty_stok'   => $stokAwal,
        ]);

        $this->recordAuditLog(
            'TAMBAH BAHAN',
            'BAHAN-00' . $bahan->id_bahan,
            $bahan->nama_bahan,
            'Menambahkan master bahan baru (' . $bahan->tipe . ', satuan: ' . $satuan . ') dengan stok awal ' . $this->formatQty($stokAwal) . ' ' . $satuan,
            $request->input('catatan') ?: 'Penambahan master bahan baku baru'
        );

        return redirect()->route('raw-materials.index')
                         ->with('success', 'Data Berhasil Disimpan! Master bahan baku baru telah terdaftar dan dicatat di histori audit.');
    }

    /**
     * EDIT MASTER BAHAN PRODUKSI & PENYESUAIAN STOK + ALASAN AUDIT
     */
    public function updateMaterial(Request $request, $id)
    {
        $bahan = BahanProduksi::findOrFail($id);

        $normalizedName = BahanProduksi::normalizeName($request->input('nama_bahan'));
        $request->merge(['nama_bahan' => $normalizedName]);

        $oldStok = (float) $bahan->qty_stok;
        $newStokInput = (float) $request->input('qty_stok', $oldStok);
        $isStokChanged = abs($newStokInput - $oldStok) > 0.0001;

        $request->validate([
            'nama_bahan' => [
                'required',
                'string',
                'max:255',
                Rule::unique('bahan_produksi', 'nama_bahan')->ignore($bahan->id_bahan, 'id_bahan'),
            ],
            'tipe'             => 'required|string',
            'ukuran'           => 'required|string',
            'qty_stok'         => 'required|numeric|min:0',
            'alasan_perubahan' => [
                Rule::requiredIf($isStokChanged),
                'nullable',
                'string',
                'max:255',
            ],
        ], [
            'nama_bahan.unique'         => 'Data Sudah Terdaftar! Nama bahan baku "' . BahanProduksi::formatDisplayName($normalizedName) . '" telah digunakan oleh item lain.',
            'alasan_perubahan.required' => 'Alasan perubahan stok wajib diisi jika jumlah stok diubah.',
        ]);

        $oldNama = $bahan->nama_bahan;
        $oldTipe = $bahan->tipe;
        $oldUkuran = $bahan->ukuran;

        $newSatuan = trim($request->ukuran);
        $newStok = (float) $request->qty_stok;

        $bahan->update([
            'nama_bahan' => $normalizedName,
            'tipe'       => $request->tipe,
            'ukuran'     => $newSatuan,
            'qty_stok'   => $newStok,
        ]);

        $selisih = $newStok - $oldStok;
        $kodeBahan = 'BAHAN-00' . $bahan->id_bahan;

        if (abs($selisih) > 0.0001) {
            $tanda = $selisih > 0 ? '+' : '';
            $detail = 'Penyesuaian stok dari ' . $this->formatQty($oldStok) . ' ' . $oldUkuran
                . ' menjadi ' . $this->formatQty($newStok) . ' ' . $newSatuan
                . ' (Selisih: ' . $tanda . $this->formatQty($selisih) . ' ' . $newSatuan . ')';

            if ($oldNama !== $normalizedName || $oldTipe !== $request->tipe || $oldUkuran !== $newSatuan) {
                $detail .= ' · Pembaruan atribut master bahan';
            }

            $this->recordAuditLog(
                'UBAH STOK',
                $kodeBahan,
                $bahan->nama_bahan,
                $detail,
                $request->input('alasan_perubahan')
            );
        } else {
            $this->recordAuditLog(
                'EDIT MASTER',
                $kodeBahan,
                $bahan->nama_bahan,
                'Memperbarui informasi master bahan (' . $bahan->tipe . ', satuan: ' . $newSatuan . ', stok tetap ' . $this->formatQty($newStok) . ' ' . $newSatuan . ')',
                $request->input('alasan_perubahan') ?: 'Pembaruan data master bahan baku'
            );
        }

        return redirect()->route('raw-materials.index')
                         ->with('success', 'Master bahan baku berhasil diperbarui dan tercatat di histori audit!');
    }

    /**
     * HAPUS MASTER BAHAN PRODUKSI + CATAT AUDIT
     */
    public function destroyMaterial($id)
    {
        $bahan = BahanProduksi::findOrFail($id);

        $kodeBahan = 'BAHAN-00' . $bahan->id_bahan;
        $namaBahan = $bahan->nama_bahan;
        $sisaStok = $this->formatQty((float) $bahan->qty_stok) . ' ' . $bahan->ukuran;

        $bahan->delete();

        $this->recordAuditLog(
            'HAPUS BAHAN',
            $kodeBahan,
            $namaBahan,
            'Menghapus master bahan baku dari daftar (sisa stok terakhir: ' . $sisaStok . ')',
            'Penghapusan data master bahan baku'
        );

        return redirect()->route('raw-materials.index')
                         ->with('success', 'Master bahan baku berhasil dihapus dan tercatat di histori audit!');
    }

    /**
     * 2. CATAT NOTA PEMBELIAN BAHAN + CATAT AUDIT BARANG MASUK
     */
    public function storePurchase(Request $request)
    {
        $request->validate([
            'nama_supplier'  => 'required|string|max:255',
            'total_ongkir'   => 'nullable|numeric|min:0',
            'bahan_ids'      => 'required|array|min:1',
            'qty'            => 'required|array|min:1',
            'harga_satuan'   => 'nullable|array',
            'harga_total'    => 'required|array|min:1',
        ]);

        $recentDuplicate = TransaksiBeliBahan::where('nama_supplier', trim($request->nama_supplier))
            ->where('created_at', '>=', now()->subMinute())
            ->first();

        if ($recentDuplicate) {
            return redirect()->back()->with('error', 'Data Sudah Terdaftar! Nota pembelian dari supplier ini baru saja diinput.');
        }

        DB::transaction(function () use ($request) {
            $jumlahBaris = count($request->bahan_ids);
            $ongkirPerItem = $jumlahBaris > 0 ? (($request->total_ongkir ?? 0) / $jumlahBaris) : 0;
            $supplier = trim($request->nama_supplier);

            foreach ($request->bahan_ids as $idx => $idBahan) {
                $q = (float) ($request->qty[$idx] ?? 0);
                $hargaSatuan = (float) ($request->harga_satuan[$idx] ?? 0);
                $h = isset($request->harga_total[$idx]) && $request->harga_total[$idx] !== ''
                    ? (float) $request->harga_total[$idx]
                    : ($q * $hargaSatuan);

                if ($idBahan && $q > 0) {
                    $totalItemHarga = $h + $ongkirPerItem;

                    $tx = TransaksiBeliBahan::create([
                        'nama_supplier' => $supplier,
                        'total_qty'     => $q,
                        'total_harga'   => $totalItemHarga,
                        'total_ongkir'  => $ongkirPerItem,
                        'id_bahan'      => $idBahan,
                    ]);

                    $bahan = BahanProduksi::find($idBahan);
                    if ($bahan) {
                        $stokSebelum = (float) $bahan->qty_stok;
                        $stokSesudah = $stokSebelum + $q;
                        $bahan->increment('qty_stok', $q);

                        $kodeTrs = 'TRS-' . str_pad($tx->no_transaksi_beli, 3, '0', STR_PAD_LEFT);
                        $this->recordAuditLog(
                            'BELI BAHAN',
                            'BAHAN-00' . $bahan->id_bahan,
                            $bahan->nama_bahan,
                            'Pembelian masuk +' . $this->formatQty($q) . ' ' . $bahan->ukuran
                                . ' (Stok: ' . $this->formatQty($stokSebelum) . ' → ' . $this->formatQty($stokSesudah) . ' ' . $bahan->ukuran . ')'
                                . ' · Total Rp ' . number_format($totalItemHarga, 0, ',', '.'),
                            'Nota ' . $kodeTrs . ' dari Supplier: ' . $supplier
                        );
                    }
                }
            }
        });

        return redirect()->route('raw-materials.index')
                         ->with('success', 'Data Berhasil Disimpan! Nota pembelian dicatat, stok bahan bertambah, dan masuk ke histori audit.');
    }

    /**
     * 3. HAPUS / PENYESUAIAN NOTA PEMBELIAN + CATAT AUDIT KOREKSI
     */
    public function destroyPurchaseGroup(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
        ]);

        DB::transaction(function () use ($request) {
            foreach ($request->ids as $id) {
                $tx = TransaksiBeliBahan::find($id);
                if ($tx) {
                    if ($tx->id_bahan && $tx->total_qty > 0) {
                        $bahan = BahanProduksi::find($tx->id_bahan);
                        if ($bahan) {
                            $stokSebelum = (float) $bahan->qty_stok;
                            $newStok = max(0, $stokSebelum - (float) $tx->total_qty);
                            $bahan->update(['qty_stok' => $newStok]);

                            $kodeTrs = 'TRS-' . str_pad($tx->no_transaksi_beli, 3, '0', STR_PAD_LEFT);
                            $this->recordAuditLog(
                                'BATAL BELI',
                                'BAHAN-00' . $bahan->id_bahan,
                                $bahan->nama_bahan,
                                'Pembatalan pembelian -' . $this->formatQty((float) $tx->total_qty) . ' ' . $bahan->ukuran
                                    . ' (Stok: ' . $this->formatQty($stokSebelum) . ' → ' . $this->formatQty($newStok) . ' ' . $bahan->ukuran . ')',
                                'Hapus Nota ' . $kodeTrs . ' (Supplier: ' . $tx->nama_supplier . ')'
                            );
                        }
                    }
                    $tx->delete();
                }
            }
        });

        return redirect()->route('raw-materials.index')
                         ->with('success', 'Hapus Data Berhasil! Nota pembelian dihapus dan penyesuaian stok bahan tercatat di histori audit.');
    }
}