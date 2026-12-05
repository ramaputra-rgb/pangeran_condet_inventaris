<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_pengiriman', function (Blueprint $table) {
            if (!Schema::hasColumn('log_pengiriman', 'no_resi')) {
                $table->string('no_resi', 100)->nullable()->index()->after('no_po_produk');
            }
            if (!Schema::hasColumn('log_pengiriman', 'catatan_pengiriman')) {
                $table->text('catatan_pengiriman')->nullable()->after('bukti_serah_terima');
            }
            if (!Schema::hasColumn('log_pengiriman', 'dikirim_pada')) {
                $table->dateTime('dikirim_pada')->nullable()->after('status_pengiriman');
            }
            if (!Schema::hasColumn('log_pengiriman', 'selesai_pada')) {
                $table->dateTime('selesai_pada')->nullable()->after('dikirim_pada');
            }
            if (!Schema::hasColumn('log_pengiriman', 'ecommerce_sync_status')) {
                $table->string('ecommerce_sync_status', 30)->nullable()->after('selesai_pada');
            }
            if (!Schema::hasColumn('log_pengiriman', 'ecommerce_synced_at')) {
                $table->timestamp('ecommerce_synced_at')->nullable()->after('ecommerce_sync_status');
            }
            if (!Schema::hasColumn('log_pengiriman', 'ecommerce_sync_error')) {
                $table->text('ecommerce_sync_error')->nullable()->after('ecommerce_synced_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('log_pengiriman', function (Blueprint $table) {
            $columns = [
                'no_resi',
                'catatan_pengiriman',
                'dikirim_pada',
                'selesai_pada',
                'ecommerce_sync_status',
                'ecommerce_synced_at',
                'ecommerce_sync_error',
            ];

            $existing = array_filter($columns, fn (string $col) => Schema::hasColumn('log_pengiriman', $col));
            if (!empty($existing)) {
                $table->dropColumn($existing);
            }
        });
    }
};
