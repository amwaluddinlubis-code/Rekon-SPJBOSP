<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ingatan rekening penerima RPD: pasangan nama rekening penerima
 * + nomor VA/rekening terakhir yang dipakai, agar kolom oranye
 * pada format dinas terisi otomatis pada pengajuan berikutnya.
 */
class RpdRecipient extends Model
{
    protected $connection = 'school';

    protected $fillable = [
        'name',
        'account_number',
    ];

    public static function remember(?string $name, ?string $accountNumber): void
    {
        $name = trim((string) $name);
        $accountNumber = trim((string) $accountNumber);
        if ($name === '' || $accountNumber === '') {
            return;
        }

        self::query()->updateOrCreate(
            ['name' => $name],
            ['account_number' => $accountNumber],
        );
    }
}
