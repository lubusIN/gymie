<?php

namespace App\Console\Commands;

use App\Services\WorkspaceSetup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('gymie:prepare-workspace-setup')]
#[Description('Enable the setup wizard for a newly provisioned workspace')]
class PrepareWorkspaceSetup extends Command
{
    public function handle(WorkspaceSetup $setup): int
    {
        $this->info($setup->prepare()
            ? 'Workspace setup is ready for the administrator.'
            : 'Workspace setup is unchanged.');

        return self::SUCCESS;
    }
}
