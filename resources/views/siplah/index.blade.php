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

    <div class="space-y-4">
        <x-page-header
            title="Integrasi SiPLah"
            subtitle="Tarik pesanan dari akun SiPLah yang terhubung, simpan salinannya untuk dibuka saat offline, lalu tautkan ke transaksi BKU/ARKAS yang sudah ada."
            kicker="Data & Integrasi"
            icon="sync"
        >
            <div class="grid divide-y divide-[var(--ui-line)] sm:grid-cols-3 xl:grid-cols-6 sm:divide-x sm:divide-y-0">
                <x-stat-item
                    label="Akun SiPLah"
                    :value="$statusBadge['label']"
                    :hint="$connected ? ($accountName ?: 'Sesi aktif di server') : 'Hubungkan lewat helper resmi di komputer ini'"
                    :value-class="$connected ? 'text-emerald-700' : ($session?->status === 'EXPIRED' ? 'text-rose-700' : 'text-amber-700')"
                    icon="lock"
                    :icon-class="$connected ? 'text-emerald-700' : ($session?->status === 'EXPIRED' ? 'text-rose-700' : 'text-amber-700')"
                />
                <x-stat-item
                    label="Pesanan Tersimpan"
                    :value="number_format($totalOrders, 0, ',', '.')"
                    hint="Salinan lokal sekolah aktif"
                    icon="document"
                    icon-class="text-sky-700"
                />
                <x-stat-item
                    label="Dokumen Offline"
                    :value="number_format($cachedDocuments, 0, ',', '.')"
                    hint="Berkas PDF/gambar tersimpan"
                    icon="archive"
                    icon-class="text-emerald-700"
                />
                <x-stat-item
                    label="Nilai Pesanan"
                    value="Rp {{ number_format($totalValue, 0, ',', '.') }}"
                    hint="Total salinan lokal"
                    icon="document"
                    icon-class="text-sky-700"
                />
                <x-stat-item
                    label="Tertaut"
                    :value="number_format($linkedOrders, 0, ',', '.').' / '.number_format($totalOrders, 0, ',', '.')"
                    :hint="$missingMerchant > 0 ? $missingMerchant.' penyedia belum terisi' : 'Semua penyedia terisi'"
                    icon="check"
                    :icon-class="$missingMerchant > 0 ? 'text-amber-700' : 'text-emerald-700'"
                />
                <x-stat-item
                    label="Tarik Terakhir"
                    :value="$lastSyncedAt ? $lastSyncedAt->translatedFormat('d M Y H:i') : '-'"
                    hint="Waktu penarikan terakhir"
                    icon="clock"
                    icon-class="text-[var(--ui-fg-muted)]"
                />
            </div>
        </x-page-header>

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

        @if ($canManage)
            <section class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)] lg:items-start">
                <x-ui.form-section title="Akun SiPLah" description="Koneksi memakai halaman login resmi SiPLah melalui helper lokal; cookie sesi disimpan terenkripsi di server dan tidak pernah ditampilkan ke browser.">
                    @if ($connected)
                        <div class="space-y-4">
                            <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-soft)] p-4">
                                <div class="min-w-0">
                                    <p class="text-sm font-bold text-[var(--ui-fg-strong)]">{{ $accountName ?: 'Akun SiPLah terhubung' }}</p>
                                    @if ($accountEmail)
                                        <p class="mt-0.5 truncate text-xs text-[var(--ui-fg-muted)]">{{ $accountEmail }}</p>
                                    @endif
                                    <p class="mt-1 text-xs text-[var(--ui-fg-muted)]">Terhubung {{ $session?->connected_at?->translatedFormat('d F Y H:i') ?: '-' }}</p>
                                </div>
                                <span class="rounded-full px-2.5 py-1 text-xs font-bold {{ $statusBadge['class'] }}">{{ $statusBadge['label'] }}</span>
                            </div>
                            <form method="POST" action="{{ route('siplah.disconnect') }}"
                                data-confirm="Putuskan akun SiPLah dari sesi ini? Salinan pesanan dan dokumen yang sudah tersimpan tetap tersedia.">
                                @csrf
                                <x-ui.button type="submit" variant="secondary">Putuskan Akun SiPLah</x-ui.button>
                            </form>
                        </div>
                    @else
                        <div class="space-y-4">
                            <ol class="list-decimal space-y-2 pl-5 text-sm leading-6 text-[var(--ui-fg-muted)]">
                                <li>Jalankan helper di komputer ini: <code class="rounded bg-[var(--ui-surface-soft)] px-1.5 py-0.5 font-mono text-xs">ARKASBridge.exe --command siplah-login --server "{{ rtrim(url('/'), '/') }}"</code></li>
                                <li>Masuk ke akun SiPLah di jendela resmi yang terbuka.</li>
                                <li>Sesudah login, helper menampilkan kode pendek. Masukkan kode itu di bawah ini untuk menghubungkan akun ke pengguna Anda.</li>
                            </ol>
                            <form method="POST" action="{{ route('siplah.claim') }}" class="space-y-4">
                                @csrf
                                <x-ui.field label="Kode dari helper" for="claim-code" hint="Delapan karakter yang ditampilkan jendela helper, misalnya ABCD-EFGH. Kode berlaku 10 menit sejak tampil dan hanya dapat dipakai sekali.">
                                    <x-ui.input id="claim-code" name="code" :value="old('code')" placeholder="ABCD-EFGH" autocomplete="off" class="font-mono uppercase" />
                                </x-ui.field>
                                <div class="ui-form-actions">
                                    <x-ui.button type="submit" icon="lock">Hubungkan dengan Kode</x-ui.button>
                                </div>
                            </form>
                            <form method="POST" action="{{ route('siplah.connect') }}" class="border-t border-[var(--ui-line)] pt-4">
                                @csrf
                                <p class="mb-3 text-xs leading-5 text-[var(--ui-fg-muted)]">Cara lama: buat kode penghubung dari aplikasi ini, lalu jalankan perintah berkode yang ditampilkan.</p>
                                <x-ui.button type="submit" variant="secondary">Buat Kode Penghubung</x-ui.button>
                            </form>
                        </div>
                    @endif
                </x-ui.form-section>

                <x-ui.form-section title="Tarik Pesanan" description="Menarik daftar pesanan dari API resmi SiPLah memakai sesi akun yang terhubung. Data yang sudah tersimpan tidak dihapus bila tidak muncul dalam filter.">
                    <form method="POST" action="{{ route('siplah.pull') }}" class="space-y-3">
                        @csrf
                        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            <x-ui.field label="Kata kunci" for="pull-q" hint="Nomor pesanan atau nama penyedia (opsional).">
                                <x-ui.input id="pull-q" name="q" :value="old('q', $q)" placeholder="Cari pesanan" />
                            </x-ui.field>
                            <x-ui.field label="Status" for="pull-status">
                                <x-ui.select id="pull-status" name="status">
                                    <option value="">Semua status</option>
                                    @foreach ($statusOptions as $key => $label)
                                        <option value="{{ $key }}" @selected(old('status', $status) === $key)>{{ $label }}</option>
                                    @endforeach
                                </x-ui.select>
                            </x-ui.field>
                            <x-ui.field label="Tanggal dari" for="pull-date-from">
                                <x-ui.input id="pull-date-from" type="date" name="date_from" :value="old('date_from', $dateFrom)" />
                            </x-ui.field>
                            <x-ui.field label="Tanggal sampai" for="pull-date-to">
                                <x-ui.input id="pull-date-to" type="date" name="date_to" :value="old('date_to', $dateTo)" />
                            </x-ui.field>
                        </div>
                        @if ($connected)
                            <div class="ui-form-actions">
                                <x-ui.button type="submit" icon="sync">Tarik Pesanan SiPLah</x-ui.button>
                            </div>
                        @else
                            <x-ui.alert type="info">Hubungkan akun SiPLah terlebih dahulu untuk menarik pesanan.</x-ui.alert>
                        @endif
                    </form>
                </x-ui.form-section>
            </section>
        @else
            <x-ui.alert type="info">Peran Anda hanya dapat melihat salinan pesanan dan dokumen SiPLah yang sudah tersimpan. Aksi menghubungkan akun, menarik pesanan, dan menautkan transaksi membutuhkan peran operator atau administrator.</x-ui.alert>
        @endif

        @if ($canManage && $totalOrders > 0)
            <details class="rounded-2xl border border-rose-200 bg-rose-50/60 px-4 py-3 dark:border-rose-900 dark:bg-rose-950/30">
                <summary class="cursor-pointer text-sm font-bold text-rose-800 dark:text-rose-200">Hapus Data Tarikan SiPLah</summary>
                <div class="mt-3 flex flex-wrap items-center gap-3">
                    <p class="min-w-64 flex-1 text-xs leading-5 text-[var(--ui-fg-muted)]">Menghapus salinan lokal pesanan dan dokumen ter-cache sekolah aktif, misalnya sesudah menarik dari akun yang salah. Koneksi akun tidak diputuskan, data di SiPLah tidak terpengaruh, dan pesanan yang sudah tertaut ke transaksi SPJ dipertahankan.</p>
                    <form method="POST" action="{{ route('siplah.destroy-data') }}"
                        data-confirm="Hapus semua data tarikan SiPLah sekolah ini dari salinan lokal? Pesanan yang belum tertaut beserta dokumen ter-cache-nya akan dihapus permanen dari aplikasi ini.">
                        @csrf
                        <x-ui.button type="submit" variant="danger">Hapus Semua Data Tarikan</x-ui.button>
                    </form>
                </div>
            </details>
        @endif

        <section class="overflow-hidden rounded-2xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] shadow">
            <div class="border-b border-[var(--ui-line)] px-4 py-3">
                <form method="GET" action="{{ route('siplah.index') }}" class="flex flex-wrap items-end gap-2">
                    <div class="min-w-48 flex-1">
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
                                <span class="font-medium">{{ $order->merchant_name ?: '-' }}</span>
                                @if ($order->marketplace_name)
                                    <span class="mt-0.5 block text-xs text-[var(--ui-fg-muted)]">{{ $order->marketplace_name }}</span>
                                @endif
                            </td>
                            <td class="align-top text-[13px]">
                                <span class="inline-flex rounded-full bg-[var(--ui-surface-soft)] px-2.5 py-1 text-xs font-semibold">{{ $order->status_label ?: ($order->status_key ?: '-') }}</span>
                            </td>
                            <td class="whitespace-nowrap text-right align-top text-[13px] font-semibold tabular-nums">Rp {{ number_format((float) $order->total_price, 0, ',', '.') }}</td>
                            <td class="whitespace-nowrap align-top text-xs">
                                @if ($order->linked_transaction_id)
                                    <span class="font-semibold text-emerald-700">Tertaut ke transaksi #{{ $order->linked_transaction_id }}</span>
                                @else
                                    <span class="text-[var(--ui-fg-muted)]">Belum ditautkan</span>
                                @endif
                            </td>
                            <td class="align-top text-center">
                                <div class="flex flex-wrap justify-center gap-2">
                                    <x-ui.button variant="secondary" :href="route('siplah.show', ['orderId' => $order->id])">Rincian</x-ui.button>
                                    @if ($canManage && ! $order->linked_transaction_id)
                                        <form method="POST" action="{{ route('siplah.destroy-order', ['orderId' => $order->id]) }}"
                                            data-confirm="Hapus pesanan {{ $order->order_no }} beserta dokumen ter-cache-nya dari salinan lokal? Data di SiPLah tidak terpengaruh dan pesanan dapat ditarik lagi.">
                                            @csrf
                                            <x-ui.button type="submit" variant="danger">Hapus</x-ui.button>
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
