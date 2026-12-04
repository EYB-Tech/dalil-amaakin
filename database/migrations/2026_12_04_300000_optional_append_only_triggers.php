<?php

use App\Support\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * OPTIONAL hardening. The guarantee that audit rows are never edited lives in the application layer
 * (App\Models\Concerns\AppendOnly). This adds database triggers where the host allows them: MySQL with binary
 * logging refuses CREATE TRIGGER for a non-SUPER user unless log_bin_trust_function_creators=1.
 * When refused, this migration skips with a message and succeeds. It is idempotent.
 */
return new class extends Migration
{
    private const TABLES = ['audit_log', 'review_decisions', 'file_access_log'];

    public function up(): void
    {
        $skipped = [];
        foreach (self::TABLES as $table) {
            if (! EnumCheck::tryAppendOnly($table)) {
                $skipped[] = $table;
            }
        }
        if ($skipped !== []) {
            $msg = 'Append-only triggers skipped for ['.implode(', ', $skipped).']: the database refused CREATE TRIGGER '
                .'(binary logging is on and this user lacks SUPER). The application-layer guard is active. '
                .'To add the triggers, set log_bin_trust_function_creators=1 and run: php artisan migrate:refresh --path=database/migrations/2026_12_04_300000_optional_append_only_triggers.php';
            Log::warning($msg);
            fwrite(STDERR, "\n  WARNING: {$msg}\n");
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            EnumCheck::dropAppendOnly($table);
        }
    }
};
