<x-layouts.tailwind-app>
    @php
        $canManage = auth()->user()->isOperatorOrAdministrator();
        $pairing = session('siplah_pairing');
        $accountName = $session?->account_name;
        $accountEmail = $session?->account_email;
        $statusBadge = match (true) {
            $connected => ['label' => 'Terhubung', 'class' => 'bg-emerald-100 text-emerald-800'],
            $session?->status === 'EXPIRED' => ['label' => 'Sesi berakhir', 'class' => 'bg-rose-100 text-rose-800'],
            default => ['label' => 'Belum terhubung', 'class' => 'bg-amber-100 text-amber-800'],
        };
    @endphp

    <div class="space-y-3">
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-2xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-4 py-3 shadow">
            <div class="min-w-0">
                <h1 class="text-base font-bold leading-tight text-[var(--ui-fg-strong)]">Integrasi SiPLah</h1>
                <p class="text-xs text-[var(--ui-fg-muted)]">Tarik pesanan, simpan salinan offline, tautkan ke transaksi BKU/ARKAS.</p>
            </div>
            <dl class="ml-auto flex flex-wrap items-center gap-x-5 gap-y-1 text-xs">
                <div><dt class="inline text-[var(--ui-fg-muted)]">Akun</dt> <dd class="inline font-bold {{ $connected ? 'text-emerald-700' : 'text-amber-700' }}">{{ $statusBadge['label'] }}{{ $connected && $accountName ? ' · '.$accountName : '' }}</dd></div>
                <div><dt class="inline text-[var(--ui-fg-muted)]">Pesanan</dt> <dd class="inline font-bold text-[var(--ui-fg-strong)]">{{ number_format($totalOrders, 0, ',', '.') }}</dd></div>
                <div><dt class="inline text-[var(--ui-fg-muted)]">Nilai</dt> <dd class="inline font-bold text-[var(--ui-fg-strong)]">Rp {{ number_format($totalValue, 0, ',', '.') }}</dd></div>
                <div><dt class="inline text-[var(--ui-fg-muted)]">Tertaut</dt> <dd class="inline font-bold text-[var(--ui-fg-strong)]">{{ number_format($linkedOrders, 0, ',', '.') }}/{{ number_format($totalOrders, 0, ',', '.') }}</dd></div>
                <div><dt class="inline text-[var(--ui-fg-muted)]">Penyedia kosong</dt> <dd class="inline font-bold {{ $missingMerchant > 0 ? 'text-amber-700' : 'text-emerald-700' }}">{{ number_format($missingMerchant, 0, ',', '.') }}</dd></div>
                <div><dt class="inline text-[var(--ui-fg-muted)]">Dokumen offline</dt> <dd class="inline font-bold text-[var(--ui-fg-strong)]">{{ number_format($cachedDocuments, 0, ',', '.') }}</dd></div>
                <div><dt class="inline text-[var(--ui-fg-muted)]">Tarik terakhir</dt> <dd class="inline font-bold text-[var(--ui-fg-strong)]">{{ $lastSyncedAt ? $lastSyncedAt->translatedFormat('d M Y H:i') : '-' }}</dd></div>
            </dl>
        </div>

        @if ($pairing)
            <x-ui.alert type="warning" title="Kode penghubung aktif">
                <p>Jalankan perintah berikut di komputer ini. Jendela resmi SiPLah akan terbuka untuk masuk; kata sandi, OTP, dan kode autentikator hanya diisi di halaman resmi SiPLah dan tidak pernah dikirim ke aplikasi ini.</p>
                <pre class="mt-2 overflow-x-auto rounded-lg bg-[var(--ui-surface-soft)] p-3 font-mono text-xs">{{ $pairing['command'] }}</pre>
                <p class="mt-2 text-xs">Kode hanya dapat dipakai sekali dan hanya ditampilkan pada halaman ini sampai {{ $pairing['expires_at_label'] }}.</p>
            </x-ui.alert>
        @endif

        @if ($session?->status === 'EXPIRED')
            <x-ui.alert type="warning" title="Sesi SiPLah berakhir">
                <p>Pesanan dan dokumen yang sudah tersimpan tetap dapat dibaca. Hubungkan ulang akun SiPLah untuk menarik data baru atau mengunduh dokumen yang belum tersimpan.</p>
            </x-ui.alert>
        @endif

        @if ($canManage && $connected)
            <div class="flex flex-wrap items-end gap-2 rounded-2xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-4 py-3 shadow">
                <form method="POST" action="{{ route('siplah.pull') }}" class="flex flex-wrap items-end gap-2">
                    @csrf
                    <div>
                        <label class="ui-field-label block text-xs font-semibold" for="pull-q">Tarik pesanan — kata kunci</label>
                        <input id="pull-q" type="search" name="q" value="{{ old('q', $q) }}" placeholder="Nomor / penyedia" class="select ui-select mt-1 w-44">
                    </div>
                    <div>
                        <label class="ui-field-label block text-xs font-semibold" for="pull-status">Status</label>
                        <select id="pull-status" name="status" class="select ui-select mt-1">
                            <option value="">Semua status</option>
                            @foreach ($statusOptions as $key => $label)
                                <option value="{{ $key }}" @selected(old('status', $status) === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="ui-field-label block text-xs font-semibold" for="pull-date-from">Dari</label>
                        <input id="pull-date-from" type="date" name="date_from" value="{{ old('date_from', $dateFrom) }}" class="select ui-select mt-1">
                    </div>
                    <div>
                        <label class="ui-field-label block text-xs font-semibold" for="pull-date-to">Sampai</label>
                        <input id="pull-date-to" type="date" name="date_to" value="{{ old('date_to', $dateTo) }}" class="select ui-select mt-1">
                    </div>
                    <x-ui.button type="submit" icon="sync">Tarik Pesanan SiPLah</x-ui.button>
                </form>
                <div class="ml-auto flex flex-wrap items-center gap-2">
                    @if ($totalOrders > 0)
                        <details class="relative">
                            <summary class="cursor-pointer list-none rounded-full border border-rose-200 px-3 py-1.5 text-xs font-bold text-rose-700 dark:border-rose-900 dark:text-rose-300">Hapus data tarikan</summary>
                            <div class="absolute right-0 z-20 mt-2 w-72 rounded-xl border border-rose-200 bg-[var(--ui-surface-base)] p-3 shadow-lg dark:border-rose-900">
                                <p class="text-xs leading-5 text-[var(--ui-fg-muted)]">Menghapus salinan lokal pesanan dan dokumen ter-cache sekolah aktif. Koneksi akun tidak diputuskan, data di SiPLah tidak terpengaruh, pesanan tertaut dipertahankan.</p>
                                <form method="POST" action="{{ route('siplah.destroy-data') }}" class="mt-2"
                                    data-confirm="Hapus semua data tarikan SiPLah sekolah ini dari salinan lokal? Pesanan yang belum tertaut beserta dokumen ter-cache-nya akan dihapus permanen dari aplikasi ini.">
                                    @csrf
                                    <x-ui.button type="submit" variant="danger">Hapus Semua Data Tarikan</x-ui.button>
                                </form>
                            </div>
                        </details>
                    @endif
                    <form method="POST" action="{{ route('siplah.disconnect') }}"
                        data-confirm="Putuskan akun SiPLah dari sesi ini? Salinan pesanan dan dokumen yang sudah tersimpan tetap tersedia.">
                        @csrf
                        <x-ui.button type="submit" variant="secondary">Putuskan Akun</x-ui.button>
                    </form>
                </div>
                <p class="w-full text-[11px] text-[var(--ui-fg-muted)]">{{ $accountName ?: 'Akun SiPLah' }}{{ $accountEmail ? ' · '.$accountEmail : '' }} · terhubung {{ $session?->connected_at?->translatedFormat('d F Y H:i') ?: '-' }} · data tersimpan tidak dihapus bila tidak muncul dalam filter tarik.</p>
            </div>
        @elseif ($canManage)
            <x-ui.form-section title="Hubungkan Akun SiPLah" description="Koneksi memakai halaman login resmi SiPLah melalui helper lokal; cookie sesi disimpan terenkripsi di server dan tidak pernah ditampilkan ke browser.">
                <div class="grid gap-4 lg:grid-cols-2">
                    <ol class="list-decimal space-y-1.5 pl-5 text-sm leading-6 text-[var(--ui-fg-muted)]">
                        <li>Jalankan helper di komputer ini: <code class="rounded bg-[var(--ui-surface-soft)] px-1.5 py-0.5 font-mono text-xs">ARKASBridge.exe --command siplah-login --server "{{ rtrim(url('/'), '/') }}"</code></li>
                        <li>Masuk ke akun SiPLah di jendela resmi yang terbuka.</li>
                        <li>Sesudah login, helper menampilkan kode pendek. Masukkan kode itu untuk menghubungkan akun ke pengguna Anda.</li>
                    </ol>
                    <div class="space-y-3">
                        <form method="POST" action="{{ route('siplah.claim') }}" class="flex flex-wrap items-end gap-2">
                            @csrf
                            <div class="min-w-48 flex-1">
                                <label class="ui-field-label block text-xs font-semibold" for="claim-code">Kode dari helper (berlaku 10 menit, sekali pakai)</label>
                                <input id="claim-code" name="code" value="{{ old('code') }}" placeholder="ABCD-EFGH" autocomplete="off" class="select ui-select mt-1 w-full font-mono uppercase">
                            </div>
                            <x-ui.button type="submit" icon="lock">Hubungkan dengan Kode</x-ui.button>
                        </form>
                        <form method="POST" action="{{ route('siplah.connect') }}" class="flex flex-wrap items-center gap-2 border-t border-[var(--ui-line)] pt-3">
                            @csrf
                            <p class="text-xs text-[var(--ui-fg-muted)]">Cara lama: buat kode penghubung dari aplikasi ini.</p>
                            <x-ui.button type="submit" variant="secondary">Buat Kode Penghubung</x-ui.button>
                        </form>
                    </div>
                </div>
            </x-ui.form-section>
        @else
            <x-ui.alert type="info">Peran Anda hanya dapat melihat salinan pesanan dan dokumen SiPLah yang sudah tersimpan. Aksi menghubungkan akun, menarik pesanan, dan menautkan transaksi membutuhkan peran operator atau administrator.</x-ui.alert>
        @endif

        <section class="overflow-hidden rounded-2xl [&_td]:!py-1.5 [&_th]:!py-2 border border-[var(--ui-line)] bg-[var(--ui-surface-base)] shadow">
            <div class="border-b border-[var(--ui-line)] px-4 py-2.5">
                <form method="GET" action="{{ route('siplah.index') }}" class="flex flex-wrap items-end gap-2">
                    <div class="min-w-40 flex-1">
                        <label class="ui-field-label block text-xs font-semibold" for="filter-q">Cari pesanan</label>
                        <input id="filter-q" type="search" name="q" value="{{ $q }}" placeholder="Nomor pesanan atau penyedia"
                            class="select ui-select mt-1 w-full">
                    </div>
                    <div>
                        <label class="ui-field-label block text-xs font-semibold" for="filter-periode">Periode</label>
                        <select id="filter-periode" name="periode" class="select ui-select mt-1">
                            <option value="" @selected($periode === '')>Semua periode</option>
                            <option value="bulan-ini" @selected($periode === 'bulan-ini')>Bulan ini</option>
                            <option value="triwulan-ini" @selected($periode === 'triwulan-ini')>Triwulan ini</option>
                            <option value="semester-ini" @selected($periode === 'semester-ini')>Semester ini</option>
                            <option value="tahun-ini" @selected($periode === 'tahun-ini')>Tahun ini</option>
                        </select>
                    </div>
                    <div>
                        <label class="ui-field-label block text-xs font-semibold" for="filter-date-from">Dari</label>
                        <input id="filter-date-from" type="date" name="date_from" value="{{ $dateFrom }}" class="select ui-select mt-1">
                    </div>
                    <div>
                        <label class="ui-field-label block text-xs font-semibold" for="filter-date-to">Sampai</label>
                        <input id="filter-date-to" type="date" name="date_to" value="{{ $dateTo }}" class="select ui-select mt-1">
                    </div>
                    <div>
                        <label class="ui-field-label block text-xs font-semibold" for="filter-status">Status</label>
                        <select id="filter-status" name="status" class="select ui-select mt-1">
                            <option value="">Semua status</option>
                            @foreach ($statusOptions as $key => $label)
                                <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="ui-field-label block text-xs font-semibold" for="filter-linked">Tautan</label>
                        <select id="filter-linked" name="linked" class="select ui-select mt-1">
                            <option value="" @selected($linked === '')>Semua</option>
                            <option value="tertaut" @selected($linked === 'tertaut')>Sudah tertaut</option>
                            <option value="belum" @selected($linked === 'belum')>Belum tertaut</option>
                            <option value="penyedia-kosong" @selected($linked === 'penyedia-kosong')>Penyedia kosong</option>
                        </select>
                    </div>
                    <div class="flex gap-2">
                        <x-ui.button type="submit" variant="secondary" icon="search">Terapkan</x-ui.button>
                        @if ($q !== '' || $status !== '' || $linked !== '' || $periode !== '' || $dateFrom !== '' || $dateTo !== '')
                            <x-ui.button variant="secondary" :href="route('siplah.index')">Reset</x-ui.button>
                        @endif
                    </div>
                </form>
                <p class="mt-2 text-xs text-[var(--ui-fg-muted)]">
                    Menampilkan <strong class="text-[var(--ui-fg-strong)]">{{ number_format($filteredCount, 0, ',', '.') }} pesanan</strong>
                    senilai <strong class="text-[var(--ui-fg-strong)]">Rp {{ number_format($filteredTotal, 0, ',', '.') }}</strong>
                    @if ($dateFrom !== '' || $dateTo !== '')
                        pada periode {{ $dateFrom !== '' ? \Illuminate\Support\Carbon::parse($dateFrom)->translatedFormat('d M Y') : '…' }} – {{ $dateTo !== '' ? \Illuminate\Support\Carbon::parse($dateTo)->translatedFormat('d M Y') : '…' }}
                    @endif
                </p>
            </div>

            <x-ui.table min-width="920px">
                <thead>
                    <tr>
                        <th class="whitespace-nowrap">No Pesanan</th>
                        <th class="whitespace-nowrap">Tanggal</th>
                        <th>Penyedia</th>
                        <th class="whitespace-nowrap">Status</th>
                        <th class="whitespace-nowrap text-right">Total</th>
                        <th class="whitespace-nowrap">Tautan</th>
                        <th class="w-28 whitespace-nowrap text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($orders as $order)
                        <tr>
                            <td class="align-top">
                                <a href="{{ route('siplah.show', ['orderId' => $order->id]) }}" class="font-mono text-xs font-semibold text-[var(--theme-content-accent)] hover:underline">{{ $order->order_no }}</a>
                            </td>
                            <td class="whitespace-nowrap align-top text-[13px]">{{ $order->order_date?->translatedFormat('d M Y') ?: '-' }}</td>
                            <td class="align-top text-[13px]">
                                <span class="block max-w-56 truncate font-medium" title="{{ $order->merchant_name }}">{{ $order->merchant_name ?: '-' }}</span>
                                @if ($order->marketplace_name)
                                    <span class="mt-0.5 block text-xs text-[var(--ui-fg-muted)]">{{ $order->marketplace_name }}</span>
                                @endif
                            </td>
                            <td class="align-top text-[13px]">
                                <span class="inline-flex whitespace-nowrap rounded-full bg-[var(--ui-surface-soft)] px-2.5 py-1 text-[11px] font-semibold">{{ $order->status_label ?: ($order->status_key ?: '-') }}</span>
                            </td>
                            <td class="whitespace-nowrap text-right align-top text-[13px] font-semibold tabular-nums">Rp {{ number_format((float) $order->total_price, 0, ',', '.') }}</td>
                            <td class="whitespace-nowrap align-top text-xs">
                                @if ($order->linked_transaction_id)
                                    <a href="{{ route('transactions.show', $order->linked_transaction_id) }}" class="font-semibold text-teal-700 underline decoration-teal-300 underline-offset-2 hover:text-teal-900" title="Buka transaksi tertaut">Tertaut ke transaksi #{{ $order->linked_transaction_id }} ↗</a>
                                @else
                                    <span class="font-medium text-slate-600 dark:text-slate-300">Belum ditautkan</span>
                                @endif
                            </td>
                            <td class="align-top text-center">
                                <div class="flex flex-nowrap justify-center gap-1.5">
                                    <x-ui.button variant="secondary" :href="route('siplah.show', ['orderId' => $order->id])">Rincian</x-ui.button>
                                    @if ($canManage && ! $order->linked_transaction_id)
                                        <form method="POST" action="{{ route('siplah.destroy-order', ['orderId' => $order->id]) }}"
                                            data-confirm="Hapus pesanan {{ $order->order_no }} beserta dokumen ter-cache-nya dari salinan lokal? Data di SiPLah tidak terpengaruh dan pesanan dapat ditarik lagi.">
                                            @csrf
                                            <x-ui.button type="submit" variant="danger" class="!bg-rose-50 !text-rose-700 dark:!bg-rose-950">Hapus</x-ui.button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty-cell">
                                <p class="font-semibold text-[var(--ui-fg-strong)]">Belum ada pesanan SiPLah tersimpan.</p>
                                <p class="mt-1 text-base text-[var(--ui-fg-muted)]">
                                    @if ($connected && $canManage)
                                        Gunakan formulir Tarik Pesanan di atas untuk mengambil daftar pesanan dari akun SiPLah.
                                    @elseif ($canManage)
                                        Hubungkan akun SiPLah lalu tarik pesanan untuk mulai mengisi salinan lokal.
                                    @else
                                        Operator atau administrator belum menarik pesanan SiPLah untuk sekolah ini.
                                    @endif
                                </p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </x-ui.table>

            @if ($orders->hasPages())
                <x-ui.server-pagination :paginator="$orders" noun="pesanan" />
            @endif
        </section>
    </div>
</x-layouts.tailwind-app>
