<?php

use App\Enums;
use App\Support\EnumCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Raw ID, register and tax numbers are never stored. Only salted HMAC-SHA256 digests (PRD section 10).
        Schema::create('kyc_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('place_id')->constrained()->restrictOnDelete();
            $table->string('tier_requested', 20);
            $table->string('status', 20)->default('not_submitted');
            $table->char('owner_id_hash', 64)->nullable();
            $table->char('register_no_hash', 64)->nullable();
            $table->char('tax_no_hash', 64)->nullable();
            $table->unsignedSmallInteger('hash_key_version')->default(1); // supports HMAC key rotation
            $table->string('owner_name_on_id', 200)->nullable();
            $table->string('business_name_on_register', 200)->nullable();
            $table->string('consent_version', 40)->nullable();
            $table->timestampTz('consent_at')->nullable();
            $table->ipAddress('consent_ip')->nullable();
            $table->jsonb('capture_meta')->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampTz('valid_until')->nullable();
            $table->timestampTz('files_delete_after')->nullable();
            $table->timestampTz('files_deleted_at')->nullable();
            $table->timestampsTz();
        });
        EnumCheck::in('kyc_submissions', 'tier_requested', Enums\KycTier::class);
        EnumCheck::in('kyc_submissions', 'status', Enums\KycStatus::class);
        foreach (['owner_id_hash', 'register_no_hash', 'tax_no_hash'] as $col) {
            EnumCheck::check('kyc_submissions', $col.'_format', "{$col} IS NULL OR {$col} ~ '^[0-9a-f]{64}$'");
            DB::statement("CREATE INDEX kyc_submissions_{$col}_idx ON kyc_submissions ({$col}) WHERE {$col} IS NOT NULL");
        }
        EnumCheck::check('kyc_submissions', 'consent_before_submit', "status = 'not_submitted' OR (consent_version IS NOT NULL AND consent_at IS NOT NULL)");
        // Same ID on the same place twice in flight is a double submit. The same ID on a different place stays legal
        // (a person can own two places) but the review queue flags it by looking up the hash index above.
        DB::statement("CREATE UNIQUE INDEX kyc_submissions_active_owner_place ON kyc_submissions (owner_id_hash, place_id) WHERE owner_id_hash IS NOT NULL AND status IN ('under_review', 'needs_more', 'verified')");
        DB::statement('CREATE INDEX kyc_submissions_queue_idx ON kyc_submissions (status, submitted_at)');
        DB::statement('CREATE INDEX kyc_submissions_delete_due_idx ON kyc_submissions (files_delete_after) WHERE files_deleted_at IS NULL AND files_delete_after IS NOT NULL');

        Schema::create('kyc_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained('kyc_submissions')->restrictOnDelete();
            $table->string('kind', 30);
            $table->string('storage_key', 255)->unique(); // path in private storage, never a public URL
            $table->char('sha256', 64);
            $table->boolean('encrypted')->default(true);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('deleted_at')->nullable();
            $table->unique(['submission_id', 'kind']);
        });
        EnumCheck::in('kyc_files', 'kind', Enums\KycFileKind::class);
        EnumCheck::check('kyc_files', 'must_be_encrypted', 'encrypted');
        EnumCheck::check('kyc_files', 'sha256_format', "sha256 ~ '^[0-9a-f]{64}$'");

        // Decisions outlive the images: no cascade, no delete when files are purged.
        Schema::create('review_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained('kyc_submissions')->restrictOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 20);
            $table->string('reason_code', 60)->nullable();
            $table->jsonb('checklist');
            $table->string('callback_result', 30)->default('not_done');
            $table->timestampTz('callback_at')->nullable();
            $table->timestampTz('decided_at')->useCurrent();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['submission_id', 'decided_at']);
        });
        EnumCheck::in('review_decisions', 'decision', Enums\ReviewDecisionType::class);
        EnumCheck::in('review_decisions', 'callback_result', Enums\CallbackResult::class);
        EnumCheck::check('review_decisions', 'rejection_has_reason', "decision = 'approved' OR reason_code IS NOT NULL");
        EnumCheck::appendOnly('review_decisions');

        Schema::create('file_access_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('file_id')->constrained('kyc_files')->restrictOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 20);
            $table->ipAddress('ip')->nullable();
            $table->timestampTz('at')->useCurrent();
            $table->index(['file_id', 'at']);
            $table->index(['reviewer_id', 'at']);
        });
        EnumCheck::in('file_access_log', 'action', Enums\FileAccessAction::class);
        EnumCheck::appendOnly('file_access_log');
    }

    public function down(): void
    {
        foreach (['file_access_log', 'review_decisions'] as $t) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$t}_no_update_delete ON {$t}; DROP TRIGGER IF EXISTS {$t}_no_truncate ON {$t};");
        }
        Schema::dropIfExists('file_access_log');
        Schema::dropIfExists('review_decisions');
        Schema::dropIfExists('kyc_files');
        Schema::dropIfExists('kyc_submissions');
        DB::unprepared('DROP FUNCTION IF EXISTS file_access_log_append_only(); DROP FUNCTION IF EXISTS review_decisions_append_only();');
    }
};
