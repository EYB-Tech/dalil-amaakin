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
        Schema::create('claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained()->restrictOnDelete();
            $table->foreignId('business_account_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('pending');
            $table->text('evidence_note')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->text('reason')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'created_at']);
        });
        EnumCheck::in('claims', 'status', Enums\ClaimStatus::class);
        EnumCheck::check('claims', 'decision_recorded', "status = 'pending' OR (decided_by IS NOT NULL AND decided_at IS NOT NULL)");
        // PRD section 5: one approved claim per place.
        DB::statement("CREATE UNIQUE INDEX claims_one_approved_per_place ON claims (place_id) WHERE status = 'approved'");
        // The same account cannot stack open or approved claims on the same place.
        DB::statement("CREATE UNIQUE INDEX claims_one_open_per_account_place ON claims (place_id, business_account_id) WHERE status IN ('pending', 'approved')");

        Schema::create('place_edits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('field', 60);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->text('reason')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'created_at']);
            $table->index(['place_id', 'field']);
        });
        EnumCheck::in('place_edits', 'status', Enums\EditStatus::class);
        EnumCheck::check('place_edits', 'decision_recorded', "status = 'pending' OR (decided_by IS NOT NULL AND decided_at IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('place_edits');
        Schema::dropIfExists('claims');
    }
};
