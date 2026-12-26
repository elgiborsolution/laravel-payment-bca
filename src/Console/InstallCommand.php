<?php

namespace ESolution\BCAPayment\Console;

use ElgiborSolution\Support\Console\InstallsPackage;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'bca:install {--force : Overwrite already published files}';

    protected $description = 'Publish the BCA config and print the next setup steps';

    public function handle(): int
    {
        $this->publishTags(['bca-config']);
        $this->nextSteps([
            'Set BCA_CLIENT_ID, BCA_CLIENT_SECRET, BCA_PRIVATE_KEY, BCA_CHANNEL_ID, BCA_PARTNER_ID and BCA_ORIGIN in .env',
            'Use a cache store shared by every app server (tokens are cached)',
        ]);

        return self::SUCCESS;
    }
}
