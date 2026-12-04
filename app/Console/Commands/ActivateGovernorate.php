<?php

namespace App\Console\Commands;

use App\Models\Governorate;
use App\Services\AuditLogger;
use Illuminate\Console\Command;

class ActivateGovernorate extends Command
{
    protected $signature = 'dalil:governorate {slug : e.g. cairo} {state=on : on|off}';

    protected $description = 'Turn a governorate on or off for the public "nearest to me" results';

    public function handle(AuditLogger $audit): int
    {
        $g = Governorate::where('slug', $this->argument('slug'))->first();
        if (! $g) {
            $this->error('Unknown governorate slug.');

            return self::FAILURE;
        }
        $on = $this->argument('state') !== 'off';
        $before = $g->is_active;
        $g->update(['is_active' => $on]);
        $audit->record('governorate.activation_changed', null, $g, ['is_active' => $before], ['is_active' => $on]);
        $this->info("{$g->slug}: ".($on ? 'active' : 'inactive'));

        return self::SUCCESS;
    }
}
