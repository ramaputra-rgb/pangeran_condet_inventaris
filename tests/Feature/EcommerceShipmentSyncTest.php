<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DetailAlokasiPo;
use App\Models\LogPengiriman;
use App\Models\PoProduk;
use App\Models\ProdukJadi;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EcommerceShipmentSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ecommerce.base_url' => 'http://ecommerce.test']);
        config(['services.ecommerce.api_key' => 'shared-secret-key-2026']);
        config(['services.inventaris.api_key' => 'shared-secret-key-2026']);
    }

    private function makeOwner(): User
    {
        return User::create([
            'name'     => 'Owner Sync',
            'username' => 'owner_sync',
            'email'    => 'owner_sync@example.com',
            'password' => bcrypt('secret123'),
            'role'     => 'owner',
        ]);
    }

    private function makeReadyEcommercePo(string $orderNo): PoProduk
    {
        $produk = ProdukJadi::create([
            'nama_produk' => 'Rengginang Ikan Original',
            'varian'      => 'Original',
            'netto'       => '200g',
            'harga_jual'  => 25000,
            'stok'        => 50,
        ]);

        $po = PoProduk::create([
            'nama_pelanggan'          => 'Budi Santoso',
            'nama_penerima'           => 'Budi Santoso',
            'tipe_jual'               => 'E-Commerce Online',
            'jumlah_po'               => 5,
            'tgl_po'                  => now()->toDateString(),
            'tgl_jatuh_tempo_po'      => now()->addDays(2)->toDateString(),
            'status_po'               => PoProduk::STATUS_STOK_DIPOTONG,
            'alamat_pelanggan'        => 'Jl. Condet No. 5, Jakarta Timur',
            'nomor_pesanan_ecommerce' => $orderNo,
            'sumber_transaksi'        => 'ONLINE_ECOMMERCE',
        ]);

        DetailAlokasiPo::create([
            'id_produk_jadi' => $produk->id_produk_jadi,
            'no_po_produk'   => $po->no_po_produk,
            'jml_alokasi'    => 5,
        ]);

        return $po;
    }

    public function test_issuing_surat_jalan_with_resi_and_photo_auto_pushes_dikirim_to_ecommerce(): void
    {
        Http::fake([
            'http://ecommerce.test/api/v1/inventaris/shipment-update' => Http::response([
                'status'  => 'success',
                'message' => 'Updated',
            ], 200),
        ]);

        $user = $this->makeOwner();
        $po = $this->makeReadyEcommercePo('ORD-20261205-TEST0001');
        $photo = UploadedFile::fake()->image('resi_sj.jpg', 200, 200);

        $this->actingAs($user)
            ->post(route('shipments.surat-jalan.store'), [
                'no_po_produk'       => $po->no_po_produk,
                'nama_penerima'      => 'Budi Santoso',
                'nama_kurir'         => 'J&T Express',
                'no_resi'            => 'JP9988776655',
                'tgl_terbit'         => now()->toDateString(),
                'ket'                => 'Packing bubble wrap tebal',
                'bukti_serah_terima' => $photo,
            ])
            ->assertRedirect(route('shipments.index'));

        $log = LogPengiriman::firstOrFail();
        $this->assertSame('DIKIRIM', $log->status_pengiriman);
        $this->assertSame('JP9988776655', $log->no_resi);
        $this->assertSame('synced', $log->ecommerce_sync_status);
        $this->assertNotNull($log->ecommerce_synced_at);
        $this->assertNotNull($log->dikirim_pada);

        Http::assertSent(function (HttpClientRequest $request) {
            return $request->url() === 'http://ecommerce.test/api/v1/inventaris/shipment-update'
                && $request->header('X-Api-Key')[0] === 'shared-secret-key-2026'
                && str_contains($request->body(), 'ORD-20261205-TEST0001')
                && str_contains($request->body(), 'JP9988776655')
                && str_contains($request->body(), 'DIKIRIM')
                && str_contains($request->body(), 'bukti_pengiriman');
        });

        // Bersihkan file upload uji
        $savedPath = $log->getBuktiFilePath();
        if ($savedPath && is_file($savedPath)) {
            @unlink($savedPath);
        }
    }

    public function test_updating_shipment_status_pushes_dikirim_then_selesai_and_supports_retry_on_failure(): void
    {
        Http::fake([
            'http://ecommerce.test/api/v1/inventaris/shipment-update' => Http::sequence()
                ->push(['status' => 'error', 'message' => 'Server E-Commerce sedang maintenance'], 503)
                ->push(['status' => 'success', 'message' => 'Synced DIKIRIM'], 200)
                ->push(['status' => 'success', 'message' => 'Synced SELESAI'], 200),
        ]);

        $user = $this->makeOwner();
        $po = $this->makeReadyEcommercePo('ORD-20261205-TEST0002');

        // 1. Terbit SJ tanpa resi -> masih DIPROSES, belum kirim ke E-Commerce
        $this->actingAs($user)
            ->post(route('shipments.surat-jalan.store'), [
                'no_po_produk'  => $po->no_po_produk,
                'nama_penerima' => 'Budi Santoso',
                'nama_kurir'    => 'SiCepat',
                'tgl_terbit'    => now()->toDateString(),
            ])
            ->assertRedirect(route('shipments.index'));

        $log = LogPengiriman::firstOrFail();
        $this->assertSame('DIPROSES', $log->status_pengiriman);
        Http::assertNothingSent();

        // 2. Update ke DIKIRIM dengan no_resi -> percobaan pertama gagal 503, data lokal tetap tersimpan
        $this->actingAs($user)
            ->post(route('shipments.update-status', $log->id_log_pengiriman), [
                'status_pengiriman' => 'DIKIRIM',
                'no_resi'           => 'SC123456789',
                'bukti_teks'        => 'Picked up by SiCepat',
            ])
            ->assertRedirect(route('shipments.index'));

        $log->refresh();
        $this->assertSame('DIKIRIM', $log->status_pengiriman);
        $this->assertSame('SC123456789', $log->no_resi);
        $this->assertSame('failed', $log->ecommerce_sync_status);

        // 3. Retry manual Sync E-Commerce -> berhasil (200)
        $this->actingAs($user)
            ->post(route('shipments.sync-ecommerce', $log->id_log_pengiriman))
            ->assertRedirect(route('shipments.index'));

        $log->refresh();
        $this->assertSame('synced', $log->ecommerce_sync_status);

        // 4. Update ke SELESAI -> auto push status SELESAI ke E-Commerce
        $this->actingAs($user)
            ->post(route('shipments.update-status', $log->id_log_pengiriman), [
                'status_pengiriman' => 'SELESAI',
                'bukti_teks'        => 'Diterima Budi Santoso',
            ])
            ->assertRedirect(route('shipments.index'));

        $log->refresh();
        $this->assertSame('SELESAI', $log->status_pengiriman);
        $this->assertNotNull($log->selesai_pada);
        $this->assertSame('synced', $log->ecommerce_sync_status);
        Http::assertSentCount(3);
    }

    public function test_po_check_api_exposes_shipment_details_and_base64_proof(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success'], 200)]);

        $user = $this->makeOwner();
        $po = $this->makeReadyEcommercePo('ORD-20261205-CHECK01');
        $photo = UploadedFile::fake()->image('proof_check.png', 100, 100);

        $this->actingAs($user)
            ->post(route('shipments.surat-jalan.store'), [
                'no_po_produk'       => $po->no_po_produk,
                'nama_penerima'      => 'Budi Santoso',
                'nama_kurir'         => 'Paxel',
                'no_resi'            => 'PXL-889900',
                'tgl_terbit'         => now()->toDateString(),
                'bukti_serah_terima' => $photo,
            ]);

        $res = $this->withHeaders(['X-Api-Key' => 'shared-secret-key-2026'])
            ->getJson('/api/v1/po/check/ORD-20261205-CHECK01?include_proof=1');

        $res->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.shipment.status_pengiriman', 'DIKIRIM')
            ->assertJsonPath('data.shipment.no_resi', 'PXL-889900')
            ->assertJsonPath('data.shipment.nama_kurir', 'Paxel')
            ->assertJsonPath('data.shipment.has_bukti_foto', true);

        $this->assertNotEmpty($res->json('data.shipment.bukti_base64'));

        $log = LogPengiriman::firstOrFail();
        $savedPath = $log->getBuktiFilePath();
        if ($savedPath && is_file($savedPath)) {
            @unlink($savedPath);
        }
    }

    public function test_non_json_200_response_from_wrong_url_is_marked_failed_not_synced(): void
    {
        Http::fake([
            'http://ecommerce.test/api/v1/inventaris/shipment-update' => Http::response('<html><body>Login Page</body></html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $user = $this->makeOwner();
        $po = $this->makeReadyEcommercePo('ORD-20261205-HTML200');

        $this->actingAs($user)
            ->post(route('shipments.surat-jalan.store'), [
                'no_po_produk'  => $po->no_po_produk,
                'nama_penerima' => 'Budi Santoso',
                'nama_kurir'    => 'JNE',
                'no_resi'       => 'JNE-HTML-01',
                'tgl_terbit'    => now()->toDateString(),
            ])
            ->assertRedirect(route('shipments.index'));

        $log = LogPengiriman::firstOrFail();
        $this->assertSame('failed', $log->ecommerce_sync_status);
        $this->assertStringContainsString('bukan JSON valid', (string) $log->ecommerce_sync_error);
    }
}
