<?php

namespace App\Console\Commands;

use App\Models\KycSubmission;
use App\Services\AuditLogger;
use App\Services\Kyc\KycFileStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Deletes identity images once files_delete_after has passed. Leaves the decision, the reviewer, the checklist and the
 * hashes (PRD section 12). Exit code is non-zero when anything failed or is overdue, so a monitor can alert on it.
 */
class PurgeKycFiles extends Command
{
    protected $signature = 'kyc:purge-files {--check : Only report overdue deletions (more than 24 hours late), delete nothing}';

    protected $description = 'Delete KYC images past their retention date and record it';

    public function handle(KycFileStore $store, AuditLogger $audit): int
    {
        if ($this->option('check')) {
            $late = KycSubmission::whereNull('files_deleted_at')->where('files_delete_after', '<', now()->subDay())->count();
            $this->line("overdue: {$late}");

            return $late === 0 ? self::SUCCESS : self::FAILURE;
        }

        $failed = 0;
        $done = 0;
        KycSubmission::whereNull('files_deleted_at')->whereNotNull('files_delete_after')->where('files_delete_after', '<=', now())
            ->orderBy('id')->each(function (KycSubmission $s) use ($store, $audit, &$failed, &$done) {
                $ok = true;
                foreach ($s->files()->whereNull('deleted_at')->get() as $file) {
                    try {
                        if ($store->delete($file->storage_key)) {
                            $file->update(['deleted_at' => now()]);
                        } else {
                            $ok = false;
                        }
                    } catch (\Throwable $e) {
                        $ok = false;
                        Log::error('kyc purge: could not delete a file', ['submission_id' => $s->id, 'file_id' => $file->id, 'error' => get_class($e)]);
                    }
                }
                if ($ok) {
                    $s->update(['files_deleted_at' => now()]);
                    $audit->record('kyc.files_purged', null, $s, null, ['submission_id' => $s->id]);
                    $done++;
                } else {
                    $failed++;
                    $audit->record('kyc.purge_failed', null, $s, null, ['submission_id' => $s->id]);
                }
            });

        $this->info("purged submissions: {$done}, failed: {$failed}");
        if ($failed > 0) {
            Log::critical('kyc purge failed for some submissions', ['failed' => $failed]);
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
