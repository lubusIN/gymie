<?php

use App\Filament\Resources\Enquiries\Pages\CreateEnquiry;
use App\Filament\Resources\Enquiries\Pages\EditEnquiry;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Members\Pages\CreateMember;
use App\Filament\Resources\Members\Pages\EditMember;
use App\Filament\Resources\StaffLeaves\Pages\CreateStaffLeave;
use App\Filament\Resources\StaffLeaves\Pages\EditStaffLeave;
use App\Filament\Resources\Subscriptions\Pages\CreateSubscription;
use App\Filament\Resources\Subscriptions\Pages\EditSubscription;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Support\Enums\Alignment;

it('disables create another and orders cancel before submit on full-page create and edit forms', function (): void {
    $createPage = new class extends CreateEnquiry
    {
        /** @return list<string> */
        public function formActionNames(): array
        {
            return array_map(
                static fn (Action $action): string => $action->getName(),
                $this->getFormActions(),
            );
        }
    };

    $editPage = new class extends EditEnquiry
    {
        /** @return list<string> */
        public function formActionNames(): array
        {
            return array_map(
                static fn (Action $action): string => $action->getName(),
                $this->getFormActions(),
            );
        }
    };

    expect($createPage->canCreateAnother())->toBeFalse()
        ->and($createPage->formActionNames())->toBe(['create', 'cancel'])
        ->and($editPage->formActionNames())->toBe(['save', 'cancel']);
});

it('enables sticky right-aligned form actions and disables create another across resource pages', function (): void {
    $createPages = [
        CreateEnquiry::class,
        CreateMember::class,
        CreateSubscription::class,
        CreateStaffLeave::class,
        CreateUser::class,
    ];

    $editPages = [
        EditEnquiry::class,
        EditMember::class,
        EditSubscription::class,
        EditInvoice::class,
        EditStaffLeave::class,
        EditUser::class,
    ];

    foreach ($createPages as $pageClass) {
        $page = new $pageClass;

        expect($page->areFormActionsSticky())->toBeTrue()
            ->and($page->getFormActionsAlignment())->toBe(Alignment::End)
            ->and($page->canCreateAnother())->toBeFalse();
    }

    foreach ($editPages as $pageClass) {
        $page = new $pageClass;

        expect($page->areFormActionsSticky())->toBeTrue()
            ->and($page->getFormActionsAlignment())->toBe(Alignment::End);
    }

    $createAction = CreateAction::make();
    expect($createAction->canCreateAnother())->toBeFalse()
        ->and($createAction->getModalFooterActionsAlignment())->toBe(Alignment::End)
        ->and(array_keys($createAction->getModalFooterActions()))->toBe(['submit', 'cancel']);
});
