<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Concerns\AppendOnly;
use App\Models\FileAccessLog;
use App\Models\ReviewDecision;
use App\Support\AppendOnlyViolation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The application-layer append-only guard. It must hold on any host, with or without database triggers. */
class AppendOnlyModelsTest extends TestCase
{
    use RefreshDatabase;

    private function row(): AuditLog
    {
        return AuditLog::create(['action' => 'test', 'created_at' => now()]);
    }

    public function test_audit_rows_can_be_created(): void
    {
        $this->assertNotNull($this->row()->id);
    }

    public function test_a_loaded_row_cannot_be_updated(): void
    {
        $row = $this->row();
        $this->expectException(AppendOnlyViolation::class);
        $row->update(['action' => 'changed']);
    }

    public function test_a_loaded_row_cannot_be_deleted(): void
    {
        $row = $this->row();
        $this->expectException(AppendOnlyViolation::class);
        $row->delete();
    }

    public function test_bulk_update_and_delete_are_refused(): void
    {
        $this->row();
        foreach ([
            fn () => AuditLog::query()->update(['action' => 'x']),
            fn () => AuditLog::query()->delete(),
            fn () => AuditLog::query()->where('action', 'test')->update(['action' => 'x']),
            fn () => AuditLog::query()->increment('id'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('bulk change was allowed');
            } catch (AppendOnlyViolation) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(1, AuditLog::query()->where('action', 'test')->count());
    }

    public function test_the_other_append_only_models_carry_the_same_guard(): void
    {
        foreach ([ReviewDecision::class, FileAccessLog::class, AuditLog::class] as $model) {
            $this->assertContains(AppendOnly::class, class_uses_recursive($model), $model);
            $this->expectException(AppendOnlyViolation::class);
            (new $model)->newQuery()->delete();
        }
    }
}
