<?php

namespace App\Support\Filament;

use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\ComponentHook;
use Livewire\Mechanisms\HandleComponents\ComponentContext;
use ReflectionMethod;
use Throwable;

use function Livewire\store;

/** Retry displayed schema rule failures without running the form's submit action. */
final class RevalidateFormErrors extends ComponentHook
{
    /** @var array<string, mixed> */
    private array $originalState = [];

    /** @var list<string> */
    private array $ruleErrors = [];

    private bool $validationFailed = false;

    public function skip(): bool
    {
        return ! ($this->component instanceof HasSchemas);
    }

    /** @param array<string, mixed> $memo */
    public function hydrate(array $memo): void
    {
        $this->ruleErrors = $memo['gymieRuleErrors'] ?? [];

        if ($this->ruleErrors !== []) {
            $this->originalState = $this->component->all();
        }
    }

    public function exception(Throwable $exception): void
    {
        if (! $exception instanceof ValidationException) {
            return;
        }

        // Errors raised by a submit handler with withMessages() are not schema rule failures.
        $failed = array_keys($exception->validator->failed());
        $this->ruleErrors = $failed === [] ? [] : array_values(array_unique([...$this->ruleErrors, ...$failed]));
        $this->validationFailed = true;
    }

    public function render(): void
    {
        $keys = $this->component->getErrorBag()->keys();

        if ($keys === []) {
            return;
        }

        $reset = [];

        // Filament can unmount the last action before clearing its errors.
        foreach ($keys as $key) {
            if (preg_match('/^mountedActions\.(\d+)\.data\./', $key, $matches)
                && ! isset($this->component->mountedActions[$matches[1]])) {
                $reset[] = $key;
            }
        }

        // Filament's schema reset resets the UI, but does not clear Livewire's error bag.
        foreach (store($this->component)->get('dispatched', []) as $event) {
            $dispatch = $event->serialize();
            $schemaKey = $dispatch['params']['schemaKey'] ?? null;

            if ($dispatch['name'] !== 'reset-schema-component-state' || ! is_string($schemaKey)) {
                continue;
            }

            $path = $this->component->getSchema($schemaKey)?->getStatePath();

            if (filled($path)) {
                $reset[] = $path.'.*';
            }
        }

        if ($reset !== []) {
            $this->component->resetValidation($reset);
        }

        if ($this->validationFailed || $this->originalState === [] || $this->component->getErrorBag()->isEmpty()) {
            return;
        }

        if ($this->originalState === $this->component->all()) {
            return;
        }

        foreach ($this->component->getCachedSchemas() as $schema) {
            $path = $schema?->getStatePath();

            if (blank($path) || data_get($this->originalState, $path) === $schema->getRawState()) {
                continue;
            }

            $keys = $this->errorsUnder($path);

            if ($keys === []) {
                continue;
            }

            $rules = $schema->getValidationRules();

            if ($rules === []) {
                $this->component->resetValidation($keys);

                continue;
            }

            $messages = $schema->getValidationMessages();
            $attributes = $schema->getValidationAttributes();
            $this->component->currentlyValidatingSchema($schema);

            try {
                foreach ($keys as $key) {
                    try {
                        $this->validateSilently($key, $rules, $messages, $attributes);
                    } catch (ValidationException $exception) {
                        // validateOnly already merged the other fields' messages into this exception.
                        $this->component->setErrorBag($exception->validator->errors());
                    }
                }
            } finally {
                $this->component->currentlyValidatingSchema(null);
            }
        }
    }

    /**
     * Use Livewire's validator without Filament's submit-time scroll event.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     */
    private function validateSilently(string $key, array $rules, array $messages, array $attributes): void
    {
        static $validateOnly = new ReflectionMethod(Component::class, 'validateOnly');

        $validateOnly->invoke($this->component, $key, $rules, $messages, $attributes);
    }

    public function dehydrate(ComponentContext $context): void
    {
        $keys = array_values(array_intersect($this->ruleErrors, $this->component->getErrorBag()->keys()));

        if ($keys !== []) {
            $context->addMemo('gymieRuleErrors', $keys);
        }
    }

    /** @return list<string> */
    private function errorsUnder(string $path): array
    {
        $errors = array_intersect($this->ruleErrors, $this->component->getErrorBag()->keys());

        return array_values(array_filter($errors, fn (string $key): bool => str_starts_with($key, $path.'.')));
    }
}
