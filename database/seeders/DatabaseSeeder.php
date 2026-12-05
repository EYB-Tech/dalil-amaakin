<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Reference data only. Safe and idempotent in production. */
    public function run(): void
    {
        $this->call([GovernorateSeeder::class, CategorySeeder::class, LegalDocumentsSeeder::class]);
    }
}
