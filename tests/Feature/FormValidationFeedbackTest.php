<?php

use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\Livewire;

it('rechecks corrected fields without clearing unresolved errors or saving the form', function (): void {
    Livewire::test(FormValidationFeedbackFixture::class)
        ->assertHasNoErrors()
        ->set('data.name', 'A')
        ->assertHasNoErrors()
        ->set('data.starts_on', '2026-12-10')
        ->set('data.ends_on', '2026-12-09')
        ->set('data.items', [])
        ->call('save')
        ->assertHasErrors(['data.name' => 'min', 'data.kind' => 'required', 'data.ends_on' => 'after_or_equal'])
        ->assertSet('saved', false)
        ->set('data.kind', 'invalid')
        ->assertHasErrors(['data.kind'])
        ->set('data.kind', 'standard')
        ->assertHasNoErrors(['data.kind'])
        ->assertHasErrors(['data.name', 'data.ends_on'])
        ->set('data.starts_on', '2026-12-08')
        ->assertHasNoErrors(['data.ends_on'])
        ->set('data.name', 'Gymie')
        ->assertHasNoErrors()
        ->assertSet('data.ends_on', '2026-12-09')
        ->assertSet('saved', false)
        ->call('save')
        ->assertSet('saved', true);
});

it('rechecks visible conditional fields and individual repeater rows', function (): void {
    $form = Livewire::test(FormValidationFeedbackFixture::class)
        ->set('data.name', 'Gymie')
        ->set('data.kind', 'custom')
        ->set('data.starts_on', '2026-12-10')
        ->set('data.ends_on', '2026-12-10');

    [$first, $second] = array_keys($form->get('data.items'));

    $form->call('save')
        ->assertHasErrors(['data.custom_label', "data.items.{$first}.label", "data.items.{$second}.label"])
        ->set("data.items.{$first}.label", 'First')
        ->assertHasNoErrors(["data.items.{$first}.label"])
        ->assertHasErrors(["data.items.{$second}.label", 'data.custom_label'])
        ->set('data.kind', 'standard')
        ->assertHasNoErrors(['data.custom_label'])
        ->assertHasErrors(["data.items.{$second}.label"]);
});

it('rechecks a modal select and clears validation when the modal is reopened', function (): void {
    Livewire::test(FormValidationFeedbackFixture::class)
        ->mountAction('details')
        ->assertHasNoActionErrors()
        ->callMountedAction()
        ->assertHasActionErrors(['choice' => 'required', 'label' => 'required'])
        ->set('mountedActions.0.data.choice', 'standard')
        ->assertHasNoErrors(['mountedActions.0.data.choice'])
        ->assertHasErrors(['mountedActions.0.data.label'])
        ->call('unmountAction')
        ->assertHasNoErrors()
        ->mountAction('details')
        ->assertHasNoActionErrors()
        ->fillForm(['choice' => 'standard', 'label' => 'Saved'], 'mountedActionSchema0')
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertSet('saved', true);
});

it('does not silently clear errors raised by the submit handler', function (): void {
    Livewire::test(FormValidationFeedbackFixture::class)
        ->call('reject')
        ->assertHasErrors(['data.name'])
        ->set('data.name', 'Gymie')
        ->assertHasErrors(['data.name'])
        ->assertSee('This operation could not be completed.');
});

it('clears old errors when the form is explicitly reset', function (): void {
    Livewire::test(FormValidationFeedbackFixture::class)
        ->set('data.name', 'A')
        ->call('save')
        ->assertHasErrors(['data.name', 'data.kind'])
        ->call('resetForm')
        ->assertHasNoErrors()
        ->assertSet('data.name', null)
        ->assertSet('saved', false);
});

it('keeps custom field messages and does not trigger submit-time scrolling during a background retry', function (): void {
    $form = Livewire::test(FormValidationFeedbackFixture::class)
        ->call('save')
        ->assertHasErrors(['data.name', 'data.kind']);

    $form->set('data.name', 'A')
        ->assertHasErrors(['data.name', 'data.kind'])
        ->assertSee('Enter at least three characters.')
        ->assertNotDispatched('form-validation-error');

    $form->set('data.name', 'Gymie')
        ->assertHasNoErrors(['data.name'])
        ->assertHasErrors(['data.kind']);
});

class FormValidationFeedbackFixture extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public array $data = [];

    public bool $saved = false;

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            TextInput::make('name')->required()->minLength(3)
                ->validationMessages(['min' => 'Enter at least three characters.']),
            Select::make('kind')->options(['standard' => 'Standard', 'custom' => 'Custom'])->required(),
            TextInput::make('custom_label')->required()->visible(fn (Get $get): bool => $get('kind') === 'custom'),
            DatePicker::make('starts_on')->required(),
            DatePicker::make('ends_on')->required()->afterOrEqual('starts_on'),
            Repeater::make('items')->defaultItems(2)->schema([
                TextInput::make('label')->required(),
            ]),
        ]);
    }

    public function detailsAction(): Action
    {
        return Action::make('details')
            ->schema([
                Select::make('choice')->options(['standard' => 'Standard'])->required(),
                TextInput::make('label')->required(),
            ])
            ->action(function (): void {
                $this->saved = true;
            });
    }

    public function save(): void
    {
        $this->form->getState();
        $this->saved = true;
    }

    public function reject(): void
    {
        throw ValidationException::withMessages(['data.name' => 'This operation could not be completed.']);
    }

    public function resetForm(): void
    {
        $this->form->fill();
        $this->form->dispatchClientSideStateReset();
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                <form wire:submit="save">
                    {{ $this->form }}
                    <button type="submit">Save form</button>
                </form>
                {{ $this->detailsAction }}
                <x-filament-actions::modals />
            </div>
            BLADE;
    }
}
