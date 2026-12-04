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
            $table->char('owner_id_hash', 64)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->char('register_no_hash', 64)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->char('tax_no_hash', 64)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->unsignedSmallInteger('hash_key_version')->default(1); // supports HMAC key rotation
            $table->string('owner_name_on_id', 200)->nullable();
            $table->string('business_name_on_register', 200)->nullable();
            $table->string('consent_version', 40)->nullable();
            $table->dateTime('consent_at')->nullable();
            $table->ipAddress('consent_ip')->nullable();
            $table->json('capture_meta')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->dateTime('valid_until')->nullable();
            $table->dateTime('files_delete_after')->nullable();
            $table->dateTime('files_deleted_at')->nullable();
            $table->timestamps();
        });
        EnumCheck::in('kyc_submissions', 'tier_requested', Enums\KycTier::class);
        EnumCheck::in('kyc_submissions', 'status', Enums\KycStatus::class);
        foreach (['owner_id_hash', 'register_no_hash', 'tax_no_hash'] as $col) {
            EnumCheck::check('kyc_submissions', $col.'_format', "{$col} IS NULL OR REGEXP_LIKE({$col}, '^[0-9a-f]{64}$', 'c')");
            DB::statement("CREATE INDEX kyc_submissions_{$col}_idx ON kyc_submissions ({$col})");
        }
        EnumCheck::check('kyc_submissions', 'consent_before_submit', "status = 'not_submitted' OR (consent_version IS NOT NULL AND consent_at IS NOT NULL)");
        // Same ID on the same place twice in flight is a double submit. The same ID on a different place stays legal
        // (a person can own two places) but the review queue flags it by looking up the hash index above.
        EnumCheck::uniqueWhere('kyc_submissions', 'kyc_submissions_active_owner_place', "CONCAT(owner_id_hash, ':', place_id)", "owner_id_hash IS NOT NULL AND status IN ('under_review', 'needs_more', 'verified')", 'varchar(100)');
        DB::statement('CREATE INDEX kyc_submissions_queue_idx ON kyc_submissions (status, submitted_at)');
        DB::statement('CREATE INDEX kyc_submissions_delete_due_idx ON kyc_submissions (files_delete_after, files_deleted_at)');

        Schema::create('kyc_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained('kyc_submissions')->restrictOnDelete();
            $table->string('kind', 30);
            $table->string('storage_key', 255)->unique(); // path in private storage, never a public URL
            $table->char('sha256', 64)->charset('ascii')->collation('ascii_bin');
            $table->boolean('encrypted')->default(true);
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('deleted_at')->nullable();
            $table->unique(['submission_id', 'kind']);
        });
        EnumCheck::in('kyc_files', 'kind', Enums\KycFileKind::class);
        EnumCheck::check('kyc_files', 'must_be_encrypted', 'encrypted = 1');
        EnumCheck::check('kyc_files', 'sha256_format', "REGEXP_LIKE(sha256, '^[0-9a-f]{64}$', 'c')");

        // Decisions outlive the images: no cascade, no delete when files are purged.
        Schema::create('review_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained('kyc_submissions')->restrictOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 20);
            $table->string('reason_code', 60)->nullable();
            $table->json('checklist');
            $table->string('callback_result', 30)->default('not_done');
            $table->dateTime('callback_at')->nullable();
            $table->dateTime('decided_at')->useCurrent();
            $table->dateTime('created_at')->useCurrent();
            $table->index(['submission_id', 'decided_at']);
        });
        EnumCheck::in('review_decisions', 'decision', Enums\ReviewDecisionType::class);
        EnumCheck::in('review_decisions', 'callback_result', Enums\CallbackResult::class);
        EnumCheck::check('review_decisions', 'rejection_has_reason', "decision = 'approved' OR reason_code IS NOT NULL");

        Schema::create('file_access_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('file_id')->constrained('kyc_files')->restrictOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 20);
            $table->ipAddress('ip')->nullable();
            $table->dateTime('at')->useCurrent();
            $table->index(['file_id', 'at']);
            $table->index(['reviewer_id', 'at']);
        });
        EnumCheck::in('file_access_log', 'action', Enums\FileAccessAction::class);
    }

    public function down(): void
    {
        foreach (['file_access_log', 'review_decisions'] as $t) {
            EnumCheck::dropAppendOnly($t);
        }
        Schema::dropIfExists('file_access_log');
        Schema::dropIfExists('review_decisions');
        Schema::dropIfExists('kyc_files');
        Schema::dropIfExists('kyc_submissions');
    }
};
