<?php

namespace App\Console\Commands;

use App\Services\WorkspaceSetup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;

#[Signature('gymie:setup-reset')]
#[Description('Reopen the first-time setup wizard in a local workspace')]
class ResetWorkspaceSetup extends Command
{
    public function handle(WorkspaceSetup $setup): int
    {
        // A runtime --env override alone must not enable resets on a non-local installation.
        if (! app()->isLocal() || config('app.env') !== 'local') {
            $this->error('Setup reset is only available in the local environment.');

            return self::FAILURE;
        }

        if (! $this->confirm('Reset the setup wizard and discard its draft? Saved settings and logos will be kept.')) {
            $this->info('Setup was not changed.');

            return self::SUCCESS;
        }

        try {
            $setup->resetForDevelopment();
        } catch (LockTimeoutException) {
            $this->error('Another setup change is in progress. Please try again.');

            return self::FAILURE;
        }

        $this->info('Setup reset. Reopen the dashboard as an administrator to start the wizard.');

        return self::SUCCESS;
    }
}
