<?php

namespace App\Console\Commands;

use App\Services\FeaturedService;
use Illuminate\Console\Command;

/**
 * Issues the renewal invoices for featured grants that renew automatically and end soon. It never charges a card and
 * never extends a grant: the renewal itself waits for the invoice to be paid.
 */
class FeaturedRenewals extends Command
{
    protected $signature = 'featured:renewals';

    protected $description = 'Issue the renewal invoices for featured grants that end soon and renew automatically';

    public function handle(FeaturedService $featured): int
    {
        $this->info('renewal invoices: '.$featured->issueRenewalInvoices());

        return self::SUCCESS;
    }
}
