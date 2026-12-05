@extends('layouts.app')

@section('title', 'Pangeran Condet, Produksi')

@section('content')
@php
    $gorengCount = 0;
    $lolosCount = 0;
    $totalGradeA = 0;
    $batchModalMap = [];
    $activeBatches = collect();
    $completedBatches = collect();

    foreach ($logProduksi as $log) {
        $isSelesaiQc = strtoupper((string) $log->status_approval) === 'APPROVED'
            || ((int) $log->jml_grade_A > 0)
            || ((int) $log->jml_grade_B > 0);

        if ($isSelesaiQc) {
            $lolosCount++;
            $totalGradeA += (int) $log->jml_grade_A;
            $completedBatches->push($log);
        } else {
            $gorengCount++;
            $activeBatches->push($log);
        }

        $isPoBatchLog = $log->poProduk && !$log->poProduk->isInternalStockPo();
        $poTargetByProduct = [];
        if ($isPoBatchLog) {
            foreach ($log->poProduk->detailAlokasi as $alok) {
                $idProdAlok = (int) $alok->id_produk_jadi;
                $poTargetByProduct[$idProdAlok] = ($poTargetByProduct[$idProdAlok] ?? 0) + (int) $alok->jml_alokasi;
            }
        }

        $itemsList = [];
        $targetSum = 0;
        foreach ($log->detailProduksi as $det) {
            $qtyPlan = (int) $det->jml_produk_jadi;
            $targetSum += $qtyPlan;
            $prod = $det->produkJadi;
            $idProd = (int) $det->id_produk_jadi;
            $stokGudang = $prod ? max(0, (int) $prod->stok) : 0;
            $poTargetQty = $isPoBatchLog ? (int) ($poTargetByProduct[$idProd] ?? $qtyPlan) : $qtyPlan;
            $kurangGoreng = max(0, $poTargetQty - $stokGudang);

            $itemsList[] = [
                'detail_id' => $det->getKey(),
                'produk_nama' => $prod ? ($prod->nama_produk . ' (' . $prod->varian . ')') : ('Produk #' . $det->id_produk_jadi),
                'netto' => $prod ? (string) $prod->netto : '-',
                'target_qty' => $qtyPlan,
                'po_target_qty' => $poTargetQty,
                'stok_gudang' => $stokGudang,
                'kurang_goreng' => $kurangGoreng,
            ];
        }

        $kodeBatch = 'BCH-' . str_pad($log->no_batch, 4, '0', STR_PAD_LEFT);
        $nextHref = '';
        $nextLabel = '';
        if ($isSelesaiQc && $log->poProduk && !$log->poProduk->isInternalStockPo()) {
            if ($log->poProduk->canIssueSuratJalan()) {
                $nextHref = route('shipments.index', ['no_po' => $log->no_po_produk]);
                $nextLabel = 'Terbitkan Surat Jalan';
            } elseif ($log->poProduk->isAlreadyAllocatedOrShipped()) {
                $nextHref = route('shipments.index');
                $nextLabel = 'Lihat Pengiriman';
            }
        }

        $batchModalMap[(string) $log->no_batch] = [
            'kode' => $kodeBatch,
            'tanggal' => $log->tgl_produksi ? \Carbon\Carbon::parse($log->tgl_produksi)->format('d M Y') : '-',
            'po_kode' => $log->no_po_produk ? ('PO-' . str_pad($log->no_po_produk, 4, '0', STR_PAD_LEFT)) : 'Stok Gudang',
            'pelanggan' => $log->poProduk ? (string) $log->poProduk->nama_pelanggan : 'Produksi Stok Gudang',
            'is_po_batch' => $isPoBatchLog,
            'is_done' => $isSelesaiQc,
            'grade_a' => (int) $log->jml_grade_A,
            'grade_b' => (int) $log->jml_grade_B,
            'exp_range' => (string) ($log->rentang_tgl_exp ?: '-'),
            'ket' => (string) ($log->ket ?: '-'),
            'total_target' => $targetSum,
            'items' => $itemsList,
            'next_href' => $nextHref,
            'next_label' => $nextLabel,
        ];
    }

    $poBatchUiMap = [];
    foreach ($poList as $po) {
        $mappedPo = $poDataMap[$po->no_po_produk] ?? null;
        $poItemsById = [];
        if ($mappedPo && ! empty($mappedPo['items'])) {
            foreach ($mappedPo['items'] as $poItem) {
                $idP = (int) $poItem['id_produk_jadi'];
                if (!isset($poItemsById[$idP])) {
                    $poItemsById[$idP] = [
                        'id_produk_jadi' => $idP,
                        'nama' => (string) $poItem['nama_produk'],
                        'qty' => (int) $poItem['qty_default'],
                        'stok_atp' => (int) $poItem['stok_gudang'],
                    ];
                } else {
                    $poItemsById[$idP]['qty'] += (int) $poItem['qty_default'];
                }
            }
        } else {
            foreach ($po->detailAlokasi as $alok) {
                $prod = $alok->produkJadi;
                $stokAtp = $prod ? (int) $prod->stok : 0;
                $needed = (int) $alok->jml_alokasi;
                $idP = (int) $alok->id_produk_jadi;
                if (!isset($poItemsById[$idP])) {
                    $poItemsById[$idP] = [
                        'id_produk_jadi' => $idP,
                        'nama' => $prod ? ($prod->nama_produk . ' (' . $prod->varian . ')') : ('Produk #' . $idP),
                        'qty' => $needed,
                        'stok_atp' => $stokAtp,
                    ];
                } else {
                    $poItemsById[$idP]['qty'] += $needed;
                }
            }
        }
        $poBatchUiMap[(string) $po->no_po_produk] = [
            'kode' => 'PO-' . str_pad($po->no_po_produk, 4, '0', STR_PAD_LEFT),
            'pelanggan' => (string) $po->nama_pelanggan,
            'status' => (string) $po->status_po,
            'tempo' => $po->tgl_jatuh_tempo_po ? \Carbon\Carbon::parse($po->tgl_jatuh_tempo_po)->format('d M Y') : '-',
            'items' => array_values($poItemsById),
        ];
    }
