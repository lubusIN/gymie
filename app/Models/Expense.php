<?php

namespace App\Models;

use App\Enums\Status;
use Carbon\CarbonImmutable;
use Database\Factories\ExpenseFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class Expense extends Model
{
    /** @use HasFactory<ExpenseFactory> */
    use HasFactory, SoftDeletes;

    protected $attributes = [
        'status' => 'pending',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'amount',
        'date',
        'due_date',
        'paid_at',
        'category',
        'status',
        'vendor',
        'payment_method',
        'payment_reference',
        'notes',
        'receipt_path',
    ];

    protected static function booted(): void
    {
        static::updated(function (Expense $expense): void {
            if (! $expense->wasChanged('receipt_path')) {
                return;
            }

            $previousReceiptPath = $expense->getOriginal('receipt_path');

            if (is_string($previousReceiptPath) && self::isReceiptPath($previousReceiptPath)) {
                $expense->getConnection()->afterCommit(fn () => Storage::disk('local')->delete($previousReceiptPath));
            }
        });

        static::forceDeleted(function (Expense $expense): void {
            if ($expense->hasReceipt()) {
                Storage::disk('local')->delete($expense->receipt_path);
            }
        });
    }

    /** @return list<Status> */
    public function allowedStatuses(): array
    {
        return match ($this->status) {
            Status::Paid => [Status::Paid],
            Status::Cancelled => [Status::Cancelled],
            Status::Overdue => [Status::Overdue, Status::Pending, Status::Paid, Status::Cancelled],
            default => [Status::Pending, Status::Paid, Status::Overdue, Status::Cancelled],
        };
    }

    /** Apply the same transition rules to form edits, status actions and API updates. */
    public function applyChanges(array $attributes): static
    {
        return $this->getConnection()->transaction(function () use ($attributes): static {
            $expense = static::query()->lockForUpdate()->findOrFail($this->getKey());
            $allowedStatuses = $expense->allowedStatuses();
            $wasPaid = $expense->status === Status::Paid;
            if (array_key_exists('status', $attributes) && $attributes['status'] === null) {
                unset($attributes['status']);
            }
            $expense->fill($attributes);

            if (! in_array($expense->status, $allowedStatuses, true)) {
                throw ValidationException::withMessages(['status' => __('app.validation.expense_status_transition')]);
            }

            if ($wasPaid && $expense->isDirty(['amount', 'paid_at', 'payment_method', 'payment_reference'])) {
                throw ValidationException::withMessages(['status' => __('app.validation.expense_paid_details_locked')]);
            }

            if (! $wasPaid && $expense->status === Status::Paid && (blank($expense->paid_at) || blank($expense->payment_method))) {
                throw ValidationException::withMessages(['paid_at' => __('app.validation.expense_payment_details_required')]);
            }

            if ($expense->status !== Status::Paid) {
                foreach (['paid_at', 'payment_method', 'payment_reference'] as $field) {
                    if ($expense->isDirty($field) && filled($expense->getAttribute($field))) {
                        throw ValidationException::withMessages([$field => __('app.validation.expense_payment_only_when_paid')]);
                    }
                }
            }

            $expense->save();

            return $this->refresh();
        }, 3);
    }

    /** Correct a mistakenly recorded payment without losing its original details. */
    public function reversePayment(string $reason): void
    {
        $this->getConnection()->transaction(function () use ($reason): void {
            $expense = static::query()->lockForUpdate()->findOrFail($this->getKey());
            Gate::authorize('update', $expense);

            if ($expense->status !== Status::Paid || blank($reason)) {
                throw ValidationException::withMessages(['reason' => __('app.validation.expense_reversal_unavailable')]);
            }

            $previous = $expense->only(['amount', 'paid_at', 'payment_method', 'payment_reference']);
            $expense->update([
                'status' => Status::Pending,
                'paid_at' => null,
                'payment_method' => null,
                'payment_reference' => null,
            ]);

            activity('expense')
                ->performedOn($expense)
                ->event('payment_reversed')
                ->withProperties(['reason' => $reason, 'previous' => $previous])
                ->log('Expense payment reversed');

            $this->refresh();
        }, 3);
    }

    public function hasReceipt(): bool
    {
        return is_string($this->receipt_path)
            && self::isReceiptPath($this->receipt_path)
            && Storage::disk('local')->exists($this->receipt_path);
    }

    public function receiptFilename(): string
    {
        $extension = pathinfo((string) $this->receipt_path, PATHINFO_EXTENSION);
        $allowedExtensions = ['jpeg', 'jpg', 'pdf', 'png', 'webp'];

        if (! in_array(strtolower($extension), $allowedExtensions, true)) {
            $extension = 'bin';
        }

        return "expense-{$this->getKey()}-receipt.{$extension}";
    }

    private static function isReceiptPath(string $path): bool
    {
        return str_starts_with($path, 'expenses/receipts/');
    }

    /** Store the instant in UTC even when the input includes a local offset. */
    protected function paidAt(): Attribute
    {
        return Attribute::set(fn (mixed $value): ?string => blank($value)
            ? null
            : CarbonImmutable::parse($value, 'UTC')->utc()->toDateTimeString());
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'date' => 'date',
            'due_date' => 'date',
            'paid_at' => 'datetime',
            'status' => Status::class,
        ];
    }
}
