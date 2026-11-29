<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SecureUploadService
{
    public function upload(UploadedFile $file, string $folder, array $allowedMimes = ['image/jpeg', 'image/png', 'application/pdf'], int $maxKb = 2048): string
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                'file' => ['File tidak valid atau rusak saat diunggah.'],
            ]);
        }

        if ($file->getSize() > ($maxKb * 1024)) {
            throw ValidationException::withMessages([
                'file' => ["Ukuran file maksimal {$maxKb} KB."],
            ]);
        }

        // Cek MIME type asli dari isi file (bukan sekadar ekstensi nama file)
        $realMime = $file->getMimeType();
        if (! in_array($realMime, $allowedMimes, true)) {
            throw ValidationException::withMessages([
                'file' => ['Format file tidak diizinkan. Gunakan JPG, PNG, atau PDF.'],
            ]);
        }

        $extMap = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'application/pdf' => 'pdf',
        ];
        $safeExt = $extMap[$realMime] ?? 'bin';
        $randomName = Str::uuid()->toString() . '.' . $safeExt;

        return $file->storeAs($folder, $randomName, 'public');
    }
}