@endphp

<section class="hero sm" aria-labelledby="j-produksi">
    <div>
        <h1 id="j-produksi">Jadwal batch goreng & kontrol kualitas</h1>
        <div class="acts">
            @if(!empty($selectedPoNo))
                <button type="button" class="btn ghost" onclick="openBatchModal('stok_gudang')">+ Batch stok gudang</button>
            @else
                <button type="button" class="btn" onclick="openBatchModal('stok_gudang')">+ Batch stok gudang</button>
            @endif
        </div>
    </div>
    <ul class="trio four" aria-label="Ringkasan produksi">
        <li>
            <div class="disc {{ $logProduksi->count() > 0 ? 'fill' : 'empty' }}">{{ number_format($logProduksi->count()) }}</div>
            <b>Total batch</b>
            <span>tercatat</span>
        </li>
        <li>
            <div class="disc {{ $gorengCount > 0 ? 'alert' : 'empty' }}">{{ number_format($gorengCount) }}</div>
            <b>Digoreng</b>
            <span>menunggu QC</span>
        </li>
        <li>
            <div class="disc {{ $lolosCount > 0 ? 'fill' : 'empty' }}">{{ number_format($lolosCount) }}</div>
            <b>Lulus QC</b>
            <span>selesai kemas</span>
        </li>
        <li>
            <div class="disc {{ $totalGradeA > 0 ? 'fill' : 'empty' }}">{{ number_format($totalGradeA) }}</div>
            <b>Grade A</b>
            <span>pcs masuk</span>
        </li>
    </ul>
</section>

@php
    $activePoCount = $activeBatches->filter(fn ($b) => $b->poProduk && !$b->poProduk->isInternalStockPo())->count();
    $activeStokCount = $activeBatches->count() - $activePoCount;
    $completedPoCount = $completedBatches->filter(fn ($b) => $b->poProduk && !$b->poProduk->isInternalStockPo())->count();
    $completedStokCount = $completedBatches->count() - $completedPoCount;
@endphp

