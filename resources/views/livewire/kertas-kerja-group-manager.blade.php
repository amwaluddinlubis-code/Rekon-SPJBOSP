<div class="space-y-6">
    @if (session('success'))
        <x-ui.alert type="success">{{ session('success') }}</x-ui.alert>
    @endif

    <x-ui.form-section
        :title="$editingId ? 'Ubah Definisi Sub' : 'Tambah Definisi Sub'"
        description="Sub-rincian tampil di Tabel 1 Lembar Kertas Kerja di bawah induknya. Kata kunci dan kode cocok dipisahkan koma; periksa = urutan pencocokan (lebih kecil didahulukan), tampil = urutan baris pada laporan. Grup berkunci diawali lainnya adalah tempat sisa yang tidak cocok.">
        <form wire:submit="save" class="space-y-4">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.field label="Induk rekening" required :error="$errors->first('parentCode')">
                    <x-ui.select wire:model="parentCode">
                        @foreach ($parents as $code => $label)
                            <option value="{{ $code }}">{{ $label }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Kunci grup" required :error="$errors->first('groupKey')" hint="Huruf kecil, angka, garis bawah. Contoh: konsumsi, paket_data.">
                    <x-ui.input wire:model="groupKey" placeholder="mis. konsumsi" required />
                </x-ui.field>
                <x-ui.field label="Nama tampil pada laporan" required :error="$errors->first('accountName')" class="sm:col-span-2">
                    <x-ui.input wire:model="accountName" placeholder="mis. Belanja Konsumsi / Makan Minum" required />
                </x-ui.field>
                <x-ui.field label="Kata kunci nama rekening" :error="$errors->first('matchKeywords')" hint="Dicocokkan ke nama rekening rincian di bawah induk.">
                    <x-ui.input wire:model="matchKeywords" placeholder="mis. makanan dan minuman, konsumsi" />
                </x-ui.field>
                <x-ui.field label="Kode cocok / awalan kode" :error="$errors->first('matchCodes')" hint="Kode persis atau awalan kelompok, mis. 5.1.02.01.01.0052.">
                    <x-ui.input wire:model="matchCodes" placeholder="mis. 5.1.02.01.01.0052" />
                </x-ui.field>
                <x-ui.field label="Urutan tampil" required :error="$errors->first('sortOrder')">
                    <x-ui.input type="number" wire:model="sortOrder" min="0" max="255" required />
                </x-ui.field>
                <x-ui.field label="Urutan periksa" required :error="$errors->first('checkOrder')">
                    <x-ui.input type="number" wire:model="checkOrder" min="0" max="255" required />
                </x-ui.field>
            </div>
            <div class="flex flex-wrap gap-2">
                <x-ui.button type="submit">{{ $editingId ? 'Simpan Perubahan' : 'Tambah Definisi' }}</x-ui.button>
                @if ($editingId)
                    <x-ui.button type="button" variant="secondary" wire:click="cancel">Batal Ubah</x-ui.button>
                @endif
            </div>
        </form>
    </x-ui.form-section>

    @foreach ($parents as $code => $label)
        <x-ui.form-section :title="$label" description="Definisi sub-rincian pada induk ini.">
            <div class="divide-y divide-[var(--ui-line)] rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)]">
                @forelse ($groups->get($code, collect()) as $group)
                    <div wire:key="kk-group-{{ $group->id }}" class="flex flex-wrap items-start justify-between gap-3 px-4 py-3">
                        <div class="min-w-0">
                            <p class="font-bold text-[var(--ui-fg-strong)]">{{ $group->account_name }}</p>
                            <p class="mt-1 text-sm text-[var(--ui-fg-muted)]">
                                Kunci <span class="font-mono">{{ $group->group_key }}</span>
                                · Tampil {{ $group->sort_order }} · Periksa {{ $group->check_order }}
                            </p>
                            <p class="mt-1 text-sm text-[var(--ui-fg-muted)]">
                                Kata kunci: {{ $group->match_keywords ?: '—' }}<br>
                                Kode cocok: {{ $group->match_codes ?: '—' }}
                            </p>
                        </div>
                        <div class="flex shrink-0 gap-2">
                            <x-ui.button type="button" variant="secondary" wire:click="edit({{ $group->id }})">Ubah</x-ui.button>
                            <x-ui.button type="button" variant="danger" wire:click="delete({{ $group->id }})" wire:confirm="Hapus definisi {{ $group->account_name }}? Rekening yang tadinya masuk grup ini akan berpindah ke grup Lainnya atau grup lain yang cocok.">Hapus</x-ui.button>
                        </div>
                    </div>
                @empty
                    <div class="px-4 py-8 text-center text-sm text-[var(--ui-fg-muted)]">Belum ada definisi pada induk ini.</div>
                @endforelse
            </div>
        </x-ui.form-section>
    @endforeach

    <x-ui.form-section title="Kembalikan ke Bawaan" description="Menghapus seluruh definisi saat ini lalu mengisi kembali sembilan definisi bawaan aplikasi.">
        <x-ui.button type="button" variant="danger" wire:click="resetDefaults" wire:confirm="Seluruh definisi sub Kertas Kerja saat ini akan diganti dengan definisi bawaan. Lanjutkan?">Kembalikan ke Bawaan</x-ui.button>
    </x-ui.form-section>
</div>
