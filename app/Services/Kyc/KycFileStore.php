<?php

namespace App\Services\Kyc;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Captured images live on a private disk, encrypted with the application key (AES-256) before they are written.
 * The storage key is random: no original file name, no place or person in the path.
 */
class KycFileStore
{
    private function disk(): Filesystem
    {
        return Storage::disk(config('dalil.kyc.disk'));
    }

    /** @return string storage key */
    public function put(string $bytes): string
    {
        $key = now()->format('Y/m').'/'.Str::random(40).'.bin';
        $this->disk()->put($key, Crypt::encryptString($bytes));

        return $key;
    }

    public function get(string $key): string
    {
        return Crypt::decryptString($this->disk()->get($key));
    }

    /** True when the blob is gone afterwards (a blob that was already missing counts as gone). */
    public function delete(string $key): bool
    {
        if (! $this->disk()->exists($key)) {
            return true;
        }

        return $this->disk()->delete($key) && ! $this->disk()->exists($key);
    }

    public function exists(string $key): bool
    {
        return $this->disk()->exists($key);
    }
}
