<?php

namespace App\Support\Filament;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

trait AuthorizesFinancialWidget
{
    /** @return list<class-string<Model>> */
    abstract protected static function financialModels(): array;

    public static function canView(): bool
    {
        foreach (static::financialModels() as $model) {
            if (Gate::denies('viewAny', $model)) {
                return false;
            }
        }

        return true;
    }

    /** Recheck access on Livewire mount and hydration, not just dashboard rendering. */
    public function bootAuthorizesFinancialWidget(): void
    {
        abort_unless(static::canView(), 403);
    }
}