<section class="panel" id="panel-produksi" aria-label="Batch Produksi">
    <div class="tabs" role="group" aria-label="Tampilan produksi">
        <button type="button" data-t="batch-aktif" aria-selected="true">Daftar batch ({{ $activeBatches->count() }})</button>
        <button type="button" data-t="log-produksi" aria-selected="false">Log produksi ({{ $completedBatches->count() }})</button>
    </div>

    <div id="t-batch-aktif" data-filter-box data-total="{{ $activeBatches->count() }}" data-unit="batch">
        <div class="controls">
            <input
                type="search"
                class="field grow"
                data-search
                placeholder="Cari nomor batch, kode PO, pelanggan, atau produk..."
                aria-label="Cari batch berjalan"
            >
            <button type="button" class="reset-btn" data-reset>Reset</button>
        </div>

        <div class="chips">
            <button type="button" data-f="semua" aria-pressed="true">Semua ({{ $activeBatches->count() }})</button>
            <button type="button" data-f="po" aria-pressed="false">Batch PO ({{ $activePoCount }})</button>
            <button type="button" data-f="stok" aria-pressed="false">Stok gudang ({{ $activeStokCount }})</button>
            <p>Klik <b>Input hasil QC</b> saat selesai menggoreng; batch otomatis masuk ke <b>Log produksi</b>.</p>
        </div>

        @if($activeBatches->isNotEmpty())
            <ul class="rows">
                @foreach($activeBatches as $log)
                    @php
                        $isPoBatch = $log->poProduk && !$log->poProduk->isInternalStockPo();
                        $kodeBatch = 'BCH-' . str_pad($log->no_batch, 4, '0', STR_PAD_LEFT);
                        $kodePo = $isPoBatch ? ('PO-' . str_pad($log->no_po_produk, 4, '0', STR_PAD_LEFT)) : '';
                        $itemNames = $log->detailProduksi->map(function ($d) {
                            $nama = optional($d->produkJadi)->nama_produk ?: ('Produk #' . $d->id_produk_jadi);
                            return $nama . ' (' . number_format((int) $d->jml_produk_jadi) . ' pcs)';
                        })->implode(', ');
                        $targetBatch = (int) $log->detailProduksi->sum('jml_produk_jadi');
                    @endphp
                    <li class="row batch-row mid"
                        data-s="{{ $isPoBatch ? 'po' : 'stok' }}"
                        data-q="{{ strtolower($kodeBatch . ' ' . $kodePo . ' ' . ($isPoBatch ? $log->poProduk->nama_pelanggan : 'stok gudang') . ' ' . ($log->waktu_produksi ?? '') . ' ' . $itemNames . ' ' . ($log->ket ?? '')) }}"
                        @if($loop->index >= 6) data-more="1" hidden @endif>
                        <div class="batch-head">
                            <b>{{ $kodeBatch }}</b>
                            <small>{{ $log->tgl_produksi ? \Carbon\Carbon::parse($log->tgl_produksi)->format('d M Y') : '-' }}@if($log->waktu_produksi) · {{ $log->waktu_produksi }}@endif</small>
                            <div class="tags">
                                @if($isPoBatch)
                                    <span class="tag ok">{{ $kodePo }}</span>
                                @else
                                    <span class="tag">Stok gudang</span>
                                @endif
                            </div>
                        </div>

                        <div class="batch-info">
                            <b>{{ $isPoBatch ? $log->poProduk->nama_pelanggan : 'Produksi stok umum' }}</b>
                            @if($log->ket)
                                <small>{{ $log->ket }}</small>
                            @endif
                        </div>

                        <div class="qty">
                            {{ number_format($targetBatch) }} <small>pcs target</small>
                        </div>

                        <span class="st">Sedang digoreng</span>

                        <div class="act">
                            <button type="button" onclick="openQcSummaryModal({{ $log->no_batch }})">Rincian</button>
                            <button type="button" onclick="openCompleteQcModal({{ $log->no_batch }})">Input hasil QC</button>
                            <form action="{{ route('log-produksi.destroy', $log->no_batch) }}" method="POST" onsubmit="return confirm('Batalkan dan hapus batch {{ $kodeBatch }}?')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="del">Hapus</button>
                            </form>
                        </div>
                    </li>
                @endforeach
            </ul>

            <div class="empty-filter" hidden>
                <strong>Tidak ada batch yang cocok</strong>
                Ubah kata kunci pencarian atau filter batch.
            </div>

            <div class="foot">
                <span id="cnt-aktif" data-cnt>Menampilkan {{ min(6, $activeBatches->count()) }} dari {{ $activeBatches->count() }} batch</span>
                @if($activeBatches->count() > 6)
                    <button type="button" class="btn" data-expand="Lihat semua {{ $activeBatches->count() }} batch" data-collapse="Tampilkan 6 batch">Lihat semua {{ $activeBatches->count() }} batch</button>
                @endif
            </div>
        @else
            <x-void-state
                title="Tidak ada batch yang sedang digoreng"
                description="Batch yang selesai digoreng dan lolos QC tercatat di tab Log produksi. Jadwalkan batch baru jika diperlukan."
            >
                <x-slot:action>
                    <button type="button" class="btn" onclick="openBatchModal('stok_gudang')">+ Batch stok gudang</button>
                </x-slot:action>
            </x-void-state>
        @endif
    </div>

    <div id="t-log-produksi" hidden data-filter-box data-total="{{ $completedBatches->count() }}" data-unit="log produksi">
        <div class="controls">
            <input
                type="search"
                class="field grow"
                data-search
                placeholder="Cari nomor batch, kode PO, pelanggan, atau produk di log produksi..."
                aria-label="Cari log produksi selesai"
            >
            <button type="button" class="reset-btn" data-reset>Reset</button>
        </div>

        <div class="chips">
            <button type="button" data-f="semua" aria-pressed="true">Semua ({{ $completedBatches->count() }})</button>
            <button type="button" data-f="po" aria-pressed="false">Batch PO ({{ $completedPoCount }})</button>
            <button type="button" data-f="stok" aria-pressed="false">Stok gudang ({{ $completedStokCount }})</button>
            <p>Riwayat batch yang telah selesai digoreng dan lulus Quality Control.</p>
        </div>

        @if($completedBatches->isNotEmpty())
            <ul class="rows">
                @foreach($completedBatches as $log)
                    @php
                        $isPoBatch = $log->poProduk && !$log->poProduk->isInternalStockPo();
                        $kodeBatch = 'BCH-' . str_pad($log->no_batch, 4, '0', STR_PAD_LEFT);
                        $kodePo = $isPoBatch ? ('PO-' . str_pad($log->no_po_produk, 4, '0', STR_PAD_LEFT)) : '';
                        $itemNames = $log->detailProduksi->map(function ($d) {
                            $nama = optional($d->produkJadi)->nama_produk ?: ('Produk #' . $d->id_produk_jadi);
                            return $nama . ' (' . number_format((int) $d->jml_produk_jadi) . ' pcs)';
                        })->implode(', ');
                    @endphp
                    <li class="row batch-row ok"
                        data-s="{{ $isPoBatch ? 'po' : 'stok' }}"
                        data-q="{{ strtolower($kodeBatch . ' ' . $kodePo . ' ' . ($isPoBatch ? $log->poProduk->nama_pelanggan : 'stok gudang') . ' ' . ($log->waktu_produksi ?? '') . ' ' . $itemNames . ' ' . ($log->ket ?? '')) }}"
                        @if($loop->index >= 6) data-more="1" hidden @endif>
                        <div class="batch-head">
                            <b>{{ $kodeBatch }}</b>
                            <small>{{ $log->tgl_produksi ? \Carbon\Carbon::parse($log->tgl_produksi)->format('d M Y') : '-' }}@if($log->waktu_produksi) · {{ $log->waktu_produksi }}@endif</small>
                            <div class="tags">
                                @if($isPoBatch)
                                    <span class="tag ok">{{ $kodePo }}</span>
                                @else
                                    <span class="tag">Stok gudang</span>
                                @endif
                            </div>
                        </div>

                        <div class="batch-info">
                            <b>{{ $isPoBatch ? $log->poProduk->nama_pelanggan : 'Produksi stok umum' }}</b>
                            @if($log->ket)
                                <small>{{ $log->ket }}</small>
                            @endif
                        </div>

                        <div class="qty">
                            {{ number_format((int) $log->jml_grade_A) }} <small>Grade A</small>
                            @if((int) $log->jml_grade_B > 0)
                                <small style="display:block; margin-top:2px;">+ {{ number_format((int) $log->jml_grade_B) }} Grade B</small>
                            @endif
                        </div>

                        <span class="st">Lulus QC</span>

                        <div class="act">
                            <button type="button" onclick="openQcSummaryModal({{ $log->no_batch }})">Rincian</button>
                            @if($isPoBatch)
                                @if($log->poProduk->canIssueSuratJalan())
                                    <a href="{{ route('shipments.index', ['no_po' => $log->no_po_produk]) }}">Kirim / SJ</a>
                                @elseif($log->poProduk->isAlreadyAllocatedOrShipped())
                                    <a href="{{ route('shipments.index') }}">Pengiriman</a>
                                @endif
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>

            <div class="empty-filter" hidden>
                <strong>Tidak ada log produksi yang cocok</strong>
                Ubah kata kunci pencarian atau filter log produksi.
            </div>

            <div class="foot">
                <span id="cnt-log" data-cnt>Menampilkan {{ min(6, $completedBatches->count()) }} dari {{ $completedBatches->count() }} log produksi</span>
                @if($completedBatches->count() > 6)
                    <button type="button" class="btn" data-expand="Lihat semua {{ $completedBatches->count() }} log produksi" data-collapse="Tampilkan 6 log produksi">Lihat semua {{ $completedBatches->count() }} log produksi</button>
                @endif
            </div>
        @else
            <x-void-state
                title="Belum ada log produksi selesai"
                description="Setelah batch selesai digoreng dan diinput hasil QC-nya, riwayat produksi akan otomatis tercatat di sini."
            />
        @endif
    </div>
