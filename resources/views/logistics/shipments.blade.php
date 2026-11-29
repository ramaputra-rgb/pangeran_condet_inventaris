@extends('layouts.app')

@section('title', 'Pangeran Condet, Pengiriman')

@section('content')
@php
    $activeShipments = $shipments->filter(fn ($shp) => $shp->status_pengiriman !== 'SELESAI')->values();
    $doneShipments = $shipments->filter(fn ($shp) => $shp->status_pengiriman === 'SELESAI')->values();

    $diprosesCount = $activeShipments->where('status_pengiriman', 'DIPROSES')->count();
    $dikirimCount = $activeShipments->where('status_pengiriman', 'DIKIRIM')->count();
    $selesaiCount = $doneShipments->count();

    $readyPoMap = [];
    foreach ($poActive as $poItem) {
        $readyPoMap[(string) $poItem->no_po_produk] = [
            'kode' => 'PO-' . str_pad($poItem->no_po_produk, 4, '0', STR_PAD_LEFT),
            'pelanggan' => (string) $poItem->nama_pelanggan,
            'penerima' => (string) ($poItem->nama_penerima ?: $poItem->nama_pelanggan),
            'qty' => (int) $poItem->jumlah_po,
        ];
    }

    $selectedPo = ($selectedPoNo !== null && $selectedPoNo !== '')
        ? $poActive->first(fn ($item) => (string) $item->no_po_produk === (string) $selectedPoNo)
        : null;
@endphp

<section class="masthead" aria-labelledby="j-kirim">
    <div>
        <span class="eyebrow">Logistik & serah terima</span>
        <h1 id="j-kirim">Surat Jalan & pelacakan kirim</h1>
    </div>
</section>

<section class="stub-grid two" aria-label="Ringkasan pengiriman">
    <x-stub-card
        title="Pengiriman hari ini"
        subtitle="Aktivitas pengiriman keluar gudang"
        :value="number_format($pengirimanHarian ?? 0)"
        unit="kirim"
        variant="warm"
    />
    <x-stub-card
        title="Pesanan selesai diterima"
        subtitle="Arsip Surat Jalan: {{ number_format($suratJalanList->count()) }} dokumen"
        :value="number_format($pengirimanSelesai ?? $selesaiCount)"
        unit="selesai"
    />
</section>

@if($poActive->isNotEmpty())
    @php
        $firstReadyPo = $poActive->first();
        $firstReadyKode = 'PO-' . str_pad($firstReadyPo->no_po_produk, 4, '0', STR_PAD_LEFT);
    @endphp
    <section class="callout" aria-label="Antrean PO siap Surat Jalan">
        <div class="callout-body">
            <div class="callout-pills">
                <span class="pill-meta ok">{{ $poActive->count() }} PO siap diterbitkan Surat Jalan</span>
                <span class="pill-meta">Alur: PO → Batch & QC → Pengiriman & SJ</span>
            </div>
            <p>
                <b>{{ $firstReadyKode }} ({{ $firstReadyPo->nama_pelanggan }})</b> telah selesai tahap produksi & alokasi stok ({{ number_format($firstReadyPo->jumlah_po) }} pcs) dan siap dibuatkan Surat Jalan melalui modul Purchase Order atau Produksi.
            </p>
        </div>
    </section>
@endif

