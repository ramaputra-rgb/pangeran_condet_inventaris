<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PoProduk;
use App\Models\ProdukJadi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EcommerceOrderAdminNotifTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.inventaris.api_key' => 'shared-secret-key-2026',
            'services.fonnte.enabled'     => true,
            'services.fonnte.token'       => 'fonnte-test-token',
            'services.fonnte.targets'     => '0812-3456-7890, 081298765432',
            'services.fonnte.url'         => 'https://api.fonnte.com/send',
            'services.telegram.enabled'   => false,
            'services.telegram.bot_token' => '123456:tg-test-token',
            'services.telegram.chat_ids'  => '111111111, -1002222222222',
            'services.telegram.mode'      => 'fallback',
            'services.telegram.api_url'   => 'https://api.telegram.org',
        ]);

        ProdukJadi::create([
            'nama_produk' => 'Rengginang Ikan',
            'varian'      => 'Original',
            'netto'       => '200g',
            'harga_jual'  => 25000,
            'stok'        => 50,
        ]);
    }

    private function orderPayload(string $orderNo): array
    {
        return [
            'nomor_pesanan'    => $orderNo,
            'nama_pelanggan'   => 'Budi Santoso',
            'alamat_pelanggan' => 'Jl. Condet No. 5, Jakarta Timur',
            'items'            => [
                ['nama_produk' => 'Rengginang Ikan', 'qty' => 3],
            ],
        ];
    }

    public function test_new_ecommerce_order_sends_whatsapp_to_admins(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);

        $this->withHeader('X-Api-Key', 'shared-secret-key-2026')
            ->postJson('/api/v1/po/sync-order', $this->orderPayload('ORD-WA-001'))
            ->assertStatus(201);

        Http::assertSentCount(1);
        Http::assertSent(function (HttpClientRequest $request) {
            return $request->url() === 'https://api.fonnte.com/send'
                && $request->hasHeader('Authorization', 'fonnte-test-token')
                && $request['target'] === '081234567890,081298765432'
                && str_contains($request['message'], 'ORD-WA-001')
                && str_contains($request['message'], 'Budi Santoso')
                && str_contains($request['message'], 'Rengginang Ikan Original — 3 pcs');
        });
    }

    public function test_duplicate_order_does_not_send_whatsapp_again(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true], 200)]);

        PoProduk::create([
            'nama_pelanggan'          => 'Budi Santoso',
            'nama_penerima'           => 'Budi Santoso',
            'tipe_jual'               => 'E-Commerce Online',
            'jumlah_po'               => 3,
            'tgl_po'                  => now()->toDateString(),
            'tgl_jatuh_tempo_po'      => now()->addDays(3)->toDateString(),
            'status_po'               => 'PENDING',
            'alamat_pelanggan'        => 'Jl. Condet No. 5, Jakarta Timur',
            'nomor_pesanan_ecommerce' => 'ORD-WA-002',
        ]);

        $this->withHeader('X-Api-Key', 'shared-secret-key-2026')
            ->postJson('/api/v1/po/sync-order', $this->orderPayload('ORD-WA-002'))
            ->assertStatus(200)
            ->assertJsonPath('status', 'already_exists');

        Http::assertNothingSent();
    }

    public function test_order_still_saved_when_whatsapp_fails(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => false, 'reason' => 'invalid token'], 200)]);

        $this->withHeader('X-Api-Key', 'shared-secret-key-2026')
            ->postJson('/api/v1/po/sync-order', $this->orderPayload('ORD-WA-003'))
            ->assertStatus(201);

        $this->assertDatabaseHas('po_produk', ['nomor_pesanan_ecommerce' => 'ORD-WA-003']);
    }

    public function test_no_whatsapp_sent_when_disabled(): void
    {
        config(['services.fonnte.enabled' => false]);
        Http::fake();

        $this->withHeader('X-Api-Key', 'shared-secret-key-2026')
            ->postJson('/api/v1/po/sync-order', $this->orderPayload('ORD-WA-004'))
            ->assertStatus(201);

        Http::assertNothingSent();
    }

    private function postOrder(string $orderNo): void
    {
        $this->withHeader('X-Api-Key', 'shared-secret-key-2026')
            ->postJson('/api/v1/po/sync-order', $this->orderPayload($orderNo))
            ->assertStatus(201);
    }

    private function isTelegram(HttpClientRequest $request): bool
    {
        return str_starts_with($request->url(), 'https://api.telegram.org/bot123456:tg-test-token/sendMessage');
    }

    public function test_telegram_not_sent_when_whatsapp_succeeds_in_fallback_mode(): void
    {
        config(['services.telegram.enabled' => true]);
        Http::fake([
            'api.fonnte.com/*'   => Http::response(['status' => true], 200),
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $this->postOrder('ORD-TG-001');

        Http::assertSentCount(1);
        Http::assertNotSent(fn (HttpClientRequest $r) => $this->isTelegram($r));
    }

    public function test_telegram_used_as_backup_when_whatsapp_quota_runs_out(): void
    {
        config(['services.telegram.enabled' => true]);
        Http::fake([
            'api.fonnte.com/*'   => Http::response(['status' => false, 'reason' => 'insufficient quota'], 200),
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $this->postOrder('ORD-TG-002');

        // 1x Fonnte (gagal) + 2x Telegram (satu per chat ID)
        Http::assertSentCount(3);
        foreach (['111111111', '-1002222222222'] as $chatId) {
            Http::assertSent(function (HttpClientRequest $r) use ($chatId) {
                return $this->isTelegram($r)
                    && (string) $r['chat_id'] === $chatId
                    && $r['parse_mode'] === 'HTML'
                    && str_contains($r['text'], '<b>ORD-TG-002</b>')
                    && str_contains($r['text'], 'Rengginang Ikan Original — 3 pcs');
            });
        }
    }

    public function test_telegram_used_when_whatsapp_disabled(): void
    {
        config(['services.fonnte.enabled' => false, 'services.telegram.enabled' => true]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);

        $this->postOrder('ORD-TG-003');

        Http::assertSentCount(2);
        Http::assertNotSent(fn (HttpClientRequest $r) => str_contains($r->url(), 'fonnte'));
    }

    public function test_always_mode_sends_both_channels(): void
    {
        config(['services.telegram.enabled' => true, 'services.telegram.mode' => 'always']);
        Http::fake([
            'api.fonnte.com/*'   => Http::response(['status' => true], 200),
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $this->postOrder('ORD-TG-004');

        Http::assertSentCount(3);
    }

    public function test_telegram_message_escapes_html_in_customer_data(): void
    {
        $html = \App\Services\TelegramNotifier::toTelegramHtml("*Judul*
Pelanggan: Toko <A&B>");

        $this->assertSame("<b>Judul</b>
Pelanggan: Toko &lt;A&amp;B&gt;", $html);
    }
}
