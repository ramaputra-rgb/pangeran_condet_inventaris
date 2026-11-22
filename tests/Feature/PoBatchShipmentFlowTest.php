<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DetailAlokasiPo;
use App\Models\DetailProduksi;
use App\Models\LogPengiriman;
use App\Models\LogProduksi;
use App\Models\PoProduk;
use App\Models\ProdukJadi;
use App\Models\SuratJalan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PoBatchShipmentFlowTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        return User::create([
            'name' => 'Owner Uji',
            'username' => 'owner_flow',
            'email' => 'owner_flow@example.com',
            'password' => bcrypt('secret123'),
            'role' => 'owner',
        ]);
    }

    public function test_consistent_one_way_flow_from_po_to_batch_qc_to_shipment_never_returns_to_batch(): void
    {
        $user = $this->makeOwner();

        $produk = ProdukJadi::create([
            'nama_produk' => 'Rengginang Bawang',
            'varian' => 'Original',
            'netto' => '150g',
            'harga_jual' => 18000,
            'stok' => 0,
        ]);

        // 1. Create PO -> status PENDING
        $this->actingAs($user)
            ->post(route('po-produk.store'), [
                'nama_pelanggan' => 'Toko Maju Condet',
                'nama_penerima' => 'Pak Hendra',
                'tipe_jual' => 'Konsinyasi',
                'tgl_po' => now()->toDateString(),
                'tgl_jatuh_tempo_po' => now()->addDays(3)->toDateString(),
                'alamat_pelanggan' => 'Jl. Raya Condet No. 10',
                'produk_ids' => [$produk->id_produk_jadi],
                'produk_qty' => [100],
            ])
            ->assertRedirect(route('po-produk.index'));

        $po = PoProduk::firstOrFail();
        $this->assertSame(PoProduk::STATUS_PENDING, $po->status_po);
        $this->assertTrue($po->canScheduleBatch());
        $this->assertFalse($po->canIssueSuratJalan());

        // Cannot skip directly to Surat Jalan while PENDING
        $this->actingAs($user)
            ->from(route('shipments.index'))
            ->post(route('shipments.surat-jalan.store'), [
                'no_po_produk' => $po->no_po_produk,
                'nama_penerima' => 'Pak Hendra',
                'nama_kurir' => 'Kurir Toko',
                'tgl_terbit' => now()->toDateString(),
            ])
            ->assertSessionHasErrors('no_po_produk');
        $this->assertSame(0, SuratJalan::count());

        // 2. Navigate PO -> Buat Batch (does not prematurely mutate PENDING before batch saved)
        $this->actingAs($user)
            ->get(route('po-produk.buat-batch', $po->no_po_produk))
            ->assertRedirect(route('log-produksi.index', ['no_po' => $po->no_po_produk]));
        $this->assertSame(PoProduk::STATUS_PENDING, $po->fresh()->status_po);

        // 3. Schedule Frying Batch -> PO transitions to PROSES
        $this->actingAs($user)
            ->post(route('log-produksi.store'), [
                'mode_produksi' => 'po',
                'no_po_produk' => $po->no_po_produk,
                'tgl_produksi' => now()->toDateString(),
                'produk_ids' => [$produk->id_produk_jadi],
                'produk_qty' => [100],
                'ket' => 'Goreng batch pertama',
            ])
            ->assertRedirect(route('log-produksi.index'));

        $po->refresh();
        $batch = LogProduksi::with('detailProduksi')->firstOrFail();
        $detail = $batch->detailProduksi->firstOrFail();

        $this->assertSame(PoProduk::STATUS_PROSES, $po->status_po);
        $this->assertFalse($po->canScheduleBatch());

        // While batch is PENDING: duplicate batch for same PO MUST be rejected
        $this->actingAs($user)
            ->from(route('log-produksi.index'))
            ->post(route('log-produksi.store'), [
                'mode_produksi' => 'po',
                'no_po_produk' => $po->no_po_produk,
                'tgl_produksi' => now()->toDateString(),
                'produk_ids' => [$produk->id_produk_jadi],
                'produk_qty' => [100],
            ])
            ->assertSessionHasErrors('no_po_produk');
        $this->assertSame(1, LogProduksi::count());

        // Visiting buat-batch while batch PENDING redirects to log-produksi WITHOUT no_po
        $this->actingAs($user)
            ->get(route('po-produk.buat-batch', $po->no_po_produk))
            ->assertRedirect(route('log-produksi.index'));

        // Cannot issue Surat Jalan while PROSES
        $this->actingAs($user)
            ->from(route('shipments.index'))
            ->post(route('shipments.surat-jalan.store'), [
                'no_po_produk' => $po->no_po_produk,
                'nama_penerima' => 'Pak Hendra',
                'nama_kurir' => 'Kurir Toko',
                'tgl_terbit' => now()->toDateString(),
            ])
            ->assertSessionHasErrors('no_po_produk');

        // 4. Complete QC -> Grade A 110 pcs (10 surplus), Grade B 5 pcs
        // Must auto-allocate 100 pcs to PO, leave 10 surplus in stock, set STOK_DIPOTONG,
        // and redirect directly to Pengiriman & Surat Jalan!
        $this->actingAs($user)
            ->post(route('log-produksi.complete-qc', $batch->no_batch), [
                'grade_a_qty' => [$detail->id => 110],
                'jml_grade_B' => 5,
                'ket' => 'Renyahtest lulus QC',
            ])
            ->assertRedirect(route('shipments.index', ['no_po' => $po->no_po_produk]));

        $po->refresh();
        $produk->refresh();
        $batch->refresh();

        $this->assertSame('APPROVED', $batch->status_approval);
        $this->assertSame(110, (int) $batch->jml_grade_A);
        $this->assertSame(5, (int) $batch->jml_grade_B);
        $this->assertSame(10, (int) $produk->stok);
        $this->assertSame(0, (int) $produk->stok_terkunci_po);
        $this->assertSame(PoProduk::STATUS_STOK_DIPOTONG, $po->status_po);
        $this->assertFalse($po->canScheduleBatch());
        $this->assertTrue($po->canIssueSuratJalan());

        // 5. Verify PO can NEVER go back to batch after QC completion!
        // 5a. POST /log-produksi/store rejected
        $this->actingAs($user)
            ->from(route('log-produksi.index'))
            ->post(route('log-produksi.store'), [
                'mode_produksi' => 'po',
                'no_po_produk' => $po->no_po_produk,
                'tgl_produksi' => now()->toDateString(),
                'produk_ids' => [$produk->id_produk_jadi],
                'produk_qty' => [100],
            ])
            ->assertSessionHasErrors('no_po_produk');
        $this->assertSame(1, LogProduksi::count());

        // 5b. GET /po-produk/buat-batch/{id} forwards to shipments (not batch!)
        $this->actingAs($user)
            ->get(route('po-produk.buat-batch', $po->no_po_produk))
            ->assertRedirect(route('shipments.index', ['no_po' => $po->no_po_produk]));

        // 5c. GET /log-produksi?no_po={id} forwards to shipments (not batch!)
        $this->actingAs($user)
            ->get(route('log-produksi.index', ['no_po' => $po->no_po_produk]))
            ->assertRedirect(route('shipments.index', ['no_po' => $po->no_po_produk]));

        // 5d. /log-produksi dropdown does NOT contain this PO
        $logResponse = $this->actingAs($user)->get(route('log-produksi.index'));
        $logResponse->assertStatus(200);
        $this->assertCount(0, $logResponse->viewData('poList'));

        // 6. On /shipments, PO IS listed in poActive and pre-selected
        $shipmentsResponse = $this->actingAs($user)
            ->get(route('shipments.index', ['no_po' => $po->no_po_produk]));
        $shipmentsResponse->assertStatus(200);
        $this->assertCount(1, $shipmentsResponse->viewData('poActive'));
        $this->assertSame((string) $po->no_po_produk, (string) $shipmentsResponse->viewData('selectedPoNo'));

        // 7. Issue Surat Jalan -> PO transitions to DIKIRIM & LogPengiriman created
        $this->actingAs($user)
            ->post(route('shipments.surat-jalan.store'), [
                'no_po_produk' => $po->no_po_produk,
                'nama_penerima' => 'Pak Hendra',
                'nama_kurir' => 'Kurir Toko Condet',
                'tgl_terbit' => now()->toDateString(),
                'ket' => 'Kirim pagi',
            ])
            ->assertRedirect(route('shipments.index'));

        $po->refresh();
        $this->assertSame(PoProduk::STATUS_DIKIRIM, $po->status_po);
        $this->assertNotNull($po->no_ref);
        $this->assertFalse($po->canScheduleBatch());
        $this->assertFalse($po->canIssueSuratJalan());

        // Duplicate Surat Jalan for the same PO MUST be rejected
        $this->actingAs($user)
            ->from(route('shipments.index'))
            ->post(route('shipments.surat-jalan.store'), [
                'no_po_produk' => $po->no_po_produk,
                'nama_penerima' => 'Pak Hendra',
                'nama_kurir' => 'Kurir Lain',
                'tgl_terbit' => now()->toDateString(),
            ])
            ->assertSessionHasErrors('no_po_produk');
        $this->assertSame(1, SuratJalan::count());

        // 8. Complete Shipment -> PO transitions to SELESAI
        $shipment = LogPengiriman::firstOrFail();
        $this->actingAs($user)
            ->post(route('shipments.update-status', $shipment->id_log_pengiriman), [
                'status_pengiriman' => 'SELESAI',
                'bukti_teks' => 'Diterima langsung oleh Pak Hendra',
            ])
            ->assertRedirect(route('shipments.index'));

        $po->refresh();
        $shipment->refresh();
        $this->assertSame('SELESAI', $shipment->status_pengiriman);
        $this->assertSame(PoProduk::STATUS_SELESAI, $po->status_po);

        // Cannot regress completed shipment back to DIPROSES
        $this->actingAs($user)
            ->post(route('shipments.update-status', $shipment->id_log_pengiriman), [
                'status_pengiriman' => 'DIPROSES',
            ])
            ->assertRedirect(route('shipments.index'));
        $this->assertSame('SELESAI', $shipment->fresh()->status_pengiriman);
    }

    public function test_shipments_page_only_lists_stok_dipotong_pos_without_surat_jalan(): void
    {
        $user = $this->makeOwner();

        $sj = SuratJalan::create([
            'tgl_terbit' => now()->toDateString(),
            'nama_penerima' => 'Penerima Sudah Kirim',
            'nama_kurir' => 'Kurir A',
        ]);

        PoProduk::create([
            'nama_pelanggan' => 'PO Pending',
            'nama_penerima' => 'Pending',
            'tipe_jual' => 'Reseller',
            'jumlah_po' => 50,
            'tgl_po' => now()->toDateString(),
            'tgl_jatuh_tempo_po' => now()->addDays(2)->toDateString(),
            'status_po' => PoProduk::STATUS_PENDING,
            'alamat_pelanggan' => 'Condet',
        ]);

        PoProduk::create([
            'nama_pelanggan' => 'PO Proses',
            'nama_penerima' => 'Proses',
            'tipe_jual' => 'Reseller',
            'jumlah_po' => 50,
            'tgl_po' => now()->toDateString(),
            'tgl_jatuh_tempo_po' => now()->addDays(2)->toDateString(),
            'status_po' => PoProduk::STATUS_PROSES,
            'alamat_pelanggan' => 'Condet',
        ]);

        $poReady = PoProduk::create([
            'nama_pelanggan' => 'PO Siap Kirim',
            'nama_penerima' => 'Ibu Ani',
            'tipe_jual' => 'Konsinyasi',
            'jumlah_po' => 75,
            'tgl_po' => now()->toDateString(),
            'tgl_jatuh_tempo_po' => now()->addDays(2)->toDateString(),
            'status_po' => PoProduk::STATUS_STOK_DIPOTONG,
            'alamat_pelanggan' => 'Condet',
        ]);

        PoProduk::create([
            'nama_pelanggan' => 'PO Sudah Dikirim',
            'nama_penerima' => 'Sudah Kirim',
            'tipe_jual' => 'Reseller',
            'jumlah_po' => 40,
            'tgl_po' => now()->toDateString(),
            'tgl_jatuh_tempo_po' => now()->addDays(2)->toDateString(),
            'status_po' => PoProduk::STATUS_DIKIRIM,
            'no_ref' => $sj->no_ref,
            'alamat_pelanggan' => 'Condet',
        ]);

        PoProduk::create([
            'nama_pelanggan' => 'STOK INTERNAL GUDANG',
            'nama_penerima' => 'Gudang',
            'tipe_jual' => 'Stok Opname',
            'jumlah_po' => 0,
            'tgl_po' => now()->toDateString(),
            'tgl_jatuh_tempo_po' => now()->addYear()->toDateString(),
            'status_po' => PoProduk::STATUS_STOK_DIPOTONG,
            'alamat_pelanggan' => 'Dapur',
        ]);

        $response = $this->actingAs($user)->get(route('shipments.index'));
        $response->assertStatus(200);

        $readyList = $response->viewData('poActive');
        $this->assertCount(1, $readyList);
        $this->assertSame($poReady->no_po_produk, $readyList->first()->no_po_produk);
    }

    public function test_potong_stok_ready_redirects_to_shipments_and_blocks_batch_loopback(): void
    {
        $user = $this->makeOwner();

        $produk = ProdukJadi::create([
            'nama_produk' => 'Rengginang Terasi',
            'varian' => 'Gurih',
            'netto' => '150g',
            'harga_jual' => 20000,
            'stok' => 150,
        ]);

        $po = PoProduk::create([
            'nama_pelanggan' => 'Warung Sejahtera',
            'nama_penerima' => 'Pak Joko',
            'tipe_jual' => 'Jual Putus',
            'jumlah_po' => 60,
            'tgl_po' => now()->toDateString(),
            'tgl_jatuh_tempo_po' => now()->addDays(2)->toDateString(),
            'status_po' => PoProduk::STATUS_PENDING,
            'alamat_pelanggan' => 'Pasar Minggu',
        ]);

        DetailAlokasiPo::create([
            'id_produk_jadi' => $produk->id_produk_jadi,
            'no_po_produk' => $po->no_po_produk,
            'jml_alokasi' => 60,
        ]);

        $this->actingAs($user)
            ->post(route('po-produk.potong-stok', $po->no_po_produk))
            ->assertRedirect(route('shipments.index', ['no_po' => $po->no_po_produk]));

        $po->refresh();
        $produk->refresh();

        $this->assertSame(PoProduk::STATUS_STOK_DIPOTONG, $po->status_po);
        $this->assertSame(90, (int) $produk->stok);
        $this->assertFalse($po->canScheduleBatch());
        $this->assertTrue($po->canIssueSuratJalan());

        // Cannot go back to batch after potong stok
        $this->actingAs($user)
            ->from(route('log-produksi.index'))
            ->post(route('log-produksi.store'), [
                'mode_produksi' => 'po',
                'no_po_produk' => $po->no_po_produk,
                'tgl_produksi' => now()->toDateString(),
                'produk_ids' => [$produk->id_produk_jadi],
                'produk_qty' => [60],
            ])
            ->assertSessionHasErrors('no_po_produk');
    }

    public function test_qc_passed_with_grade_b_still_goes_directly_to_shipment_without_returning_to_batch(): void
    {
        $user = $this->makeOwner();

        $bawang = ProdukJadi::create([
            'nama_produk' => 'Rengginang Bawang 360g',
            'varian' => 'Bawang 360g',
            'netto' => '360g',
            'harga_jual' => 25000,
            'stok' => 0,
        ]);

        $cumi = ProdukJadi::create([
            'nama_produk' => 'Rengginang Cumi 100g',
            'varian' => 'Cumi 100g',
            'netto' => '100g',
            'harga_jual' => 15000,
            'stok' => 0,
        ]);

        $po = PoProduk::create([
            'nama_pelanggan' => 'Muhamadihsan',
            'nama_penerima' => 'Muhamadihsan',
            'tipe_jual' => 'Konsinyasi',
            'jumlah_po' => 20,
            'tgl_po' => now()->toDateString(),
            'tgl_jatuh_tempo_po' => now()->addDays(2)->toDateString(),
            'status_po' => PoProduk::STATUS_PROSES,
            'alamat_pelanggan' => 'Condet',
        ]);

        DetailAlokasiPo::create([
            'id_produk_jadi' => $bawang->id_produk_jadi,
            'no_po_produk' => $po->no_po_produk,
            'jml_alokasi' => 10,
        ]);
        DetailAlokasiPo::create([
            'id_produk_jadi' => $cumi->id_produk_jadi,
            'no_po_produk' => $po->no_po_produk,
            'jml_alokasi' => 10,
        ]);

        $batch = LogProduksi::create([
            'no_po_produk' => $po->no_po_produk,
            'tgl_produksi' => now()->toDateString(),
            'jml_grade_A' => 0,
            'jml_grade_B' => 0,
            'status_approval' => 'PENDING',
        ]);

        $detBawang = DetailProduksi::create([
            'no_batch' => $batch->no_batch,
            'id_produk_jadi' => $bawang->id_produk_jadi,
            'jml_produk_jadi' => 10,
        ]);
        $detCumi = DetailProduksi::create([
            'no_batch' => $batch->no_batch,
            'id_produk_jadi' => $cumi->id_produk_jadi,
            'jml_produk_jadi' => 10,
        ]);

        // QC finishes with 19 Grade A (10 Bawang, 9 Cumi) + 1 Grade B remahan
        $this->actingAs($user)
            ->post(route('log-produksi.complete-qc', $batch->no_batch), [
                'grade_a_qty' => [
                    $detBawang->id => 10,
                    $detCumi->id => 9,
                ],
                'jml_grade_B' => 1,
            ])
            ->assertRedirect(route('shipments.index', ['no_po' => $po->no_po_produk]));

        $po->refresh();
        $this->assertSame(PoProduk::STATUS_STOK_DIPOTONG, $po->status_po);
        $this->assertSame(0, (int) $bawang->fresh()->stok);
        $this->assertSame(0, (int) $cumi->fresh()->stok);
        $this->assertFalse($po->canScheduleBatch());
        $this->assertTrue($po->canIssueSuratJalan());
    }

    public function test_existing_legacy_po_with_approved_qc_batch_can_ship_directly_and_deducts_stock_safely(): void
    {
        $user = $this->makeOwner();

        $bawang = ProdukJadi::create([
            'nama_produk' => 'Rengginang Bawang 360g',
            'varian' => 'Bawang 360g',
            'netto' => '360g',
            'harga_jual' => 25000,
            'stok' => 10,
        ]);

        $cumi = ProdukJadi::create([
            'nama_produk' => 'Rengginang Cumi 100g',
            'varian' => 'Cumi 100g',
            'netto' => '100g',
            'harga_jual' => 15000,
            'stok' => 9,
        ]);

        // Simulates existing DB record where batch is already APPROVED while PO status is still PROSES
        $po = PoProduk::create([
            'nama_pelanggan' => 'Muhamadihsan Legacy',
            'nama_penerima' => 'Muhamadihsan',
            'tipe_jual' => 'Konsinyasi',
            'jumlah_po' => 20,
            'tgl_po' => now()->toDateString(),
            'tgl_jatuh_tempo_po' => now()->addDays(2)->toDateString(),
            'status_po' => PoProduk::STATUS_PROSES,
            'alamat_pelanggan' => 'Condet',
        ]);

        DetailAlokasiPo::create([
            'id_produk_jadi' => $bawang->id_produk_jadi,
            'no_po_produk' => $po->no_po_produk,
            'jml_alokasi' => 10,
        ]);
        DetailAlokasiPo::create([
            'id_produk_jadi' => $cumi->id_produk_jadi,
            'no_po_produk' => $po->no_po_produk,
            'jml_alokasi' => 10,
        ]);

        $batch = LogProduksi::create([
            'no_po_produk' => $po->no_po_produk,
            'tgl_produksi' => now()->toDateString(),
            'jml_grade_A' => 19,
            'jml_grade_B' => 1,
            'status_approval' => 'APPROVED',
        ]);

        DetailProduksi::create([
            'no_batch' => $batch->no_batch,
            'id_produk_jadi' => $bawang->id_produk_jadi,
            'jml_produk_jadi' => 10,
        ]);
        DetailProduksi::create([
            'no_batch' => $batch->no_batch,
            'id_produk_jadi' => $cumi->id_produk_jadi,
            'jml_produk_jadi' => 9,
        ]);

        // Appears immediately on /shipments, NOT in /log-produksi batch dropdown
        $shipmentsPage = $this->actingAs($user)->get(route('shipments.index'));
        $shipmentsPage->assertStatus(200);
        $this->assertCount(1, $shipmentsPage->viewData('poActive'));

        $logPage = $this->actingAs($user)->get(route('log-produksi.index'));
        $logPage->assertStatus(200)->assertSee('Kirim / SJ');
        $this->assertCount(0, $logPage->viewData('poList'));

        // Can issue Surat Jalan directly -> stock deducted safely without going negative, PO becomes DIKIRIM
        $this->actingAs($user)
            ->post(route('shipments.surat-jalan.store'), [
                'no_po_produk' => $po->no_po_produk,
                'nama_penerima' => 'Muhamadihsan',
                'nama_kurir' => 'Kurir Toko',
                'tgl_terbit' => now()->toDateString(),
            ])
            ->assertRedirect(route('shipments.index'));

        $po->refresh();
        $this->assertSame(PoProduk::STATUS_DIKIRIM, $po->status_po);
        $this->assertNotNull($po->no_ref);
        $this->assertSame(0, (int) $bawang->fresh()->stok);
        $this->assertSame(0, (int) $cumi->fresh()->stok);
    }
}