<section class="panel" id="panel-pengiriman" aria-label="Daftar dan Log Pengiriman">
    <div class="tabs" role="group" aria-label="Tampilan pengiriman">
        <button type="button" data-t="daftar-kirim" aria-selected="true">Daftar pengiriman ({{ $activeShipments->count() }})</button>
        <button type="button" data-t="log-kirim" aria-selected="false">Log pengiriman ({{ $doneShipments->count() }})</button>
        <button type="button" data-t="surat-jalan" aria-selected="false">Arsip Surat Jalan ({{ $suratJalanList->count() }})</button>
    </div>

    <!-- Tab 1: Daftar Pengiriman (Dalam Proses / Belum Selesai) -->
    <div id="t-daftar-kirim" data-filter-box data-total="{{ $activeShipments->count() }}" data-unit="pengiriman">
        <div class="controls">
            <input
                type="search"
                class="field grow"
                data-search
                placeholder="Cari kode PO, pelanggan, penerima, atau nomor Surat Jalan..."
                aria-label="Cari daftar pengiriman aktif"
            >
            <button type="button" class="reset-btn" data-reset>Reset</button>
        </div>

        <div class="chips">
            <button type="button" data-f="semua" aria-pressed="true">Semua ({{ $activeShipments->count() }})</button>
            <button type="button" data-f="diproses" aria-pressed="false">Diproses ({{ $diprosesCount }})</button>
            <button type="button" data-f="dikirim" aria-pressed="false">Di jalan ({{ $dikirimCount }})</button>
            <p>Klik <b>Update status</b> untuk memperbarui progres atau mengunggah bukti serah terima.</p>
        </div>

        @if($activeShipments->isNotEmpty())
            <ul class="rows">
                @foreach($activeShipments as $shp)
                    @php
                        $kodeShp = 'SHP-' . str_pad($shp->id_log_pengiriman, 4, '0', STR_PAD_LEFT);
                        $kodePo = 'PO-' . str_pad($shp->no_po_produk, 4, '0', STR_PAD_LEFT);
                        $sj = optional($shp->poProduk)->suratJalan;
                        $kodeSj = $sj ? ('SJ-' . str_pad($sj->no_ref, 4, '0', STR_PAD_LEFT)) : '';
                        $statusKey = strtolower((string) $shp->status_pengiriman);
                    @endphp
                    <li class="row ship mid"
                        data-s="{{ $statusKey }}"
                        data-q="{{ strtolower($kodeShp . ' ' . $kodePo . ' ' . $kodeSj . ' ' . ($shp->poProduk->nama_pelanggan ?? '') . ' ' . ($sj->nama_penerima ?? $shp->poProduk->nama_penerima ?? '') . ' ' . ($sj->nama_kurir ?? '')) }}"
                        @if($loop->index >= 6) data-more="1" hidden @endif>
                        <div>
                            <b>{{ $kodeShp }}</b>
                            <small>{{ $shp->Tanggal ? \Carbon\Carbon::parse($shp->Tanggal)->format('d M Y') : '-' }} · {{ $kodePo }}</small>
                            <div class="tags">
                                @if($kodeSj)
                                    <span class="tag ok">{{ $kodeSj }}</span>
                                @endif
                            </div>
                        </div>

                        <div>
                            <b>{{ $shp->poProduk->nama_pelanggan ?? 'Pelanggan' }}</b>
                            <small>
                                Penerima: {{ $sj->nama_penerima ?? ($shp->poProduk->nama_penerima ?? '-') }}
                                · Kurir: {{ $sj->nama_kurir ?? '-' }}
                            </small>
                        </div>

                        <div>
                            <b>{{ $shp->poProduk ? number_format($shp->poProduk->jumlah_po) . ' pcs' : '-' }}</b>
                            <small>{{ $shp->bukti_serah_terima ? 'Bukti: ' . $shp->bukti_serah_terima : 'Belum ada bukti serah terima' }}</small>
                        </div>

                        <span class="st">{{ $shp->status_pengiriman }}</span>

                        <div class="act">
                            <button type="button" onclick="openUpdateShipmentModal({{ $shp->id_log_pengiriman }}, {{ \Illuminate\Support\Js::from($kodePo) }}, {{ \Illuminate\Support\Js::from($shp->status_pengiriman) }})">Update status</button>
                        </div>
                    </li>
                @endforeach
            </ul>

            <div class="empty-filter" hidden>
                <strong>Tidak ada pengiriman aktif yang cocok</strong>
                Ubah kata kunci pencarian atau pilih status lain.
            </div>

            <div class="foot">
                <span data-cnt>Menampilkan {{ min(6, $activeShipments->count()) }} dari {{ $activeShipments->count() }} pengiriman</span>
                @if($activeShipments->count() > 6)
                    <button type="button" class="btn" data-expand="Lihat semua {{ $activeShipments->count() }} pengiriman" data-collapse="Tampilkan 6 pengiriman">Lihat semua {{ $activeShipments->count() }} pengiriman</button>
                @endif
            </div>
        @else
            <x-void-state
                title="Tidak ada pengiriman aktif"
                description="Semua pengiriman sudah selesai atau belum ada Surat Jalan baru yang sedang diproses."
            />
        @endif
    </div>

    <!-- Tab 2: Log Pengiriman (Sudah Selesai) -->
    <div id="t-log-kirim" data-filter-box data-total="{{ $doneShipments->count() }}" data-unit="log pengiriman" hidden>
        <div class="controls">
            <input
                type="search"
                class="field grow"
                data-search
                placeholder="Cari kode PO, pelanggan, penerima, kurir, atau nomor Surat Jalan..."
                aria-label="Cari log pengiriman selesai"
            >
            <button type="button" class="reset-btn" data-reset>Reset</button>
        </div>

        <div class="chips">
            <button type="button" data-f="semua" aria-pressed="true">Semua selesai ({{ $doneShipments->count() }})</button>
            <p>Riwayat pengiriman yang telah selesai diterima pelanggan dan terkunci permanen.</p>
        </div>

        @if($doneShipments->isNotEmpty())
            <ul class="rows">
                @foreach($doneShipments as $shp)
                    @php
                        $kodeShp = 'SHP-' . str_pad($shp->id_log_pengiriman, 4, '0', STR_PAD_LEFT);
                        $kodePo = 'PO-' . str_pad($shp->no_po_produk, 4, '0', STR_PAD_LEFT);
                        $sj = optional($shp->poProduk)->suratJalan;
                        $kodeSj = $sj ? ('SJ-' . str_pad($sj->no_ref, 4, '0', STR_PAD_LEFT)) : '';
                    @endphp
                    <li class="row ship ok"
                        data-s="selesai"
                        data-q="{{ strtolower($kodeShp . ' ' . $kodePo . ' ' . $kodeSj . ' ' . ($shp->poProduk->nama_pelanggan ?? '') . ' ' . ($sj->nama_penerima ?? $shp->poProduk->nama_penerima ?? '') . ' ' . ($sj->nama_kurir ?? '')) }}"
                        @if($loop->index >= 6) data-more="1" hidden @endif>
                        <div>
                            <b>{{ $kodeShp }}</b>
                            <small>{{ $shp->Tanggal ? \Carbon\Carbon::parse($shp->Tanggal)->format('d M Y') : '-' }} · {{ $kodePo }}</small>
                            <div class="tags">
                                @if($kodeSj)
                                    <span class="tag ok">{{ $kodeSj }}</span>
                                @endif
                            </div>
                        </div>

                        <div>
                            <b>{{ $shp->poProduk->nama_pelanggan ?? 'Pelanggan' }}</b>
                            <small>
                                Penerima: {{ $sj->nama_penerima ?? ($shp->poProduk->nama_penerima ?? '-') }}
                                · Kurir: {{ $sj->nama_kurir ?? '-' }}
                            </small>
                        </div>

                        <div>
                            <b>{{ $shp->poProduk ? number_format($shp->poProduk->jumlah_po) . ' pcs' : '-' }}</b>
                            <small>{{ $shp->bukti_serah_terima ? 'Bukti: ' . $shp->bukti_serah_terima : 'Belum ada bukti serah terima' }}</small>
                        </div>

                        <span class="st">{{ $shp->status_pengiriman }}</span>

                        <div class="act">
                            @if($shp->bukti_serah_terima && (str_contains($shp->bukti_serah_terima, 'uploads/') || str_contains($shp->bukti_serah_terima, 'bukti_kirim/') || str_contains($shp->bukti_serah_terima, '.')))
                                @php
                                    $buktiUrl = str_starts_with(ltrim($shp->bukti_serah_terima, '/'), 'uploads/')
                                        ? asset(ltrim($shp->bukti_serah_terima, '/'))
                                        : asset('storage/' . ltrim($shp->bukti_serah_terima, '/'));
                                @endphp
                                <a href="{{ $buktiUrl }}" target="_blank" rel="noopener">Lihat foto</a>
                            @endif
                            <span class="tag ok">Terkunci</span>
                        </div>
                    </li>
                @endforeach
            </ul>

            <div class="empty-filter" hidden>
                <strong>Tidak ada log pengiriman yang cocok</strong>
                Ubah kata kunci pencarian untuk menampilkan riwayat pengiriman lainnya.
            </div>

            <div class="foot">
                <span data-cnt>Menampilkan {{ min(6, $doneShipments->count()) }} dari {{ $doneShipments->count() }} log pengiriman</span>
                @if($doneShipments->count() > 6)
                    <button type="button" class="btn" data-expand="Lihat semua {{ $doneShipments->count() }} log pengiriman" data-collapse="Tampilkan 6 log pengiriman">Lihat semua {{ $doneShipments->count() }} log pengiriman</button>
                @endif
            </div>
        @else
            <x-void-state
                title="Belum ada log pengiriman selesai"
                description="Pengiriman yang sudah dikonfirmasi selesai diterima pelanggan akan tercatat otomatis di tab ini."
            />
        @endif
    </div>

    <!-- Tab 3: Arsip Surat Jalan -->
    <div id="t-surat-jalan" hidden>
        @if($suratJalanList->isNotEmpty())
            <ul class="rows">
                @foreach($suratJalanList as $sj)
                    <li class="row sj ok">
                        <div>
                            <b>SJ-{{ str_pad($sj->no_ref, 4, '0', STR_PAD_LEFT) }}</b>
                            <small>{{ $sj->tgl_terbit ? \Carbon\Carbon::parse($sj->tgl_terbit)->format('d M Y') : '-' }}</small>
                        </div>
                        <div>
                            <b>{{ $sj->nama_penerima }}</b>
                            <small>Kurir: {{ $sj->nama_kurir }}</small>
                        </div>
                        <div>
                            <b>{{ $sj->poProduk->pluck('no_po_produk')->map(fn($n) => 'PO-' . str_pad($n, 4, '0', STR_PAD_LEFT))->implode(', ') ?: '-' }}</b>
                            <small>{{ $sj->ket ?: 'Tanpa catatan tambahan' }}</small>
                        </div>
                        <div class="act">
                            <span class="tag ok">Terbit</span>
                        </div>
                    </li>
                @endforeach
            </ul>
        @else
            <x-void-state
                title="Belum ada arsip Surat Jalan"
                description="Dokumen Surat Jalan resmi akan tersimpan di sini begitu diterbitkan dari modul Purchase Order atau Produksi."
            />
        @endif
    </div>
