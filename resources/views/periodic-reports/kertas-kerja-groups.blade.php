<x-layouts.tailwind-app>
    <div class="space-y-6">
        <x-page-header
            title="Sub Kertas Kerja"
            subtitle="Kelola definisi sub-rincian Belanja Barang dan Belanja Jasa pada Lembar Kertas Kerja untuk sekolah aktif. Definisi tersimpan di tabel Hierarki Rekening database sekolah."
            kicker="PELAPORAN PERIODIK BOSP"
        />

        <div>
            <a href="{{ route('spj.periodic-reports.index') }}" class="text-sm font-semibold text-[var(--ui-accent)] hover:underline">← Kembali ke Laporan Periode</a>
        </div>

        <livewire:kertas-kerja-group-manager />
    </div>
</x-layouts.tailwind-app>