</section>

<!-- Modal Jadwalkan Batch Produksi -->
<x-modal
    id="modal-log-produksi"
    title="Jadwalkan batch produksi"
    subtitle="Mode: Batch stok gudang"
    subtitleId="batch-modal-subtitle"
    :wide="true"
>
    <form action="{{ route('log-produksi.store') }}" method="POST" id="form-batch-store">
        @csrf
        <input type="hidden" name="mode_produksi" id="batch-mode-input" value="stok_gudang">
        <input type="hidden" name="tgl_produksi" id="batch-tgl-hidden" value="{{ date('Y-m-d') }}">

        <div class="modal-body">
            <div id="wrap-mode-po" class="form-grid is-hidden">
                <div class="form-grid two">
                    <div class="form-field">
                        <label class="form-label" for="batch-po-display">Purchase Order Terpilih</label>
                        <input type="hidden" id="batch-po-hidden" name="no_po_produk" value="" disabled>
                        <input id="batch-po-display" type="text" readonly class="form-input is-locked" value="-" aria-readonly="true">
                    </div>
                    <div class="form-field">
                        <label class="form-label" for="tgl-produksi-po">Tanggal Produksi *</label>
                        <input id="tgl-produksi-po" type="date" value="{{ date('Y-m-d') }}" oninput="syncBatchDate(this.value)" class="form-input">
                    </div>
                </div>
                <p id="batch-po-lock-note" class="form-note is-ok">
                    Item & jumlah goreng dikunci sesuai sisa pesanan PO. Setelah QC selesai dan target terpenuhi, PO otomatis dialokasikan dan diarahkan ke Pengiriman & Surat Jalan (tidak kembali ke batch lagi).
                </p>
            </div>

            <div id="wrap-mode-stok" class="form-grid">
                <div class="form-field">
                    <label class="form-label" for="tgl-produksi-stok">Tanggal Produksi *</label>
                    <input id="tgl-produksi-stok" type="date" value="{{ date('Y-m-d') }}" oninput="syncBatchDate(this.value)" class="form-input">
                </div>
            </div>

            <div class="form-box">
                <div class="form-box-head">
                    <span>Daftar varian produk & target goreng (pcs) *</span>
                    <span id="batch-po-lock-badge" class="tag ok is-hidden">Terkunci sesuai PO</span>
                    <button type="button" id="btn-add-batch-item" class="btn outline" onclick="addBatchItemRow()">+ Tambah produk</button>
                </div>
                <div id="batch-items-container" class="form-grid">
                    <div class="inline-item-row">
                        <select name="produk_ids[]" required class="form-input" aria-label="Pilih produk batch" onchange="syncBatchItemOptions()">
                            <option value="">-- Pilih produk jadi --</option>
                            @foreach($products as $prod)
                                <option value="{{ $prod->id_produk_jadi }}">
                                    {{ $prod->nama_produk }} ({{ $prod->varian }} · {{ $prod->netto }})
                                </option>
                            @endforeach
                        </select>
                        <input type="number" name="produk_qty[]" min="1" value="50" required placeholder="Qty" class="form-input" aria-label="Target pcs">
                        <button type="button" class="row-remove-btn" onclick="removeBatchItemRow(this)" title="Hapus baris">×</button>
                    </div>
                </div>
            </div>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn outline" data-close>Batal</button>
            <button type="submit" class="btn">Simpan jadwal batch</button>
        </div>
    </form>
