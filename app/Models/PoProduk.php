<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PoProduk extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'PENDING';
    public const STATUS_PROSES = 'PROSES';
    public const STATUS_STOK_DIPOTONG = 'STOK_DIPOTONG';
    public const STATUS_DIKIRIM = 'DIKIRIM';
    public const STATUS_SELESAI = 'SELESAI';

    protected $table = 'po_produk';
    protected $primaryKey = 'no_po_produk';

    protected $fillable = [
        'nama_pelanggan',
        'nama_penerima',
        'tipe_jual',
        'jumlah_po',
        'tgl_po',
        'tgl_jatuh_tempo_po',
        'status_po',
        'alamat_pelanggan',
        'no_ref',
        'nomor_pesanan_ecommerce',
        'sumber_transaksi',
        'catatan',
    ];

    public function suratJalan()
    {
        return $this->belongsTo(SuratJalan::class, 'no_ref', 'no_ref');
    }

    public function logProduksi()
    {
        return $this->hasMany(LogProduksi::class, 'no_po_produk', 'no_po_produk');
    }

    public function detailAlokasi()
    {
        return $this->hasMany(DetailAlokasiPo::class, 'no_po_produk', 'no_po_produk');
    }

    public function logPengiriman()
    {
        return $this->hasMany(LogPengiriman::class, 'no_po_produk', 'no_po_produk');
    }

    public function isInternalStockPo(): bool
    {
        return $this->nama_pelanggan === 'STOK INTERNAL GUDANG';
    }

    public function hasPendingBatch(): bool
    {
        $logs = $this->relationLoaded('logProduksi')
            ? $this->logProduksi
            : $this->logProduksi()->get();

        return $logs->contains(fn ($log) => strtoupper((string) $log->status_approval) !== 'APPROVED');
    }

    public function hasApprovedBatch(): bool
    {
        $logs = $this->relationLoaded('logProduksi')
            ? $this->logProduksi
            : $this->logProduksi()->get();

        return $logs->contains(fn ($log) => strtoupper((string) $log->status_approval) === 'APPROVED');
    }

    /**
     * PO sudah melewati proses penggorengan batch dan Lulus QC (APPROVED),
     * tanpa ada batch yang masih menunggu QC.
     */
    public function hasPassedQc(): bool
    {
        if ($this->isInternalStockPo()) {
            return false;
        }

        return $this->hasApprovedBatch() && !$this->hasPendingBatch();
    }

    public function isAlreadyAllocatedOrShipped(): bool
    {
        if (in_array($this->status_po, [self::STATUS_STOK_DIPOTONG, self::STATUS_DIKIRIM, self::STATUS_SELESAI], true)) {
            return true;
        }

        if ($this->no_ref !== null) {
            return true;
        }

        $shipments = $this->relationLoaded('logPengiriman')
            ? $this->logPengiriman
            : $this->logPengiriman()->get();

        return $shipments->isNotEmpty();
    }

    /**
     * Total jumlah lulus QC (Grade A) per id_produk_jadi untuk PO ini.
     *
     * @return array<int, int>
     */
    public function approvedQtyPerProduct(): array
    {
        $logs = $this->relationLoaded('logProduksi')
            ? $this->logProduksi
            : $this->logProduksi()->with('detailProduksi')->get();

        $approved = [];
        foreach ($logs as $log) {
            if (strtoupper((string) $log->status_approval) === 'APPROVED') {
                $details = $log->relationLoaded('detailProduksi')
                    ? $log->detailProduksi
                    : $log->detailProduksi()->get();

                foreach ($details as $det) {
                    $prodId = (int) $det->id_produk_jadi;
                    $approved[$prodId] = ($approved[$prodId] ?? 0) + (int) $det->jml_produk_jadi;
                }
            }
        }

        return $approved;
    }

    /**
     * Sisa target qty yang masih perlu digoreng per id_produk_jadi (hanya item > 0).
     *
     * @return array<int, int>
     */
    public function remainingProductionQtyPerProduct(): array
    {
        $alokasi = $this->relationLoaded('detailAlokasi')
            ? $this->detailAlokasi
            : $this->detailAlokasi()->get();

        $approved = $this->approvedQtyPerProduct();
        $required = [];
        foreach ($alokasi as $item) {
            $prodId = (int) $item->id_produk_jadi;
            $required[$prodId] = ($required[$prodId] ?? 0) + (int) $item->jml_alokasi;
        }

        $remaining = [];
        foreach ($required as $prodId => $targetQty) {
            $sisa = max(0, $targetQty - (int) ($approved[$prodId] ?? 0));
            if ($sisa > 0) {
                $remaining[$prodId] = $sisa;
            }
        }

        return $remaining;
    }

    /**
     * Menentukan apakah PO ini masih boleh dijadwalkan ke batch penggorengan.
     * Setelah PO memiliki batch aktif, sudah Lulus QC (APPROVED), atau sudah masuk tahap
     * siap kirim / pengiriman (STOK_DIPOTONG / DIKIRIM / SELESAI), PO tidak boleh ke batch lagi.
     */
    public function canScheduleBatch(): bool
    {
        if ($this->isInternalStockPo()) {
            return false;
        }

        if ($this->isAlreadyAllocatedOrShipped()) {
            return false;
        }

        if ($this->hasPendingBatch()) {
            return false;
        }

        // Begitu PO sudah punya batch yang Lulus QC, langsung ke pengiriman & tidak kembali ke batch lagi
        if ($this->hasApprovedBatch()) {
            return false;
        }

        return true;
    }

    /**
     * Menentukan apakah PO sudah siap diterbitkan Surat Jalan & Pengiriman.
     * Berlaku untuk PO berstatus STOK_DIPOTONG maupun PO yang batch-nya sudah Lulus QC (APPROVED).
     */
    public function canIssueSuratJalan(): bool
    {
        if ($this->isInternalStockPo()) {
            return false;
        }

        if (in_array($this->status_po, [self::STATUS_DIKIRIM, self::STATUS_SELESAI], true)) {
            return false;
        }

        if ($this->no_ref !== null) {
            return false;
        }

        $shipments = $this->relationLoaded('logPengiriman')
            ? $this->logPengiriman
            : $this->logPengiriman()->get();

        if ($shipments->isNotEmpty()) {
            return false;
        }

        return $this->status_po === self::STATUS_STOK_DIPOTONG || $this->hasPassedQc();
    }

    /**
     * Memotong stok fisik produk jadi sesuai alokasi PO secara aman (anti-minus)
     * menggunakan row lock. Mengembalikan total pcs yang berhasil dialokasikan.
     */
    public function allocateAvailableStock(): int
    {
        $alokasiList = $this->detailAlokasi()->get();
        $neededByProduct = [];

        foreach ($alokasiList as $alokasi) {
            $qty = (int) $alokasi->jml_alokasi;
            if ($qty > 0) {
                $prodId = (int) $alokasi->id_produk_jadi;
                $neededByProduct[$prodId] = ($neededByProduct[$prodId] ?? 0) + $qty;
            }
        }

        $totalAllocated = 0;
        foreach ($neededByProduct as $prodId => $qtyButuh) {
            $produk = ProdukJadi::where('id_produk_jadi', $prodId)
                ->lockForUpdate()
                ->first();

            if ($produk && (int) $produk->stok > 0) {
                $qtyPotong = min((int) $produk->stok, $qtyButuh);
                if ($qtyPotong > 0) {
                    $produk->decrement('stok', $qtyPotong);
                    $totalAllocated += $qtyPotong;
                }
            }
        }

        return $totalAllocated;
    }
}