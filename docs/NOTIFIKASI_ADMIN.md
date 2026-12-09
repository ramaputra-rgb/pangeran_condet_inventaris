# Notifikasi Admin Pesanan E-Commerce (WhatsApp + Telegram)

Fitur ini mengirim notifikasi otomatis ke admin **setiap ada pesanan baru dari web e-commerce** yang masuk ke sistem inventaris sebagai Purchase Order (PO). Tujuannya agar admin tetap tahu ada pesanan masuk walaupun sedang tidak membuka aplikasi.

Ada dua kanal:

| Kanal | Layanan | Peran |
|---|---|---|
| WhatsApp | Gateway **[Fonnte](https://fonnte.com)** | **Utama** |
| Telegram | **Telegram Bot API** resmi (gratis) | **Cadangan**: dipakai jika WA gagal, misalnya kuota Fonnte habis atau device terputus |

> PO yang diinput manual lewat halaman Purchase Order **tidak** mengirim notifikasi. Hanya pesanan dari e-commerce.

---

## Daftar isi

1. [Alur kerja](#1-alur-kerja)
2. [Contoh pesan](#2-contoh-pesan)
3. [Mengaktifkan WhatsApp (Fonnte)](#3-mengaktifkan-whatsapp-fonnte)
4. [Mengaktifkan Telegram (cadangan)](#4-mengaktifkan-telegram-cadangan)
5. [Konfigurasi `.env`](#5-konfigurasi-env)
6. [Perilaku penting](#6-perilaku-penting)
7. [Pengujian](#7-pengujian)
8. [Troubleshooting](#8-troubleshooting)
9. [Struktur kode](#9-struktur-kode)
10. [Menambah jenis notifikasi lain](#10-menambah-jenis-notifikasi-lain)

---

## 1. Alur kerja

```
Pelanggan checkout di Web E-Commerce
        │
        ▼
E-Commerce memanggil  POST /api/v1/po/sync-order   (header X-Api-Key)
        │
        ▼
Inventaris membuat PO baru (status PENDING) + detail alokasi produk
        │
        ├──► Respons 201 dikirim ke E-Commerce   (tidak menunggu notifikasi)
        │
        ▼  (setelah respons terkirim)
AdminNotifier menyusun pesan
        │
        ▼
Kirim WhatsApp (Fonnte) ──── berhasil? ──► ya  ──► selesai (mode fallback)
        │
        └── tidak (kuota habis / device putus / token salah / WA dimatikan)
                │
                ▼
        Kirim Telegram ke semua chat ID admin
```

Poin penting:

- Notifikasi dikirim **setelah** sistem membalas ke e-commerce (`dispatch(...)->afterResponse()`), jadi proses checkout di e-commerce tidak menjadi lambat.
- Tidak membutuhkan queue worker (`php artisan queue:work`).
- Dengan `TELEGRAM_MODE=always`, Telegram selalu dikirim bersamaan dengan WA (bukan hanya saat WA gagal).

## 2. Contoh pesan

Isi pesan sama di WhatsApp dan Telegram:

```
🛒 Pesanan E-Commerce Baru

No. Pesanan: ORD-20261206-AMECGB51
Kode PO: PO-0012
Pelanggan: Budi Santoso
Penerima: Siti Aminah
Alamat: Jl. Condet No. 5, Jakarta Timur

Item:
• Rengginang Ikan Original — 3 pcs
• Rengginang Ikan Pedas — 2 pcs
Total: 5 pcs

Tgl PO: 07 Dec 2026 · Jatuh tempo: 10 Dec 2026

Cek di sistem: https://inventaris.contoh.com/po-produk
```

- Judul, nomor pesanan, dan total ditampilkan **tebal**.
- Baris **Penerima** hanya muncul jika nama penerima berbeda dari nama pelanggan.
- Bahasa nama bulan mengikuti `APP_LOCALE` (misal `id` → "Des").
- Link **Cek di sistem** dibentuk dari `APP_URL`.

## 3. Mengaktifkan WhatsApp (Fonnte)

### a. Ambil token device Fonnte

1. Login ke **md.fonnte.com** (daftar dulu di fonnte.com jika belum punya akun).
2. Buka menu **Device** → **Add Device**, isi nama device dan nomor WA **pengirim**.
   - Disarankan memakai **nomor khusus toko**, bukan nomor admin penerima.
3. Klik **Connect**, lalu scan QR dari HP: WhatsApp → **Perangkat tertaut** → **Tautkan perangkat**.
4. Setelah status **connected**, salin **Token** dari daftar device.

> Yang dipakai adalah **token device**, bukan token akun di halaman pengaturan akun.
> Fonnte bukan layanan resmi Meta. Untuk notifikasi internal risikonya kecil, tetapi hindari memakai nomor ini untuk broadcast massal.

### b. Isi `.env`

```env
FONNTE_ENABLED=true
FONNTE_TOKEN=token_device_dari_fonnte
FONNTE_ADMIN_TARGETS=081234567890,081298765432
```

## 4. Mengaktifkan Telegram (cadangan)

### a. Buat bot

1. Di Telegram, buka chat dengan **@BotFather**.
2. Kirim `/newbot`, isi nama bot (misal `Notif Pangeran Condet`) dan username bot (harus diakhiri `bot`, misal `pangeran_condet_notif_bot`).
3. BotFather memberi **token bot** dengan format seperti `1234567890:AAH...`. Simpan token ini.

### b. Dapatkan chat ID

Pilih salah satu:

**Kirim ke admin satu per satu**

1. Setiap admin membuka bot yang baru dibuat dan menekan **Start** (wajib, bot tidak bisa memulai chat duluan).
2. Buka di browser (ganti `<TOKEN>`):
   ```
   https://api.telegram.org/bot<TOKEN>/getUpdates
   ```
3. Cari `"chat":{"id":123456789,...}`. Angka itu adalah chat ID admin.

**Kirim ke grup admin (disarankan)**

1. Buat grup Telegram, misal "Admin Pangeran Condet", lalu tambahkan bot sebagai anggota.
2. Kirim satu pesan apa saja di grup, misal `/start@nama_bot_kamu`.
3. Buka URL `getUpdates` di atas. Chat ID grup diawali tanda minus, misal `-1001234567890`.

> Jika `getUpdates` kosong, kirim pesan lagi ke bot/grup lalu muat ulang halaman.
> Jika bot ada di grup tapi pesan grup tidak muncul, matikan *privacy mode* di @BotFather: `/setprivacy` → pilih bot → **Disable**.

### c. Isi `.env`

```env
TELEGRAM_ENABLED=true
TELEGRAM_BOT_TOKEN=1234567890:AAH...
TELEGRAM_CHAT_IDS=-1001234567890
TELEGRAM_MODE=fallback
```

### d. Muat ulang konfigurasi

Setelah mengubah `.env` (WA maupun Telegram):

```bash
php artisan config:clear
```

Jika di server memakai config cache, jalankan `php artisan config:cache` setelahnya.

## 5. Konfigurasi `.env`

### WhatsApp (Fonnte)

| Variabel | Wajib | Default | Keterangan |
|---|---|---|---|
| `FONNTE_ENABLED` | Ya | `false` | Saklar kanal WA. |
| `FONNTE_TOKEN` | Ya | – | Token **device** Fonnte. **Rahasia, jangan di-commit.** |
| `FONNTE_ADMIN_TARGETS` | Ya | – | Nomor WA admin, pisahkan koma. Format `08…` atau `628…`. Spasi dan `-` otomatis dibersihkan. |
| `FONNTE_API_URL` | Tidak | `https://api.fonnte.com/send` | Endpoint kirim pesan Fonnte. |
| `FONNTE_TIMEOUT` | Tidak | `10` | Batas waktu (detik) menunggu Fonnte. |

### Telegram

| Variabel | Wajib | Default | Keterangan |
|---|---|---|---|
| `TELEGRAM_ENABLED` | Ya | `false` | Saklar kanal Telegram. |
| `TELEGRAM_BOT_TOKEN` | Ya | – | Token bot dari @BotFather. **Rahasia, jangan di-commit.** |
| `TELEGRAM_CHAT_IDS` | Ya | – | Chat ID admin/grup, pisahkan koma. Grup diawali `-`. |
| `TELEGRAM_MODE` | Tidak | `fallback` | `fallback`: kirim hanya jika WA gagal/tidak aktif. `always`: selalu kirim bersama WA. |
| `TELEGRAM_API_URL` | Tidak | `https://api.telegram.org` | Alamat Bot API. |
| `TELEGRAM_TIMEOUT` | Tidak | `10` | Batas waktu (detik) menunggu Telegram. |

### Umum

| Variabel | Keterangan |
|---|---|
| `APP_URL` | Alamat sistem inventaris yang bisa dibuka admin. Dipakai untuk link "Cek di sistem". |

Sebuah kanal **hanya aktif** jika saklarnya `true` **dan** token serta tujuan (nomor / chat ID) terisi. Kanal yang tidak lengkap dilewati tanpa mengganggu proses lain.

Konfigurasi dibaca di `config/services.php` pada kunci `services.fonnte` dan `services.telegram`.

## 6. Perilaku penting

| Situasi | WhatsApp | Telegram (`fallback`) | Telegram (`always`) |
|---|---|---|---|
| WA berhasil | ✅ terkirim | – tidak dikirim | ✅ terkirim |
| WA gagal (kuota habis, device putus, token salah, timeout) | ❌ | ✅ terkirim sebagai cadangan | ✅ terkirim |
| WA dimatikan / belum dikonfigurasi | – | ✅ terkirim | ✅ terkirim |
| Telegram dimatikan / belum dikonfigurasi | sesuai kondisi WA | – | – |

Selain itu:

| Situasi | Hasil |
|---|---|
| E-commerce mengirim ulang nomor pesanan yang sama | Respons `already_exists`, **tidak ada notifikasi lagi**. |
| Validasi payload gagal / API key salah | PO tidak dibuat, tidak ada notifikasi. |
| Semua kanal gagal | **PO tetap tersimpan**. Dicatat di log sebagai error. |
| PO dibuat manual dari halaman Purchase Order | Tidak ada notifikasi. |

> **Batasan:** cadangan Telegram hanya berjalan jika Fonnte **langsung menolak** pengiriman (respons `status: false`) atau tidak bisa dihubungi. Jika Fonnte sudah menerima pesan (`status: true`) tetapi gagal mengantarkannya belakangan, sistem tidak mengetahuinya. Gunakan `TELEGRAM_MODE=always` jika ingin notifikasi Telegram selalu ada.

## 7. Pengujian

### Tes otomatis

```bash
php artisan test --filter=EcommerceOrderAdminNotifTest
```

Tes memakai `Http::fake()` (tidak mengirim pesan sungguhan) dan memeriksa:

1. Pesanan baru mengirim WA dengan token, nomor, dan isi pesan yang benar.
2. Pesanan duplikat tidak mengirim notifikasi lagi.
3. PO tetap tersimpan walaupun Fonnte menolak pengiriman.
4. Tidak ada request saat semua kanal dimatikan.
5. Mode `fallback`: Telegram **tidak** dikirim jika WA berhasil.
6. Mode `fallback`: Telegram dikirim ke semua chat ID jika WA gagal (kuota habis).
7. Telegram tetap dikirim jika WA dimatikan.
8. Mode `always`: WA dan Telegram sama-sama dikirim.
9. Data pelanggan di-*escape* dengan aman untuk format HTML Telegram.

### Pengujian manual

Dengan kanal yang ingin dicoba sudah aktif, kirim pesanan uji ke API inventaris:

```bash
curl -X POST "https://inventaris.contoh.com/api/v1/po/sync-order" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -H "X-Api-Key: ISI_INVENTARIS_API_KEY" \
  -d '{
    "nomor_pesanan": "ORD-TEST-NOTIF-001",
    "nama_pelanggan": "Tes Notifikasi",
    "alamat_pelanggan": "Jl. Uji Coba No. 1",
    "items": [
      { "nama_produk": "Rengginang Ikan", "qty": 2 }
    ]
  }'
```

Respons yang diharapkan `201` dengan `"status": "success"`, lalu dalam beberapa detik notifikasi masuk.

Cara mencoba cadangan Telegram tanpa menunggu kuota habis: isi `FONNTE_TOKEN` dengan token yang salah (atau set `FONNTE_ENABLED=false`), jalankan `php artisan config:clear`, lalu kirim pesanan uji. Pesan harus masuk ke Telegram. Kembalikan token yang benar setelah selesai.

> Gunakan nomor pesanan yang berbeda setiap kali mencoba, karena nomor yang sudah pernah dipakai tidak memicu notifikasi lagi. Hapus PO uji dari halaman Purchase Order setelah selesai.

## 8. Troubleshooting

Semua kejadian dicatat di `storage/logs/laravel.log` dengan awalan berikut:

| Awalan log | Arti |
|---|---|
| `[WhatsAppNotifier]` | Masalah pengiriman WA (Fonnte). |
| `[TelegramNotifier]` | Masalah pengiriman Telegram. |
| `[AdminNotifier] WA tidak terkirim, notifikasi dikirim lewat Telegram` | Cadangan bekerja. Periksa kenapa WA gagal. |
| `[AdminNotifier] Notifikasi admin gagal terkirim di semua kanal` | WA dan Telegram sama-sama gagal. |

| Gejala | Kemungkinan penyebab & solusi |
|---|---|
| Tidak ada notifikasi dan tidak ada log sama sekali | Semua kanal belum aktif. Cek `*_ENABLED=true`, token & tujuan terisi, lalu `php artisan config:clear`. |
| `Fonnte menolak pengiriman WA` + `reason` | Baca `reason`. Umumnya token salah, device terputus (scan ulang QR), atau kuota habis. |
| `Gagal menghubungi Fonnte` / `Gagal menghubungi Telegram` | Server tidak bisa mengakses internet, atau timeout. Cek koneksi & firewall server. |
| Telegram: `chat not found` | Chat ID salah, atau admin belum menekan **Start** di bot / bot belum dimasukkan ke grup. |
| Telegram: `bot was blocked by the user` | Admin memblokir bot. Minta admin membuka bot dan tekan **Start** lagi. |
| Telegram: `Unauthorized` | `TELEGRAM_BOT_TOKEN` salah. Salin ulang dari @BotFather. |
| WA masuk ke sebagian nomor saja | Periksa format nomor di `FONNTE_ADMIN_TARGETS` dan pastikan nomor aktif di WhatsApp. |
| Link "Cek di sistem" salah / mengarah ke `localhost` | Perbaiki `APP_URL`, lalu `php artisan config:clear`. |
| Pesanan e-commerce tidak jadi PO sama sekali | Masalah ada di sinkron pesanan, bukan notifikasi. Cek log `[PoApiController@syncOrder]` dan `INVENTARIS_API_KEY`. |

## 9. Struktur kode

| File | Peran |
|---|---|
| `app/Services/AdminNotifier.php` | Pusat notifikasi. Menyusun isi pesan (`buildEcommerceOrderMessage`) dan mengatur urutan kanal WA → Telegram (`send`). |
| `app/Services/WhatsAppNotifier.php` | Mengirim pesan ke Fonnte. |
| `app/Services/TelegramNotifier.php` | Mengirim pesan ke Telegram Bot API. Mengubah format `*tebal*` menjadi HTML Telegram dan meng-*escape* data. |
| `app/Http/Controllers/Api/PoApiController.php` | Di `syncOrder()`, setelah PO berhasil dibuat, memanggil `AdminNotifier::notifyNewEcommerceOrder()` lewat `dispatch(...)->afterResponse()`. |
| `config/services.php` | Konfigurasi `services.fonnte` dan `services.telegram`. |
| `.env.example` | Contoh variabel `FONNTE_*` dan `TELEGRAM_*`. |
| `tests/Feature/EcommerceOrderAdminNotifTest.php` | Tes otomatis. |

Request yang dikirim:

```
# WhatsApp (Fonnte)
POST https://api.fonnte.com/send
Authorization: <FONNTE_TOKEN>
Content-Type: application/x-www-form-urlencoded

target=081234567890,081298765432&message=<isi pesan>&countryCode=62
```

```
# Telegram (satu request per chat ID)
POST https://api.telegram.org/bot<TELEGRAM_BOT_TOKEN>/sendMessage
Content-Type: application/json

{ "chat_id": "-1001234567890", "text": "<isi pesan HTML>", "parse_mode": "HTML", "disable_web_page_preview": true }
```

Token bot Telegram ada di URL, karena itu log `[TelegramNotifier]` sengaja **tidak** mencatat URL maupun pesan error mentah.

## 10. Menambah jenis notifikasi lain

Gunakan `AdminNotifier::send()` supaya otomatis mendapat cadangan Telegram, misalnya untuk stok bahan menipis:

```php
use App\Services\AdminNotifier;

AdminNotifier::send(
    "*⚠️ Stok bahan menipis*\n\nBahan: Tepung Tapioka\nSisa: 2 kg",
    ['id_bahan' => $bahan->id_bahan] // konteks untuk log jika gagal
);
```

Tips:

- Tulis teks tebal dengan format WhatsApp `*seperti ini*`. Untuk Telegram dikonversi otomatis.
- Panggil lewat `dispatch(fn () => ...)->afterResponse()` jika dari request web/API, agar pengguna tidak menunggu.
- Jangan kirim notifikasi di dalam `DB::transaction()`. Kirim setelah transaksi berhasil, supaya tidak ada notifikasi untuk data yang batal tersimpan.
- Hindari mengirim terlalu sering agar nomor WA pengirim tidak dianggap spam.