</x-modal>

<!-- Modal Input Hasil QC -->
<x-modal
    id="modal-complete-qc"
    title="Input hasil Quality Control batch"
    subtitle="Masukkan jumlah pcs Grade A per produk dan total Grade B setelah pengemasan."
    subtitleId="qc-modal-subtitle"
    :wide="true"
>
    <form id="form-complete-qc" method="POST">
        @csrf
        <div class="modal-body">
            <div class="modal-meta">
                <div>
                    <span>Kode Batch</span>
                    <b id="qc-info-kode">-</b>
                </div>
                <div>
                    <span>Tujuan PO / Jadwal</span>
                    <b id="qc-info-po">-</b>
                </div>
            </div>

            <div>
                <span class="modal-section-title">Hasil Grade A per varian (pcs) *</span>
                <ul class="modal-items" id="qc-items-list"></ul>
            </div>

            <div class="form-grid two">
                <div class="form-field">
                    <label class="form-label" for="qc-grade-b">Total Grade B / Patah (pcs) *</label>
                    <input id="qc-grade-b" type="number" name="jml_grade_B" min="0" value="0" required class="form-input">
                </div>
                <div class="form-field">
                    <label class="form-label" for="qc-ket">Catatan QC (Opsional)</label>
                    <input id="qc-ket" type="text" name="ket" placeholder="Misal: Lolos kerenyahan & kemasan vakum" class="form-input">
                </div>
            </div>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn outline" data-close>Batal</button>
            <button type="submit" class="btn">Selesaikan QC & lanjutkan</button>
        </div>
    </form>
</x-modal>

<!-- Modal Rincian Batch -->
<x-modal
    id="modal-qc-summary"
    title="Rincian batch produksi"
    subtitle="Laporan ringkas item rencana dan status kualitas batch."
    titleId="qcs-title"
    subtitleId="qcs-subtitle"
>
    <div class="modal-body">
        <div class="modal-meta">
            <div>
                <span>Kode & Tanggal Batch</span>
                <b id="qcs-batch">-</b>
            </div>
            <div>
                <span>Tujuan</span>
                <b id="qcs-po">-</b>
            </div>
            <div>
                <span id="qcs-grades-label">Grade A / Grade B</span>
                <b id="qcs-grades">-</b>
            </div>
            <div>
                <span>Catatan</span>
                <b id="qcs-ket">-</b>
            </div>
        </div>

        <div>
            <span class="modal-section-title">Item produk dalam batch</span>
            <ul class="modal-items" id="qcs-items"></ul>
        </div>
    </div>
    <div class="modal-foot">
        <button type="button" class="btn outline" data-close>Tutup</button>
        <a href="#" id="qcs-next-link" class="btn is-hidden">Lanjut ke Pengiriman</a>
    </div>
</x-modal>

<template id="tpl-batch-item-row">
    <div class="inline-item-row">
        <select name="produk_ids[]" required class="form-input" aria-label="Pilih produk batch" onchange="syncBatchItemOptions()">
            <option value="">-- Pilih produk jadi --</option>
            @foreach($products as $prod)
                <option value="{{ $prod->id_produk_jadi }}">
                    {{ $prod->nama_produk }} ({{ $prod->varian }} · {{ $prod->netto }})
                </option>
            @endforeach
        </select>
        <input type="number" name="produk_qty[]" min="1" value="50" required placeholder="Qty" class="form-input" aria-label="Target pcs">
        <button type="button" class="row-remove-btn" onclick="removeBatchItemRow(this)" title="Hapus baris">×</button>
    </div>
</template>
@endsection