</section>

<!-- Modal Terbitkan Surat Jalan (PO Terkunci Sesuai Acuan) -->
<x-modal
    id="modal-create-sj"
    title="Terbitkan Surat Jalan baru"
    subtitle="Acuan Purchase Order dikunci sesuai pesanan siap kirim yang dipilih."
>
    <form action="{{ route('shipments.surat-jalan.store') }}" method="POST">
        @csrf
        <div class="modal-body">
            <div class="form-field">
                <label class="form-label" for="sj-po-display">Purchase Order Acuan *</label>
                <input
                    type="hidden"
                    id="sj-po-hidden"
                    name="no_po_produk"
                    value="{{ $selectedPo ? $selectedPo->no_po_produk : '' }}"
                    required
                >
                <input
                    id="sj-po-display"
                    type="text"
                    readonly
                    class="form-input is-locked"
                    value="{{ $selectedPo ? ('PO-' . str_pad($selectedPo->no_po_produk, 4, '0', STR_PAD_LEFT) . ' — ' . $selectedPo->nama_pelanggan . ' (' . number_format($selectedPo->jumlah_po) . ' pcs)') : '-' }}"
                    aria-readonly="true"
                >
                <p class="form-hint">Acuan PO dikunci otomatis sesuai rujukan modul sebelumnya dan tidak dapat diganti ke PO lain.</p>
            </div>

            <div class="form-grid two">
                <div class="form-field">
                    <label class="form-label" for="sj-penerima">Nama Penerima *</label>
                    <input
                        id="sj-penerima"
                        type="text"
                        name="nama_penerima"
                        value="{{ $selectedPo ? ($selectedPo->nama_penerima ?: $selectedPo->nama_pelanggan) : '' }}"
                        required
                        placeholder="Nama penerima di tujuan"
                        class="form-input"
                    >
                </div>
                <div class="form-field">
                    <label class="form-label" for="sj-tanggal">Tanggal Terbit *</label>
                    <input id="sj-tanggal" type="date" name="tgl_terbit" value="{{ date('Y-m-d') }}" required class="form-input">
                </div>
            </div>

            <div class="form-field">
                <label class="form-label" for="sj-kurir-input">Nama Kurir / Ekspedisi *</label>
                <input id="sj-kurir-input" type="text" name="nama_kurir" required placeholder="Misal: Kurir Toko / Paxel / JNE" class="form-input">
            </div>

            <div class="form-field">
                <label class="form-label" for="sj-catatan">Catatan Pengiriman (Opsional)</label>
                <input id="sj-catatan" type="text" name="ket" placeholder="Misal: 3 dus besar, fragile" class="form-input">
            </div>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn outline" data-close>Batal</button>
            <button type="submit" id="btn-submit-sj" class="btn" @if(!$selectedPo) disabled @endif>Terbitkan Surat Jalan</button>
        </div>
    </form>
