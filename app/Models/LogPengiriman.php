<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LogPengiriman extends Model
{
    use HasFactory;

    protected $table = 'log_pengiriman';
    protected $primaryKey = 'id_log_pengiriman';

    protected $fillable = [
        'Tanggal',
        'no_po_produk',
        'no_resi',
        'bukti_serah_terima',
        'catatan_pengiriman',
        'status_pengiriman',
        'dikirim_pada',
        'selesai_pada',
        'ecommerce_sync_status',
        'ecommerce_synced_at',
        'ecommerce_sync_error',
    ];

    protected $casts = [
        'dikirim_pada'        => 'datetime',
        'selesai_pada'        => 'datetime',
        'ecommerce_synced_at' => 'datetime',
    ];

    public function poProduk()
    {
        return $this->belongsTo(PoProduk::class, 'no_po_produk', 'no_po_produk');
    }

    public function isBuktiFile(): bool
    {
        if (empty($this->bukti_serah_terima)) {
            return false;
        }

        $val = str_replace('\\', '/', trim((string) $this->bukti_serah_terima));

        return str_contains($val, 'uploads/')
            || str_contains($val, 'bukti_kirim/')
            || (bool) preg_match('/\.(jpe?g|png|webp|gif)$/i', $val);
    }

    public function getBuktiFilePath(): ?string
    {
        if (!$this->isBuktiFile()) {
            return null;
        }

        $clean = ltrim(str_replace('\\', '/', trim((string) $this->bukti_serah_terima)), '/');
        if ($clean === '' || str_contains($clean, '..')) {
            return null;
        }

        $candidates = [
            public_path($clean),
            storage_path('app/public/' . $clean),
            storage_path('app/' . $clean),
        ];

        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    public function getBuktiUrlAttribute(): ?string
    {
        if (!$this->isBuktiFile()) {
            return null;
        }

        $clean = ltrim(str_replace('\\', '/', trim((string) $this->bukti_serah_terima)), '/');

        return str_starts_with($clean, 'uploads/')
            ? asset($clean)
            : asset('storage/' . $clean);
    }
}