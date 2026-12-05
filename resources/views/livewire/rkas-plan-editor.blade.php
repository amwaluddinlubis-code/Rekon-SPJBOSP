<div class="space-y-6">
    @if (session('success'))
        <x-ui.alert type="success">{{ session('success') }}</x-ui.alert>
    @endif
    @if (session('error'))
        <x-ui.alert type="error">{{ session('error') }}</x-ui.alert>
    @endif

    @if ($plan === null)
        <x-ui.alert type="error">Rencana tidak ditemukan.</x-ui.alert>
    @else
        @php($monthNames = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'])
        @php($quarterNames = [1 => 'Triwulan I', 2 => 'Triwulan II', 3 => 'Triwulan III', 4 => 'Triwulan IV'])
        @php($toneFor = fn (string $status): string => $status === 'pas' ? 'text-emerald-700' : ($status === 'kelebihan' ? 'text-rose-700' : 'text-amber-700'))
        @php($labelFor = fn (string $status): string => $status === 'pas' ? 'Pas' : ($status === 'kelebihan' ? 'Kelebihan' : 'Kekurangan'))

        <x-ui.form-section
            title="Editor Item — {{ $plan->title ?: 'Rencana tanpa judul' }}"
            description="Edit volume per bulan dan harga satuan langsung pada tabel; perubahan tersimpan saat kursor meninggalkan kolom. Akumulasi tiap triwulan wajib tepat Pagu/4 sebelum rencana dapat difinalkan.">
            <div class="flex flex-wrap items-center gap-2">
                <x-ui.status-badge :status="$plan->status" :label="$plan->isFinal() ? 'Final (terkunci)' : 'Draf'" />
                <span class="text-sm text-[var(--ui-fg-muted)]">
                    Tahun {{ $plan->fiscalYear?->year }} · Pagu {{ \App\Support\SpjDisplay::rupiah((float) $plan->pagu) }}
                    · Target per triwulan {{ \App\Support\SpjDisplay::rupiah($plan->quarterTarget()) }}
                    · {{ $plan->items->count() }} item
                    @if ($rapor !== null && $rapor['items'] > 0)
                        · {{ $rapor['items'] }} item prioritas rapor senilai {{ \App\Support\SpjDisplay::rupiah($rapor['amount']) }} ({{ number_format($rapor['percent'], 2, ',', '.') }}% pagu)
                    @endif
                </span>
                <span class="ml-auto flex flex-wrap gap-2">
                    <x-ui.button :href="route('rkas-plan.excel', $plan->id)" variant="secondary">Unduh Excel</x-ui.button>
                    <x-ui.button type="button" variant="secondary" wire:click="closeEditor">Tutup Editor</x-ui.button>
                </span>
            </div>
        </x-ui.form-section>

        <x-ui.form-section
            title="Akumulasi per Triwulan"
            description="Total berjalan tiap triwulan dibandingkan target Pagu/4. Kelebihan ditandai merah, kekurangan kuning, tepat sama hijau.">
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                @foreach ($summary['quarters'] as $quarter => $row)
                    <div class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-3 py-2">
                        <p class="text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">{{ $quarterNames[$quarter] }}</p>
                        <p class="mt-1 font-bold {{ $toneFor($row['status']) }}">{{ \App\Support\SpjDisplay::rupiah($row['total']) }}</p>
                        <p class="text-xs text-[var(--ui-fg-muted)]">
                            Target {{ \App\Support\SpjDisplay::rupiah($row['target']) }} ·
                            {{ $labelFor($row['status']) }}
                            @if ($row['status'] !== 'pas')
                                {{ \App\Support\SpjDisplay::rupiah(abs($row['difference'])) }}
                            @endif
                        </p>
                    </div>
                @endforeach
                <div class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-3 py-2">
                    <p class="text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">Total Keseluruhan</p>
                    <p class="mt-1 font-bold {{ abs($summary['total'] - $summary['pagu']) <= 0.005 ? 'text-emerald-700' : 'text-amber-700' }}">{{ \App\Support\SpjDisplay::rupiah($summary['total']) }}</p>
                    <p class="text-xs text-[var(--ui-fg-muted)]">Pagu {{ \App\Support\SpjDisplay::rupiah($summary['pagu']) }}</p>
                </div>
            </div>
        </x-ui.form-section>

        <x-ui.form-section
            title="Pohon Item Rencana"
            description="Program → Sub Program → Kegiatan → item. Volume diisi per bulan; jumlah item adalah turunan volume × harga satuan.">
            @if ($plan->items->isEmpty())
                <p class="text-sm text-[var(--ui-fg-muted)]">Rencana belum memiliki item. Salin rekomendasi tahun sebelumnya dari daftar rencana, atau tambah item manual lewat formulir di bawah.</p>
            @else
                @php($allKeys = [])
                @foreach ($tree as $program)
                    @php($allKeys[] = 'p-' . $program['code'])
                    @foreach ($program['subs'] as $sub)
                        @php($allKeys[] = 's-' . $sub['code'])
                        @foreach ($sub['activities'] as $activity)
                            @php($allKeys[] = 'k-' . $activity['code'])
                        @endforeach
                    @endforeach
                @endforeach
                <div class="overflow-x-auto rounded-xl border" style="border-color: var(--ui-line)" wire:loading.class="opacity-60" x-data="{ open: Object.fromEntries(@js($allKeys).map(k => [k, true])) }">
                    <table class="min-w-[1500px] w-full divide-y text-sm" style="border-color: var(--ui-line)" data-pagination="none">
                        <thead style="background: var(--ui-surface-soft)">
                            <tr>
                                <th class="min-w-[280px] px-3 py-1.5 text-left text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">Uraian</th>
                                <th class="px-3 py-1.5 text-left text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">Satuan</th>
                                <th class="px-3 py-1.5 text-right text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">Harga Satuan</th>
                                @foreach ($monthNames as $monthName)
                                    <th class="px-2 py-1.5 text-right text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">{{ $monthName }}</th>
                                @endforeach
                                <th class="px-3 py-1.5 text-right text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">Total Item</th>
                                <th class="px-3 py-1.5 text-left text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y" style="border-color: var(--ui-line)">
                            @foreach ($tree as $program)
                                @php($programTotal = collect($program['subs'])->flatMap(fn ($sub) => collect($sub['activities'])->flatMap(fn ($activity) => $activity['items']))->sum(fn ($item) => $item->totalAmount()))
                                <tr style="background: color-mix(in srgb, var(--theme-accent-soft) 45%, var(--ui-surface-base))">
                                    <td colspan="15" class="px-3 py-1 text-xs">
                                        <button type="button" class="inline-flex items-center gap-2 text-left font-bold" style="color: var(--ui-fg-strong)"
                                            x-on:click="open['p-{{ $program['code'] }}'] = ! open['p-{{ $program['code'] }}']"
                                            x-bind:aria-expanded="open['p-{{ $program['code'] }}'] ? 'true' : 'false'">
                                            <x-ui.icon name="chevron-down" size="xs" x-show="open['p-{{ $program['code'] }}']" />
                                            <x-ui.icon name="chevron-right" size="xs" x-show="! open['p-{{ $program['code'] }}']" />
                                            <span class="font-mono">{{ $program['code'] }}</span><span>· {{ $program['name'] }}</span>
                                        </button>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-1 text-right text-xs font-bold" style="color: var(--theme-content-accent)">{{ \App\Support\SpjDisplay::rupiah($programTotal) }}</td>
                                    <td></td>
                                </tr>
                                @foreach ($program['subs'] as $sub)
                                    @php($subTotal = collect($sub['activities'])->flatMap(fn ($activity) => $activity['items'])->sum(fn ($item) => $item->totalAmount()))
                                    <tr x-show="open['p-{{ $program['code'] }}']" style="background: color-mix(in srgb, var(--theme-accent-soft) 25%, var(--ui-surface-base))">
                                        <td colspan="15" class="px-3 py-1 pl-8 text-xs">
                                            <button type="button" class="inline-flex items-center gap-2 text-left font-semibold" style="color: var(--ui-fg-strong)"
                                                x-on:click="open['s-{{ $sub['code'] }}'] = ! open['s-{{ $sub['code'] }}']"
                                                x-bind:aria-expanded="open['s-{{ $sub['code'] }}'] ? 'true' : 'false'">
                                                <x-ui.icon name="chevron-down" size="xs" x-show="open['s-{{ $sub['code'] }}']" />
                                                <x-ui.icon name="chevron-right" size="xs" x-show="! open['s-{{ $sub['code'] }}']" />
                                                <span class="font-mono">{{ $sub['code'] }}</span><span>· {{ $sub['name'] }}</span>
                                            </button>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-1 text-right text-xs font-semibold" style="color: var(--theme-content-accent)">{{ \App\Support\SpjDisplay::rupiah($subTotal) }}</td>
                                        <td></td>
                                    </tr>
                                    @foreach ($sub['activities'] as $activity)
                                        @php($activityTotal = collect($activity['items'])->sum(fn ($item) => $item->totalAmount()))
                                        <tr x-show="open['p-{{ $program['code'] }}'] && open['s-{{ $sub['code'] }}']">
                                            <td colspan="15" class="px-3 py-1 pl-14 text-xs">
                                                <button type="button" class="inline-flex items-center gap-2 text-left font-medium" style="color: var(--ui-fg-strong)"
                                                    x-on:click="open['k-{{ $activity['code'] }}'] = ! open['k-{{ $activity['code'] }}']"
                                                    x-bind:aria-expanded="open['k-{{ $activity['code'] }}'] ? 'true' : 'false'">
                                                    <x-ui.icon name="chevron-down" size="xs" x-show="open['k-{{ $activity['code'] }}']" />
                                                    <x-ui.icon name="chevron-right" size="xs" x-show="! open['k-{{ $activity['code'] }}']" />
                                                    <span class="font-mono">{{ $activity['code'] }}</span><span>· {{ $activity['name'] }}</span>
                                                </button>
                                            </td>
                                            <td class="whitespace-nowrap px-3 py-1 text-right text-xs font-medium" style="color: var(--theme-content-accent)">{{ \App\Support\SpjDisplay::rupiah($activityTotal) }}</td>
                                            <td></td>
                                        </tr>
                                        @foreach ($activity['items'] as $item)
                                            <tr x-show="open['p-{{ $program['code'] }}'] && open['s-{{ $sub['code'] }}'] && open['k-{{ $activity['code'] }}']" wire:key="rkas-plan-item-{{ $item->id }}">
                                                <td class="px-3 py-1.5 pl-20">
                                                    <p class="font-medium text-[var(--ui-fg-strong)]">
                                                        {{ $item->description }}
                                                        @if ($item->priority_flag) <x-ui.badge>Prioritas Rapor</x-ui.badge> @endif
                                                    </p>
                                                    <p class="text-xs text-[var(--ui-fg-muted)]">
                                                        <span class="font-mono">{{ $item->account_code }}</span>
                                                        @if ($item->account_name) · {{ $item->account_name }} @endif
                                                        @if ($item->source === 'manual') · <span class="font-semibold">manual</span> @endif
                                                        @if ($item->source === 'rapor') · <span class="font-semibold">dari rapor</span> @endif
                                                        @if ($item->isZeroAbsorption()) · <span class="font-semibold text-amber-700">serapan 0% tahun lalu</span> @endif
                                                    </p>
                                                </td>
                                                <td class="px-3 py-1.5 text-xs">{{ $item->unit }}</td>
                                                <td class="px-2 py-1.5">
                                                    <x-ui.input wire:model.blur="prices.{{ $item->id }}" inputmode="numeric" class="w-32 text-right" :disabled="$plan->isFinal()" aria-label="Harga satuan {{ $item->description }}" />
                                                </td>
                                                @for ($month = 1; $month <= 12; $month++)
                                                    <td class="px-1 py-1.5">
                                                        <x-ui.input wire:model.blur="volumes.{{ $item->id }}.{{ $month }}" inputmode="decimal" class="w-16 text-right" :disabled="$plan->isFinal()" aria-label="Volume {{ $monthNames[$month - 1] }} {{ $item->description }}" />
                                                    </td>
                                                @endfor
                                                <td class="whitespace-nowrap px-3 py-1.5 text-right text-xs font-semibold">{{ \App\Support\SpjDisplay::rupiah($item->totalAmount()) }}</td>
                                                <td class="px-3 py-1.5">
                                                    @if ($plan->isDraft())
                                                        <span class="flex flex-wrap gap-1">
                                                            <x-ui.button type="button" variant="secondary" wire:click="togglePriority({{ $item->id }})">{{ $item->priority_flag ? 'Hapus Penanda' : 'Tandai Prioritas' }}</x-ui.button>
                                                            <x-ui.button type="button" variant="danger" wire:click="deleteItem({{ $item->id }})" wire:confirm="Hapus item &quot;{{ $item->description }}&quot; dari rencana?">Hapus</x-ui.button>
                                                        </span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    @endforeach
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-ui.form-section>

        @if ($plan->isDraft())
            <x-ui.form-section
                title="Tambah Item Manual"
                description="Kegiatan dan rekening dipilih dari master tahun sebelumnya; uraian, satuan, harga, dan volume per bulan diisi bebas.">
                @if ($master['activities'] === [] || $master['accounts'] === [])
                    <p class="text-sm text-[var(--ui-fg-muted)]">Master kegiatan/rekening tahun sebelumnya belum tersedia untuk rencana ini. Salin rekomendasi tahun sebelumnya terlebih dahulu agar master terisi.</p>
                @else
                    <form wire:submit="addItem" class="space-y-4">
                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-ui.field label="Kegiatan" required :error="$errors->first('newActivityCode')">
                                <x-ui.select wire:model="newActivityCode">
                                    <option value="">— Pilih kegiatan —</option>
                                    @foreach ($master['activities'] as $activity)
                                        <option value="{{ $activity['code'] }}">{{ $activity['code'] }} · {{ $activity['name'] }}</option>
                                    @endforeach
                                </x-ui.select>
                            </x-ui.field>
                            <x-ui.field label="Rekening" required :error="$errors->first('newAccountCode')">
                                <x-ui.select wire:model="newAccountCode">
                                    <option value="">— Pilih rekening —</option>
                                    @foreach ($master['accounts'] as $account)
                                        <option value="{{ $account['code'] }}">{{ $account['code'] }}{{ $account['name'] ? ' · ' . $account['name'] : '' }}</option>
                                    @endforeach
                                </x-ui.select>
                            </x-ui.field>
                            <x-ui.field label="Uraian Item" required :error="$errors->first('newDescription')">
                                <x-ui.input wire:model="newDescription" maxlength="255" placeholder="mis. Kertas HVS A4" />
                            </x-ui.field>
                            <x-ui.field label="Satuan" required :error="$errors->first('newUnit')">
                                <x-ui.input wire:model="newUnit" maxlength="40" placeholder="mis. rim" />
                            </x-ui.field>
                            <x-ui.field label="Harga Satuan" required :error="$errors->first('newUnitPrice')">
                                <x-ui.input wire:model="newUnitPrice" inputmode="numeric" placeholder="mis. 55.000" />
                            </x-ui.field>
                        </div>
                        <div>
                            <p class="mb-2 text-sm font-semibold text-[var(--ui-fg-strong)]">Volume per Bulan</p>
                            <div class="grid grid-cols-3 gap-2 sm:grid-cols-4 lg:grid-cols-6">
                                @for ($month = 1; $month <= 12; $month++)
                                    <x-ui.field :label="$monthNames[$month - 1]">
                                        <x-ui.input wire:model="newVolumes.{{ $month }}" inputmode="decimal" class="text-right" placeholder="0" />
                                    </x-ui.field>
                                @endfor
                            </div>
                            @error('newVolumes') <p class="mt-1 text-sm text-rose-700">{{ $message }}</p> @enderror
                        </div>
                        <x-ui.button type="submit">Tambah Item</x-ui.button>
                    </form>
                @endif
            </x-ui.form-section>

            <x-ui.form-section
                title="Prioritas Rapor Pendidikan"
                description="Impor file Excel hasil aplikasi rekomendasi RKT/RKJP/ARKAS (sheet ARKAS). Item draf yang cocok ditandai prioritas; baris yang belum ada di draf menjadi usulan. Penanda hanya rekomendasi — tidak mengubah angka dan tidak memblokir finalisasi.">
                <div class="space-y-4">
                    @if ($rapor !== null && $rapor['items'] > 0)
                        <p class="text-sm font-semibold text-[var(--ui-fg-strong)]">{{ $rapor['items'] }} item prioritas rapor senilai {{ \App\Support\SpjDisplay::rupiah($rapor['amount']) }} ({{ number_format($rapor['percent'], 2, ',', '.') }}% pagu).</p>
                    @else
                        <p class="text-sm text-[var(--ui-fg-muted)]">Belum ada item prioritas rapor pada rencana ini.</p>
                    @endif

                    <form wire:submit="importRapor" class="flex flex-wrap items-end gap-3">
                        <x-ui.field label="File Hasil Aplikasi Rekomendasi (.xlsx)" :error="$errors->first('raporFile')">
                            <x-ui.file-input wire:model="raporFile" accept=".xlsx,.xls" />
                        </x-ui.field>
                        <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="importRapor">Impor &amp; Tandai</x-ui.button>
                        <span wire:loading wire:target="importRapor" class="text-sm text-[var(--ui-fg-muted)]">Membaca file…</span>
                    </form>
                    <p class="text-xs text-[var(--ui-fg-muted)]">Pencocokan memakai kemiripan nama kegiatan dan uraian (file rekomendasi tidak membawa kode kegiatan/rekening). Item yang cocok hanya diberi penanda — volume dan harga tidak berubah. Penanda per item juga dapat diubah manual lewat tombol pada kolom Aksi di tabel.</p>

                    @if ($raporUsulan !== [])
                        <div>
                            <p class="text-sm font-semibold text-[var(--ui-fg-strong)]">Usulan dari Rapor ({{ count($raporUsulan) }} baris belum ada di draf)</p>
                            <p class="mt-1 text-xs text-[var(--ui-fg-muted)]">Tekan Pakai untuk mengisi formulir Tambah Item Manual di atas; kegiatan dan rekening tetap dipilih dari master, harga dan volume dapat disesuaikan sebelum disimpan.</p>
                            <div class="mt-2 overflow-x-auto rounded-xl border" style="border-color: var(--ui-line)">
                                <table class="w-full divide-y text-sm" style="border-color: var(--ui-line)" data-pagination="none">
                                    <thead style="background: var(--ui-surface-soft)">
                                        <tr>
                                            <th class="px-3 py-1.5 text-left text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">Kegiatan ARKAS</th>
                                            <th class="px-3 py-1.5 text-left text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">Uraian</th>
                                            <th class="px-3 py-1.5 text-left text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">Bulan</th>
                                            <th class="px-3 py-1.5 text-right text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">Jumlah</th>
                                            <th class="px-3 py-1.5 text-left text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">Satuan</th>
                                            <th class="px-3 py-1.5 text-right text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">Harga Satuan</th>
                                            <th class="px-3 py-1.5 text-left text-xs font-bold uppercase" style="color: var(--ui-fg-muted)">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y" style="border-color: var(--ui-line)">
                                        @foreach ($raporUsulan as $index => $usulan)
                                            <tr wire:key="rapor-usulan-{{ $index }}">
                                                <td class="px-3 py-1.5 text-xs">{{ $usulan['kegiatan'] ?? '—' }}</td>
                                                <td class="px-3 py-1.5 font-medium text-[var(--ui-fg-strong)]">{{ $usulan['uraian'] }}</td>
                                                <td class="px-3 py-1.5 text-xs">{{ $usulan['bulan'] ?? '—' }}</td>
                                                <td class="px-3 py-1.5 text-right text-xs">{{ $usulan['jumlah'] !== null ? rtrim(rtrim(number_format($usulan['jumlah'], 2, ',', '.'), '0'), ',') : '—' }}</td>
                                                <td class="px-3 py-1.5 text-xs">{{ $usulan['satuan'] ?? '—' }}</td>
                                                <td class="px-3 py-1.5 text-right text-xs">{{ $usulan['harga'] !== null ? \App\Support\SpjDisplay::rupiah($usulan['harga']) : '—' }}</td>
                                                <td class="px-3 py-1.5">
                                                    <x-ui.button type="button" variant="secondary" wire:click="useUsulan({{ $index }})">Pakai</x-ui.button>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif
                </div>
            </x-ui.form-section>

            <x-ui.form-section
                title="Penyeimbang Triwulan"
                description="Saran pindah/pecah item untuk mencapai akumulasi tepat Pagu/4. Saran hanya pratinjau — perubahan diterapkan sesudah Anda menekan Terapkan, dan tercatat audit.">
                @if ($balanceFrom === null || $balanceTo === null)
                    <p class="text-sm font-semibold text-emerald-700">Semua triwulan sudah tepat sama dengan target Pagu/4.</p>
                @else
                    <div class="space-y-4">
                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-ui.field label="Dari Triwulan (Kelebihan)">
                                <x-ui.select wire:model.live="balanceFrom">
                                    @foreach ($summary['quarters'] as $quarter => $row)
                                        <option value="{{ $quarter }}">{{ $quarterNames[$quarter] }} — {{ $labelFor($row['status']) }}{{ $row['status'] !== 'pas' ? ' ' . \App\Support\SpjDisplay::rupiah(abs($row['difference'])) : '' }}</option>
                                    @endforeach
                                </x-ui.select>
                            </x-ui.field>
                            <x-ui.field label="Ke Triwulan (Kekurangan)">
                                <x-ui.select wire:model.live="balanceTo">
                                    @foreach ($summary['quarters'] as $quarter => $row)
                                        <option value="{{ $quarter }}">{{ $quarterNames[$quarter] }} — {{ $labelFor($row['status']) }}{{ $row['status'] !== 'pas' ? ' ' . \App\Support\SpjDisplay::rupiah(abs($row['difference'])) : '' }}</option>
                                    @endforeach
                                </x-ui.select>
                            </x-ui.field>
                        </div>

                        @if ($largestItems->isNotEmpty())
                            <div>
                                <p class="text-sm font-semibold text-[var(--ui-fg-strong)]">Item terbesar pada {{ $quarterNames[$balanceFrom] }} (kandidat dipindah/dipecah):</p>
                                <ul class="mt-1 list-disc pl-5 text-sm text-[var(--ui-fg-muted)]">
                                    @foreach ($largestItems as $candidate)
                                        <li>{{ $candidate->description }} — {{ \App\Support\SpjDisplay::rupiah($candidate->quarterAmount($balanceFrom)) }} pada triwulan ini</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if ($moveSuggestion)
                            <div class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-4 py-3">
                                <p class="font-semibold text-[var(--ui-fg-strong)]">Saran pindah item utuh</p>
                                <p class="mt-1 text-sm text-[var(--ui-fg-muted)]">
                                    Pindah item "{{ $moveSuggestion['description'] }}" ({{ \App\Support\SpjDisplay::rupiah($moveSuggestion['amount']) }})
                                    dari {{ $quarterNames[$moveSuggestion['from']] }} ke {{ $quarterNames[$moveSuggestion['to']] }}.
                                    Sesudahnya: {{ $quarterNames[$moveSuggestion['from']] }} {{ \App\Support\SpjDisplay::rupiah($moveSuggestion['quarters_after'][$moveSuggestion['from']]) }},
                                    {{ $quarterNames[$moveSuggestion['to']] }} {{ \App\Support\SpjDisplay::rupiah($moveSuggestion['quarters_after'][$moveSuggestion['to']]) }}.
                                </p>
                                <x-ui.button type="button" class="mt-2" wire:click="applyMoveSuggestion" wire:confirm="Terapkan saran pindah item ini?">Terapkan Pindah</x-ui.button>
                            </div>
                        @endif

                        @if ($splitSuggestion)
                            <div class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-4 py-3">
                                <p class="font-semibold text-[var(--ui-fg-strong)]">Saran pecah item</p>
                                <p class="mt-1 text-sm text-[var(--ui-fg-muted)]">
                                    Pecah item "{{ $splitSuggestion['description'] }}": volume {{ number_format($splitSuggestion['volume'], 2, ',', '.') }} {{ $splitSuggestion['unit'] }}
                                    ({{ \App\Support\SpjDisplay::rupiah($splitSuggestion['amount']) }}) dipindah dari {{ $quarterNames[$splitSuggestion['from']] }} ke {{ $quarterNames[$splitSuggestion['to']] }}.
                                    Sesudahnya: {{ $quarterNames[$splitSuggestion['from']] }} {{ \App\Support\SpjDisplay::rupiah($splitSuggestion['quarters_after'][$splitSuggestion['from']]) }},
                                    {{ $quarterNames[$splitSuggestion['to']] }} {{ \App\Support\SpjDisplay::rupiah($splitSuggestion['quarters_after'][$splitSuggestion['to']]) }}.
                                    Total item tidak berubah.
                                </p>
                                <x-ui.button type="button" class="mt-2" wire:click="applySplitSuggestion" wire:confirm="Terapkan saran pecah item ini?">Terapkan Pecah</x-ui.button>
                            </div>
                        @endif

                        @if (! $moveSuggestion && ! $splitSuggestion)
                            <p class="text-sm text-[var(--ui-fg-muted)]">Tidak ada saran otomatis untuk pasangan triwulan ini. Sesuaikan volume item secara manual pada tabel di atas.</p>
                        @endif
                    </div>
                @endif
            </x-ui.form-section>
        @endif

        <x-ui.form-section
            title="Validasi & Finalisasi"
            description="Rencana final terkunci dari perubahan item dan pagu. Buka kembali tercatat audit.">
            <div class="space-y-3">
                @if ($issues !== [])
                    <div>
                        <p class="text-sm font-semibold text-rose-700">Kelengkapan belum lulus:</p>
                        <ul class="mt-1 list-disc pl-5 text-sm text-[var(--ui-fg-muted)]">
                            @foreach ($issues as $issue)
                                <li>{{ $issue }}</li>
                            @endforeach
                        </ul>
                    </div>
                @else
                    <p class="text-sm font-semibold text-emerald-700">Kelengkapan lulus: semua item memiliki rekening, satuan, dan harga; tidak ada triwulan kosong.</p>
                @endif

                @if ($plan->quartersBalanced())
                    <p class="text-sm font-semibold text-emerald-700">Akumulasi keempat triwulan tepat sama dengan target Pagu/4.</p>
                @else
                    <p class="text-sm font-semibold text-amber-700">Akumulasi triwulan belum sama dengan target Pagu/4 — gunakan editor atau penyeimbang di atas.</p>
                @endif

                @if ($juknis !== null)
                    <div>
                        <p class="text-sm font-semibold text-[var(--ui-fg-strong)]">Validasi Juknis (dari pagu)</p>
                        <ul class="mt-1 space-y-1 text-sm">
                            @foreach ($juknis['components'] as $component)
                                <li class="flex flex-wrap items-baseline gap-x-2">
                                    <span class="font-medium text-[var(--ui-fg-strong)]">{{ $component['label'] }}:</span>
                                    <span class="text-[var(--ui-fg-muted)]">{{ \App\Support\SpjDisplay::rupiah($component['amount']) }} ({{ number_format($component['percent'], 2, ',', '.') }}% · {{ $component['direction'] === 'min' ? 'min' : 'maks' }} {{ rtrim(rtrim(number_format($component['limit'], 2, ',', '.'), '0'), ',') }}%)</span>
                                    @if ($component['violated'])
                                        <span class="font-semibold text-rose-700">{{ $component['direction'] === 'min' ? 'Di bawah batas — finalisasi terblokir' : 'Melebihi batas — finalisasi terblokir' }}</span>
                                    @else
                                        <span class="font-semibold text-emerald-700">Sesuai</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        @if ($juknis['unmapped']['items'] > 0)
                            <p class="mt-1 text-sm text-[var(--ui-fg-muted)]">{{ $juknis['unmapped']['items'] }} item di luar tiga komponen juknis ({{ \App\Support\SpjDisplay::rupiah($juknis['unmapped']['amount']) }}) tidak dihitung ke batas mana pun.</p>
                        @endif
                        @if ($juknis['passes'])
                            <p class="mt-1 text-sm font-semibold text-emerald-700">Juknis lulus: ketiga komponen dalam batas.</p>
                        @else
                            <p class="mt-1 text-sm font-semibold text-rose-700">Juknis dilanggar: {{ implode(' ', $juknis['violations']) }} Rencana tidak dapat difinalkan selama pelanggaran ini ada.</p>
                        @endif
                    </div>
                @endif

                <div class="flex flex-wrap gap-2">
                    @if ($plan->isDraft())
                        <x-ui.button type="button" wire:click="finalize" :disabled="! $canFinalize" wire:confirm="Finalkan rencana ini? Rencana final terkunci dari perubahan.">Finalkan Rencana</x-ui.button>
                    @else
                        <x-ui.button type="button" variant="secondary" wire:click="reopen" wire:confirm="Buka kembali rencana final ini menjadi draf?">Buka Kembali</x-ui.button>
                    @endif
                </div>
            </div>
        </x-ui.form-section>
    @endif
</div>