</x-modal>

<!-- Modal Update Status & Bukti Serah Terima -->
<x-modal
    id="modal-update-shipment"
    title="Update status & bukti serah terima"
    subtitle="Catat perubahan status atau unggah bukti pengiriman barang."
    subtitleId="shp-modal-subtitle"
>
    <form id="form-update-shipment" method="POST" enctype="multipart/form-data">
        @csrf
        <div class="modal-body">
            <div class="form-field">
                <label class="form-label" for="shp-status-select">Status Pengiriman *</label>
                <select id="shp-status-select" name="status_pengiriman" required class="form-input" onchange="toggleShipmentProofFields()">
                    <option value="DIPROSES" data-rank="1">DIPROSES (Persiapan muat)</option>
                    <option value="DIKIRIM" data-rank="2">DIKIRIM (Sedang di perjalanan)</option>
                    <option value="SELESAI" data-rank="3">SELESAI (Diterima pelanggan)</option>
                </select>
            </div>

            <div class="form-field is-hidden" id="wrap-shp-bukti-file">
                <label class="form-label" for="shp-bukti-file">Foto Bukti Serah Terima (Opsional, maks 2MB)</label>
                <input id="shp-bukti-file" type="file" name="bukti_serah_terima" accept="image/*" class="form-input">
            </div>

            <div class="form-field is-hidden" id="wrap-shp-bukti-teks">
                <label class="form-label" for="shp-bukti-teks">Catatan Penerima / No. Resi (Opsional)</label>
                <input id="shp-bukti-teks" type="text" name="bukti_teks" placeholder="Misal: Diterima Ibu Sari pukul 14.20" class="form-input">
            </div>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn outline" data-close>Batal</button>
            <button type="submit" class="btn">Simpan status</button>
        </div>
    </form>
