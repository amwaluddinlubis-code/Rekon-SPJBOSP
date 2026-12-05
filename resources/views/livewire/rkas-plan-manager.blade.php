<div class="space-y-6">
    @if (session('success'))
        <x-ui.alert type="success">{{ session('success') }}</x-ui.alert>
    @endif
    @if (session('error'))
        <x-ui.alert type="error">{{ session('error') }}</x-ui.alert>
    @endif

    <x-ui.form-section
        :title="$editingId ? 'Ubah Rencana RKAS' : 'Buat Rencana RKAS Baru'"
        description="Pagu ditetapkan manual per tahun target + sumber dana dan wajib habis dibagi 4, karena akumulasi belanja tiap triwulan harus tepat sama (ketentuan dinas). Rencana tersimpan sebagai draf milik Rekon dan tidak mengubah data ARKAS.">
        <form wire:submit="save" class="space-y-4">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.field label="Tahun Target + Sumber Dana" required :error="$errors->first('fiscalYearId')" hint="Tahun anggaran berikutnya yang direncanakan.">
                    <x-ui.select wire:model.live="fiscalYearId" :disabled="$editingId !== null">
                        @foreach ($years as $year)
                            <option value="{{ $year->id }}">{{ $year->year }} · {{ $year->fund_source }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Total Pagu" required :error="$errors->first('pagu')" hint="Wajib habis dibagi 4. Target per triwulan = Pagu/4.">
                    <x-ui.input wire:model="pagu" inputmode="numeric" placeholder="mis. 276.390.000" required />
                </x-ui.field>
                <x-ui.field label="Faktor Kenaikan Harga (%)" :error="$errors->first('priceIncreasePercent')" hint="Diterapkan ke harga tahun lalu saat rekomendasi disalin.">
                    <x-ui.input type="number" wire:model="priceIncreasePercent" min="0" max="100" step="0.01" />
                </x-ui.field>
                <x-ui.field label="Judul Rencana" :error="$errors->first('title')">
                    <x-ui.input wire:model="title" placeholder="mis. Rencana RKAS 2027 — BOS Reguler" maxlength="255" />
                </x-ui.field>
                <x-ui.field label="Catatan" :error="$errors->first('notes')" class="sm:col-span-2">
                    <x-ui.textarea wire:model="notes" rows="2" maxlength="2000" placeholder="Catatan operator (opsional)" />
                </x-ui.field>
            </div>
            <div class="flex flex-wrap gap-2">
                <x-ui.button type="submit">{{ $editingId ? 'Simpan Perubahan' : 'Buat Rencana' }}</x-ui.button>
                @if ($editingId)
                    <x-ui.button type="button" variant="secondary" wire:click="cancel">Batal Ubah</x-ui.button>
                @endif
            </div>
        </form>
    </x-ui.form-section>

    <x-ui.form-section
        title="Daftar Rencana"
        description="Rencana pada tahun target + sumber dana terpilih. Rencana final terkunci; perubahan hanya lewat buka kembali yang tercatat audit.">
        <div class="divide-y divide-[var(--ui-line)] rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)]">
            @forelse ($plans as $plan)
                <div wire:key="rkas-plan-{{ $plan->id }}" class="flex flex-wrap items-start justify-between gap-3 px-4 py-3">
                    <div class="min-w-0">
                        <p class="flex flex-wrap items-center gap-2 font-bold text-[var(--ui-fg-strong)]">
                            {{ $plan->title ?: 'Rencana tanpa judul' }}
                            <x-ui.status-badge :status="$plan->status" :label="$plan->isFinal() ? 'Final' : 'Draf'" />
                        </p>
                        <p class="mt-1 text-sm text-[var(--ui-fg-muted)]">
                            Pagu {{ \App\Support\SpjDisplay::rupiah((float) $plan->pagu) }}
                            · Target per triwulan {{ \App\Support\SpjDisplay::rupiah($plan->quarterTarget()) }}
                            · Kenaikan harga {{ rtrim(rtrim(number_format((float) $plan->price_increase_percent, 2, ',', '.'), '0'), ',') }}%
                            · {{ $plan->items_count }} item
                            @if ($plan->items_count > 0)
                                · Nilai item {{ \App\Support\SpjDisplay::rupiah($plan->items->sum(fn ($item) => $item->totalAmount())) }}
                                @php($zeroAbsorption = $plan->items->filter(fn ($item) => $item->isZeroAbsorption())->count())
                                @if ($zeroAbsorption > 0)
                                    · <span class="font-semibold text-[var(--ui-warning-fg,var(--ui-fg-strong))]">{{ $zeroAbsorption }} item serapan 0% tahun lalu</span>
                                @endif
                            @endif
                        </p>
                        @if ($plan->notes)
                            <p class="mt-1 text-sm text-[var(--ui-fg-muted)]">{{ $plan->notes }}</p>
                        @endif
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <x-ui.button type="button" wire:click="openEditor({{ $plan->id }})">Buka Editor</x-ui.button>
                        <x-ui.button :href="route('rkas-plan.excel', $plan->id)" variant="secondary">Unduh Excel</x-ui.button>
                        @if ($plan->isDraft())
                            <x-ui.button type="button" variant="secondary" wire:click="copyRecommendation({{ $plan->id }})" wire:confirm="Salin rekomendasi item dari tahun sebelumnya? Item tahun lalu yang sudah tersalin akan diganti; item manual tidak disentuh.">
                                Salin dari tahun {{ $plan->baseFiscalYear?->year ?? 'sebelumnya' }}
                            </x-ui.button>
                            @if ($plan->items->contains(fn ($item) => $item->source === 'tahun_lalu'))
                                <x-ui.button type="button" variant="secondary" wire:click="startIncrease({{ $plan->id }})">Faktor Kenaikan</x-ui.button>
                            @endif
                            <x-ui.button type="button" variant="secondary" wire:click="edit({{ $plan->id }})">Ubah</x-ui.button>
                            <x-ui.button type="button" variant="secondary" wire:click="finalize({{ $plan->id }})">Finalkan</x-ui.button>
                            <x-ui.button type="button" variant="danger" wire:click="delete({{ $plan->id }})" wire:confirm="Hapus rencana ini beserta itemnya?">Hapus</x-ui.button>
                        @else
                            <x-ui.button type="button" variant="secondary" wire:click="reopen({{ $plan->id }})">Buka Kembali</x-ui.button>
                        @endif
                    </div>
                </div>
            @empty
                <p class="px-4 py-6 text-sm text-[var(--ui-fg-muted)]">Belum ada rencana untuk tahun target + sumber dana ini. Buat rencana baru lewat formulir di atas.</p>
            @endforelse
        </div>
    </x-ui.form-section>

    @if ($editorPlanId)
        <livewire:rkas-plan-editor :plan-id="$editorPlanId" :key="'rkas-plan-editor-' . $editorPlanId" />
    @endif

    @if ($increasePlan)
        <x-ui.form-section
            title="Faktor Kenaikan Harga — {{ $increasePlan->title ?: 'Rencana tanpa judul' }}"
            description="Diterapkan hanya ke item hasil salinan tahun lalu (dihitung ulang dari harga tahun lalu, dibulatkan ke rupiah penuh). Item manual tidak berubah.">
            <div class="space-y-4">
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-ui.field label="Faktor Kenaikan (%)" required :error="$errors->first('increasePercent')">
                        <x-ui.input type="number" wire:model="increasePercent" min="0" max="100" step="0.01" />
                    </x-ui.field>
                    @if ($increasePreview)
                        <div class="text-sm text-[var(--ui-fg-muted)]">
                            <p>Pratinjau {{ $increasePreview['items'] }} item tahun lalu:</p>
                            <p class="mt-1">Total sebelum: <span class="font-semibold text-[var(--ui-fg-strong)]">{{ \App\Support\SpjDisplay::rupiah($increasePreview['before']) }}</span></p>
                            <p>Total sesudah: <span class="font-semibold text-[var(--ui-fg-strong)]">{{ \App\Support\SpjDisplay::rupiah($increasePreview['after']) }}</span></p>
                        </div>
                    @endif
                </div>
                <div class="flex flex-wrap gap-2">
                    <x-ui.button type="button" variant="secondary" wire:click="previewIncrease">Pratinjau</x-ui.button>
                    <x-ui.button type="button" wire:click="applyIncrease">Terapkan</x-ui.button>
                    <x-ui.button type="button" variant="secondary" wire:click="cancelIncrease">Batal</x-ui.button>
                </div>
            </div>
        </x-ui.form-section>
    @endif
</div>
