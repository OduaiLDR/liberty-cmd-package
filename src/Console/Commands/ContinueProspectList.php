<?php

declare(strict_types=1);

namespace Cmd\Reports\Console\Commands;

use Cmd\Reports\Services\ProspectListContinuation;
use Illuminate\Console\Command;

/**
 * Goes on with a List Builder file that stopped early, into the same file (see {@see ProspectListContinuation}).
 * Shows what it would do unless --confirm is given.
 */
class ContinueProspectList extends Command
{
    protected $signature = 'prospect-list:continue
        {campaign : The campaign ID of the file, as in CampaignLeads-<campaign>.csv}
        {--confirm : Queue the next step; without it the command only shows what it would do}';

    protected $description = 'Go on with a List Builder file that stopped early, into the same file';

    public function handle(): int
    {
        $plan = ProspectListContinuation::plan((string) $this->argument('campaign'));
        if (! $plan['ok']) {
            $this->error($plan['reason']);

            return self::FAILURE;
        }
        $this->line(sprintf('File %s: %s of %s rows made, stopped early (%s); %s rows to go, from the people not sent since %s.',
            $this->argument('campaign'), number_format($plan['made']), number_format($plan['requested']), $plan['stopped_reason'],
            number_format($plan['requested'] - $plan['made']), $plan['as_of']));
        if (! $this->option('confirm')) {
            $this->line('Dry run: nothing changed. Run again with --confirm to go on.');

            return self::SUCCESS;
        }
        if (! ProspectListContinuation::start($plan)) {
            $this->error('Another file is being made, or this one changed meanwhile. Nothing was queued.');

            return self::FAILURE;
        }
        $this->info('Queued. The page shows the file as being made again; it finishes as one file with one report.');

        return self::SUCCESS;
    }
}