</x-modal>
@endsection

@push('scripts')
<script>
    var readyPoMap = @json($readyPoMap);
    var selectedShipmentPoOnLoad = @json($selectedPoNo ?? null);

    function openCreateSjForPo(noPo) {
        var po = readyPoMap[String(noPo)];
        if (!po) return;

        var hiddenEl = document.getElementById('sj-po-hidden');
        var displayEl = document.getElementById('sj-po-display');
        var penerimaEl = document.getElementById('sj-penerima');
        var submitBtn = document.getElementById('btn-submit-sj');

        if (hiddenEl) hiddenEl.value = String(noPo);
        if (displayEl) {
            displayEl.value = po.kode + ' \u2014 ' + po.pelanggan + ' (' + Number(po.qty).toLocaleString('id-ID') + ' pcs)';
        }
        if (penerimaEl && po.penerima) {
            penerimaEl.value = po.penerima;
        }
        if (submitBtn) {
            submitBtn.disabled = false;
        }

        openDialog('modal-create-sj');
    }

    function toggleShipmentProofFields() {
        var sel = document.getElementById('shp-status-select');
        var fileWrap = document.getElementById('wrap-shp-bukti-file');
        var textWrap = document.getElementById('wrap-shp-bukti-teks');
        var fileInput = document.getElementById('shp-bukti-file');
        var textInput = document.getElementById('shp-bukti-teks');
        if (!sel) return;

        var isDone = sel.value === 'SELESAI';

        if (fileWrap) fileWrap.classList.toggle('is-hidden', !isDone);
        if (textWrap) textWrap.classList.toggle('is-hidden', !isDone);

        if (fileInput) {
            fileInput.disabled = !isDone;
            if (!isDone) fileInput.value = '';
        }
        if (textInput) {
            textInput.disabled = !isDone;
            if (!isDone) textInput.value = '';
        }
    }

    function openUpdateShipmentModal(id, kodePo, currentStatus) {
        if (currentStatus === 'SELESAI') {
            return;
        }

        var statusRankMap = {
            'DIPROSES': 1,
            'DIKIRIM': 2,
            'SELESAI': 3
        };

        document.getElementById('form-update-shipment').action = '/shipments/update-status/' + id;
        document.getElementById('shp-modal-subtitle').textContent = 'Memperbarui pengiriman untuk ' + kodePo + ' (Status saat ini: ' + currentStatus + ')';

        var sel = document.getElementById('shp-status-select');
        var currentRank = statusRankMap[currentStatus] || 1;

        Array.prototype.forEach.call(sel.options, function (opt) {
            var optRank = parseInt(opt.getAttribute('data-rank') || '1', 10);
            opt.disabled = optRank < currentRank;
        });

        sel.value = currentStatus === 'DIPROSES' ? 'DIKIRIM' : (currentStatus === 'DIKIRIM' ? 'SELESAI' : currentStatus);
        document.getElementById('shp-bukti-file').value = '';
        document.getElementById('shp-bukti-teks').value = '';
        toggleShipmentProofFields();
        openDialog('modal-update-shipment');
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (selectedShipmentPoOnLoad) {
            openCreateSjForPo(selectedShipmentPoOnLoad);
        }
    });
</script>
@endpush