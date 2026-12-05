<?php

namespace Database\Seeders;

use App\Models\LegalDocument;
use Illuminate\Database\Seeder;

/**
 * Seeds the four legal texts from resources/legal/*.md the first time only, so an
 * admin's later edits are never overwritten by a re-seed.
 */
class LegalDocumentsSeeder extends Seeder
{
    public function run(): void
    {
        foreach ((array) config('legal.documents') as $key => $meta) {
            $path = resource_path("legal/{$key}.md");
            $body = is_file($path) ? (string) file_get_contents($path) : '';

            LegalDocument::firstOrCreate(
                ['key' => $key],
                ['title' => $meta['title'], 'body' => $body, 'version' => 1],
            );
        }
    }
}