@push('scripts')
<script>
    var batchModalMap = @json($batchModalMap);
    var poBatchUiMap = @json($poBatchUiMap);
    var selectedPoOnLoad = @json($selectedPoNo);
    var poIndexUrl = @json(route('po-produk.index'));

    function syncBatchDate(val) {
        document.getElementById('batch-tgl-hidden').value = val;
        document.getElementById('tgl-produksi-po').value = val;
        document.getElementById('tgl-produksi-stok').value = val;
    }

    function isBatchPoLocked() {
        var mode = document.getElementById('batch-mode-input').value;
        var poId = document.getElementById('batch-po-hidden').value;
        var po = poBatchUiMap[String(poId)];
        return mode === 'po' && Boolean(po && po.items && po.items.length > 0);
    }

    function getTotalSelectableBatchProducts() {
        var tpl = document.getElementById('tpl-batch-item-row');
        if (!tpl) return 0;
        var select = tpl.content.querySelector('select[name="produk_ids[]"]');
        if (!select) return 0;
        var count = 0;
        Array.prototype.forEach.call(select.options, function (opt) {
            if (opt.value !== '') count++;
        });
        return count;
    }

    function syncBatchItemOptions() {
        var container = document.getElementById('batch-items-container');
        if (!container) return;

        var selects = container.querySelectorAll('select[name="produk_ids[]"]');
        var selectedValues = new Set();

        selects.forEach(function (sel) {
            if (sel.value !== '') {
                selectedValues.add(sel.value);
            }
        });

        selects.forEach(function (sel) {
            var currentVal = sel.value;
            Array.prototype.forEach.call(sel.options, function (opt) {
                if (opt.value === '') {
                    opt.disabled = false;
                    return;
                }
                opt.disabled = (opt.value !== currentVal && selectedValues.has(opt.value));
            });
        });

        var addBtn = document.getElementById('btn-add-batch-item');
        if (addBtn && !isBatchPoLocked()) {
            var totalProducts = getTotalSelectableBatchProducts();
            var reachedMax = totalProducts > 0 && (selects.length >= totalProducts || selectedValues.size >= totalProducts);
            addBtn.disabled = reachedMax;
            addBtn.title = reachedMax ? 'Semua varian produk sudah dipilih' : '';
        }
    }

    function syncPoLockUi(locked) {
        var addBtn = document.getElementById('btn-add-batch-item');
        var badge = document.getElementById('batch-po-lock-badge');
        var note = document.getElementById('batch-po-lock-note');
        if (addBtn) {
            addBtn.disabled = locked;
            addBtn.classList.toggle('is-hidden', locked);
        }
        if (badge) badge.classList.toggle('is-hidden', !locked);
        if (note) note.classList.toggle('is-hidden', !locked);
        if (!locked) {
            syncBatchItemOptions();
        }
    }

    function setupBatchMode(mode, poId) {
        var isPo = mode === 'po';
        var poHidden = document.getElementById('batch-po-hidden');
        var poDisplay = document.getElementById('batch-po-display');
        var subtitleEl = document.getElementById('batch-modal-subtitle');

        document.getElementById('batch-mode-input').value = isPo ? 'po' : 'stok_gudang';
        document.getElementById('wrap-mode-po').classList.toggle('is-hidden', !isPo);
        document.getElementById('wrap-mode-stok').classList.toggle('is-hidden', isPo);

        if (isPo && poId && poBatchUiMap[String(poId)]) {
            var po = poBatchUiMap[String(poId)];
            poHidden.disabled = false;
            poHidden.required = true;
            poHidden.value = String(poId);
            poDisplay.value = po.kode + ' \u2014 ' + po.pelanggan + ' (' + po.status + ')';
            if (subtitleEl) {
                subtitleEl.textContent = 'Mode: Batch untuk PO (' + po.kode + ' otomatis dipilih dari modul PO)';
            }
        } else {
            poHidden.disabled = true;
            poHidden.required = false;
            poHidden.value = '';
            poDisplay.value = '-';
            if (subtitleEl) {
                subtitleEl.textContent = 'Mode: Batch stok gudang (produksi buffer mandiri)';
            }
        }

        prefillItemsFromPo();
    }

    function createBatchItemRow(selectedId, qtyVal, isLocked, stokVal) {
        var tpl = document.getElementById('tpl-batch-item-row');
        var fragment = tpl.content.cloneNode(true);
        var row = fragment.querySelector('.inline-item-row');
        var select = row.querySelector('select');
        var qtyInput = row.querySelector('input[type="number"]');
        var removeBtn = row.querySelector('.row-remove-btn');
        if (selectedId) select.value = String(selectedId);
        if (qtyVal) qtyInput.value = Number(qtyVal);

        if (isLocked) {
            select.disabled = true;
            select.classList.add('is-locked');
            select.removeAttribute('name');
            var hiddenProd = document.createElement('input');
            hiddenProd.type = 'hidden';
            hiddenProd.name = 'produk_ids[]';
            hiddenProd.value = String(selectedId || '');
            row.appendChild(hiddenProd);

            qtyInput.readOnly = true;
            qtyInput.min = String(Number(qtyVal || 1));
            qtyInput.classList.add('is-locked');
            qtyInput.setAttribute('aria-readonly', 'true');
            qtyInput.title = 'Qty dikunci sesuai pesanan PO dan tidak boleh diturunkan';

            if (removeBtn) {
                removeBtn.disabled = true;
                removeBtn.classList.add('is-hidden');
            }

            var stokNow = Number(stokVal || 0);
            var targetPo = Number(qtyVal || 0);
            var kurangGoreng = Math.max(0, targetPo - stokNow);

            var wrap = document.createElement('div');
            wrap.style.display = 'grid';
            wrap.style.gap = '6px';
            wrap.appendChild(row);

            var infoTags = document.createElement('div');
            infoTags.className = 'tags';

            var stokTag = document.createElement('span');
            stokTag.className = 'tag';
            stokTag.textContent = 'Stok produk saat ini: ' + stokNow.toLocaleString('id-ID') + ' pcs';
            infoTags.appendChild(stokTag);

            var kurangTag = document.createElement('span');
            kurangTag.className = 'tag ' + (kurangGoreng > 0 ? 'warn' : 'ok');
            kurangTag.textContent = kurangGoreng > 0
                ? ('Kurang harus digoreng: ' + kurangGoreng.toLocaleString('id-ID') + ' pcs')
                : 'Stok produk sudah mencukupi (kurang 0 pcs)';
            infoTags.appendChild(kurangTag);

            wrap.appendChild(infoTags);
            return wrap;
        }
        return row;
    }

    function addBatchItemRow() {
        if (isBatchPoLocked()) return;
        var container = document.getElementById('batch-items-container');
        var rows = container.querySelectorAll('.inline-item-row');
        var totalProducts = getTotalSelectableBatchProducts();
        if (totalProducts > 0 && rows.length >= totalProducts) {
            return;
        }
        container.appendChild(createBatchItemRow('', 50, false, 0));
        syncBatchItemOptions();
    }

    function removeBatchItemRow(btn) {
        if (isBatchPoLocked()) return;
        var container = document.getElementById('batch-items-container');
        if (container.querySelectorAll('.inline-item-row').length > 1) {
            btn.closest('.inline-item-row').remove();
            syncBatchItemOptions();
        } else {
            alert('Minimal harus terdapat 1 produk pada batch produksi.');
        }
    }

    function prefillItemsFromPo() {
        var poId = document.getElementById('batch-po-hidden').value;
        var isPoMode = document.getElementById('batch-mode-input').value === 'po';
        var container = document.getElementById('batch-items-container');
        var po = poBatchUiMap[String(poId)];
        var locked = isPoMode && Boolean(po && po.items && po.items.length > 0);
        container.textContent = '';
        if (locked) {
            po.items.forEach(function (item) {
                container.appendChild(createBatchItemRow(item.id_produk_jadi, item.qty, true, item.stok_atp));
            });
        } else {
            container.appendChild(createBatchItemRow('', 50, false, 0));
        }
        syncPoLockUi(locked);
        syncBatchItemOptions();
    }

    function openBatchModal(mode, poId) {
        var targetPo = poId || selectedPoOnLoad;
        if (mode === 'po' && (!targetPo || !poBatchUiMap[String(targetPo)])) {
            window.location.href = poIndexUrl;
            return;
        }
        setupBatchMode(mode, targetPo);
        syncBatchDate(document.getElementById('batch-tgl-hidden').value || '{{ date('Y-m-d') }}');
        openDialog('modal-log-produksi');
    }

    function openCompleteQcModal(batchId) {
        var data = batchModalMap[String(batchId)];
        if (!data) return;

        document.getElementById('form-complete-qc').action = '/log-produksi/complete-qc/' + batchId;
        document.getElementById('qc-modal-subtitle').textContent = data.kode + ' \u00B7 ' + data.tanggal;
        document.getElementById('qc-info-kode').textContent = data.kode;
        document.getElementById('qc-info-po').textContent = data.po_kode + ' \u2014 ' + data.pelanggan;
        document.getElementById('qc-grade-b').value = 0;
        document.getElementById('qc-ket').value = '';

        var list = document.getElementById('qc-items-list');
        list.textContent = '';
        data.items.forEach(function (item) {
            var li = document.createElement('li');
            li.className = 'modal-item';

            var left = document.createElement('div');
            var nameEl = document.createElement('b');
            nameEl.textContent = item.produk_nama;

            var metaEl = document.createElement('small');
            var targetPlan = Number(item.target_qty || 0);
            var targetPo = Number(item.po_target_qty || targetPlan);
            var stokGudang = Number(item.stok_gudang || 0);
            var kurangGoreng = Number(item.kurang_goreng || 0);

            if (data.is_po_batch) {
                var targetText = targetPlan !== targetPo
                    ? ('Target batch: ' + targetPlan.toLocaleString('id-ID') + ' pcs (Pesanan PO: ' + targetPo.toLocaleString('id-ID') + ' pcs)')
                    : ('Pesanan PO: ' + targetPo.toLocaleString('id-ID') + ' pcs');
                metaEl.textContent = item.netto + ' \u00B7 ' + targetText + ' \u00B7 Stok produk saat ini: ' + stokGudang.toLocaleString('id-ID') + ' pcs';
            } else {
                metaEl.textContent = item.netto + ' \u00B7 Target rencana: ' + targetPlan.toLocaleString('id-ID') + ' pcs \u00B7 Stok produk saat ini: ' + stokGudang.toLocaleString('id-ID') + ' pcs';
            }

            left.appendChild(nameEl);
            left.appendChild(metaEl);

            if (data.is_po_batch) {
                var tagsWrap = document.createElement('div');
                tagsWrap.className = 'tags';
                tagsWrap.style.marginTop = '4px';

                var kurangTag = document.createElement('span');
                kurangTag.className = 'tag ' + (kurangGoreng > 0 ? 'warn' : 'ok');
                kurangTag.textContent = kurangGoreng > 0
                    ? ('Kurang harus digoreng: ' + kurangGoreng.toLocaleString('id-ID') + ' pcs')
                    : 'Stok produk sudah mencukupi (kurang 0 pcs)';
                tagsWrap.appendChild(kurangTag);
                left.appendChild(tagsWrap);
            }

            var right = document.createElement('div');
            right.className = 'modal-item-right';
            var inp = document.createElement('input');
            inp.type = 'number';
            inp.name = 'grade_a_qty[' + item.detail_id + ']';
            inp.min = '0';
            inp.required = true;
            inp.value = String(item.target_qty);
            inp.className = 'form-input is-qty';
            inp.setAttribute('aria-label', 'Grade A ' + item.produk_nama);
            right.appendChild(inp);

            li.appendChild(left);
            li.appendChild(right);
            list.appendChild(li);
        });

        openDialog('modal-complete-qc');
    }

    function openQcSummaryModal(batchId) {
        var data = batchModalMap[String(batchId)];
        if (!data) return;

        var titleEl = document.getElementById('qcs-title');
        var gradesLabelEl = document.getElementById('qcs-grades-label');
        if (titleEl) {
            titleEl.textContent = data.is_done ? 'Rincian batch selesai QC' : 'Rincian batch produksi';
        }
        document.getElementById('qcs-subtitle').textContent = data.kode + ' \u00B7 ' + (data.is_done ? 'Lulus Quality Control' : 'Sedang digoreng (menunggu QC)');
        document.getElementById('qcs-batch').textContent = data.kode + ' (' + data.tanggal + ')';
        document.getElementById('qcs-po').textContent = data.po_kode + ' \u2014 ' + data.pelanggan;
        if (data.is_done) {
            if (gradesLabelEl) gradesLabelEl.textContent = 'Grade A / Grade B';
            document.getElementById('qcs-grades').textContent =
                Number(data.grade_a).toLocaleString('id-ID') + ' Grade A / ' +
                Number(data.grade_b).toLocaleString('id-ID') + ' Grade B';
        } else {
            if (gradesLabelEl) gradesLabelEl.textContent = 'Target Produksi';
            document.getElementById('qcs-grades').textContent =
                Number(data.total_target).toLocaleString('id-ID') + ' pcs (menunggu QC)';
        }
        document.getElementById('qcs-ket').textContent = data.ket || '-';

        var list = document.getElementById('qcs-items');
        list.textContent = '';
        data.items.forEach(function (item) {
            var li = document.createElement('li');
            li.className = 'modal-item';

            var left = document.createElement('div');
            var b = document.createElement('b');
            b.textContent = item.produk_nama;
            var sm = document.createElement('small');
            var stokGudang = Number(item.stok_gudang || 0);
            var kurangGoreng = Number(item.kurang_goreng || 0);
            sm.textContent = item.netto + ' \u00B7 Stok produk saat ini: ' + stokGudang.toLocaleString('id-ID') + ' pcs';
            left.appendChild(b);
            left.appendChild(sm);

            if (!data.is_done && data.is_po_batch) {
                var tagsWrap = document.createElement('div');
                tagsWrap.className = 'tags';
                tagsWrap.style.marginTop = '4px';

                var kurangTag = document.createElement('span');
                kurangTag.className = 'tag ' + (kurangGoreng > 0 ? 'warn' : 'ok');
                kurangTag.textContent = kurangGoreng > 0
                    ? ('Kurang harus digoreng: ' + kurangGoreng.toLocaleString('id-ID') + ' pcs')
                    : 'Stok produk sudah mencukupi (kurang 0 pcs)';
                tagsWrap.appendChild(kurangTag);
                left.appendChild(tagsWrap);
            }

            var qty = document.createElement('div');
            qty.className = 'modal-qty';
            qty.textContent = Number(item.target_qty).toLocaleString('id-ID') + ' ';
            var u = document.createElement('small');
            u.textContent = data.is_done ? 'pcs Grade A' : 'pcs target';
            qty.appendChild(u);

            li.appendChild(left);
            li.appendChild(qty);
            list.appendChild(li);
        });

        var nextLink = document.getElementById('qcs-next-link');
        if (nextLink) {
            if (data.next_href) {
                nextLink.href = data.next_href;
                nextLink.textContent = data.next_label || 'Lanjut ke Pengiriman';
                nextLink.classList.remove('is-hidden');
            } else {
                nextLink.classList.add('is-hidden');
            }
        }

        openDialog('modal-qc-summary');
    }

    document.addEventListener('DOMContentLoaded', function () {
        syncBatchItemOptions();
        var urlParams = new URLSearchParams(window.location.search);
        if (urlParams.get('tab') === 'log-produksi') {
            var panel = document.getElementById('panel-produksi');
            if (panel && window.activatePanelTab) {
                window.activatePanelTab(panel, 'log-produksi');
            }
        }
        if (selectedPoOnLoad && poBatchUiMap[String(selectedPoOnLoad)]) {
            openBatchModal('po', selectedPoOnLoad);
        }
    });
</script>
@endpush