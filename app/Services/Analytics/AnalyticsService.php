<?php

namespace App\Services\Analytics;

use App\Enums\Status;
use App\Helpers\Helpers;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Support\Analytics\AnalyticsDateRange;
use App\Support\AppConfig;
use App\Support\Billing\Currency;
use App\Support\Data;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Analytics query service for dashboards and reports.
 *
 * Invoiced sales and cash movement are separate reporting measures.
 */
class AnalyticsService
{
    /**
     * Start a query for expenses that produced a cash outflow in the period.
     *
     * @return Builder<Expense>
     */
    private function paidExpensesWithin(AnalyticsDateRange $range): Builder
    {
        [$start, $end] = $range->utcBounds();

        return Expense::query()
            ->where('status', Status::Paid->value)
            ->where('paid_at', '>=', $start)
            ->where('paid_at', '<', $end);
    }

    public function paidExpensesTotal(AnalyticsDateRange $range): float
    {
        return (float) $this->paidExpensesWithin($range)->sum('amount');
    }

    /** @return Builder<InvoiceTransaction> */
    private function transactionsWithin(AnalyticsDateRange $range): Builder
    {
        [$start, $end] = $range->utcBounds();

        return InvoiceTransaction::query()->where('occurred_at', '>=', $start)->where('occurred_at', '<', $end);
    }

    /**
     * Expense totals by status for expenses dated within the selected range.
     *
     * Cancelled expenses are excluded from the total.
     *
     * @return array{total: float, paid: float, pending: float, overdue: float}
     */
    public function expenseStatusTotals(?AnalyticsDateRange $range = null): array
    {
        $totals = Expense::query()
            ->when(
                $range,
                fn (Builder $query, AnalyticsDateRange $range): Builder => $query
                    ->where('date', '>=', $range->dateBounds()[0])->where('date', '<', $range->dateBounds()[1]),
            )
            ->whereIn('status', [Status::Paid->value, Status::Pending->value, Status::Overdue->value])
            ->selectRaw('COALESCE(SUM(amount), 0) as total')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN amount ELSE 0 END), 0) as paid', [Status::Paid->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN amount ELSE 0 END), 0) as pending', [Status::Pending->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN amount ELSE 0 END), 0) as overdue', [Status::Overdue->value])
            ->first();

        return [
            'total' => (float) ($totals?->total ?? 0),
            'paid' => (float) ($totals?->paid ?? 0),
            'pending' => (float) ($totals?->pending ?? 0),
            'overdue' => (float) ($totals?->overdue ?? 0),
        ];
    }

    /**
     * Invoice amounts for invoices dated within the selected range.
     *
     * Cancelled invoices do not contribute to the workspace totals.
     *
     * @return array{total: float, paid: float, outstanding: float, overdue: float}
     */
    public function invoiceStatusTotals(?AnalyticsDateRange $range = null): array
    {
        $totals = Invoice::query()
            ->when(
                $range,
                fn (Builder $query, AnalyticsDateRange $range): Builder => $query
                    ->where('date', '>=', $range->dateBounds()[0])->where('date', '<', $range->dateBounds()[1]),
            )
            ->where('status', '!=', Status::Cancelled->value)
            ->selectRaw('COALESCE(SUM(total_amount), 0) as total')
            ->selectRaw('COALESCE(SUM(paid_amount), 0) as paid')
            ->selectRaw('COALESCE(SUM(due_amount), 0) as outstanding')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN due_amount ELSE 0 END), 0) as overdue', [Status::Overdue->value])
            ->first();

        return [
            'total' => (float) ($totals?->total ?? 0),
            'paid' => (float) ($totals?->paid ?? 0),
            'outstanding' => (float) ($totals?->outstanding ?? 0),
            'overdue' => (float) ($totals?->overdue ?? 0),
        ];
    }

    /**
     * Build a SQL expression that groups a date/datetime column by month.
     */
    private function monthGroupExpression(string $column, string $driver): string
    {
        return match ($driver) {
            'sqlite' => "strftime('%Y-%m', {$column})",
            'pgsql' => "to_char({$column}, 'YYYY-MM')",
            default => "DATE_FORMAT({$column}, '%Y-%m')",
        };
    }

    /** Translate UTC ledger timestamps to business time before grouping, including DST changes. */
    private function businessTimeExpression(string $column, string $driver, AnalyticsDateRange $range): string
    {
        $transitions = $range->start->getTimezone()->getTransitions($range->start->timestamp, $range->end->timestamp);
        $offset = (string) $range->start->offset;

        if (is_array($transitions) && count($transitions) > 1) {
            $cases = [];
            foreach (array_reverse(array_slice($transitions, 1)) as $transition) {
                // Both the UTC timestamp and offset come from PHP's timezone database.
                $at = CarbonImmutable::createFromTimestampUTC($transition['ts'])->toDateTimeString();
                $cases[] = "WHEN {$column} >= '{$at}' THEN {$transition['offset']}";
            }

            $offset = 'CASE '.implode(' ', $cases)." ELSE {$offset} END";
        } elseif ($offset === '0') {
            return $column;
        }

        return match ($driver) {
            'sqlite' => "datetime({$column}, ({$offset}) || ' seconds')",
            'pgsql' => "({$column} + ({$offset}) * INTERVAL '1 second')",
            default => "TIMESTAMPADD(SECOND, {$offset}, {$column})",
        };
    }

    /**
     * Financial metrics for the given date range.
     *
     * Definitions:
     * - `net_revenue`: invoiced sales in range - refunds attributed to those invoices through the range end
     * - `collected`: payments - refunds (from transactions in range)
     * - `refunds`: refund transactions total (in range)
     * - `discounts`: invoice discount_amount total (invoice date in range)
     * - `outstanding`: current unpaid balance on issued invoices through today, independent of the selected range
     * - `expenses`: paid expenses (payment time in range)
     * - `profit`: collected - expenses (negative values represent a loss)
     *
     * @return array{net_revenue: float, collected: float, refunds: float, discounts: float, outstanding: float, expenses: float, profit: float}
     */
    public function financialMetrics(AnalyticsDateRange $range): array
    {
        [$startDate, $endDate] = $range->dateBounds();

        $invoiceTotals = Invoice::query()
            ->where('date', '>=', $startDate)->where('date', '<', $endDate)
            ->where('status', '!=', Status::Cancelled->value)
            ->selectRaw('COALESCE(SUM(total_amount), 0) as sales_total')
            ->selectRaw('COALESCE(SUM(discount_amount), 0) as discounts_total')
            ->first();

        $salesTotal = (float) ($invoiceTotals?->sales_total ?? 0);
        $discounts = (float) ($invoiceTotals?->discounts_total ?? 0);

        $transactions = $this->transactionsWithin($range)
            ->selectRaw("SUM(CASE WHEN type = 'payment' THEN amount ELSE 0 END) as payments_total")
            ->selectRaw("SUM(CASE WHEN type = 'refund' THEN amount ELSE 0 END) as refunds_total")
            ->first();

        $paymentsTotal = (float) ($transactions->payments_total ?? 0);
        $refundsTotal = (float) ($transactions->refunds_total ?? 0);
        $revenueRefundsTotal = (float) InvoiceTransaction::query()
            ->where('type', 'refund')
            ->where('occurred_at', '<', $range->utcBounds()[1])
            ->whereHas(
                'invoice',
                fn (Builder $query): Builder => $query
                    ->where('status', '!=', Status::Cancelled->value)
                    ->where('date', '>=', $startDate)->where('date', '<', $endDate),
            )
            ->sum('amount');

        $collected = round($paymentsTotal - $refundsTotal, Currency::STORAGE_PRECISION);
        $netRevenue = round(max($salesTotal - $revenueRefundsTotal, 0.0), Currency::STORAGE_PRECISION);

        $outstanding = (float) Invoice::query()
            ->where('date', '<', CarbonImmutable::tomorrow(AppConfig::timezone())->toDateString())
            ->where('due_amount', '>', 0)
            ->whereIn('status', ['issued', 'partial', 'overdue'])
            ->sum('due_amount');

        $expenses = $this->paidExpensesTotal($range);

        return [
            'net_revenue' => $netRevenue,
            'collected' => $collected,
            'refunds' => round($refundsTotal, Currency::STORAGE_PRECISION),
            'discounts' => round($discounts, Currency::STORAGE_PRECISION),
            'outstanding' => round($outstanding, Currency::STORAGE_PRECISION),
            'expenses' => $expenses,
            'profit' => round($collected - $expenses, Currency::STORAGE_PRECISION),
        ];
    }

    /**
     * Total revenue (invoiced) by date for the given range.
     *
     * @return array<string, float> Map of `Y-m-d` => amount
     */
    public function revenueTrendByDate(AnalyticsDateRange $range): array
    {
        [$startDate, $endDate] = $range->dateBounds();

        return $this->floatMap(
            Invoice::query()
                ->where('date', '>=', $startDate)->where('date', '<', $endDate)
                ->where('status', '!=', Status::Cancelled->value)
                ->selectRaw('DATE(date) as day')
                ->selectRaw('SUM(total_amount) as total')
                ->groupBy('day')
                ->orderBy('day')
                ->pluck('total', 'day'),
        );
    }

    /**
     * Membership metrics for the given date range.
     *
     * @return array{active_members: int, new_signups: int, renewals: int, expired_not_renewed: int}
     */
    public function membershipMetrics(AnalyticsDateRange $range): array
    {
        $referenceDate = $range->referenceDateString();
        $today = CarbonImmutable::today(AppConfig::timezone())->toDateString();

        $activeMembers = Member::query()
            ->whereHas('subscriptions', function (Builder $query) use ($referenceDate, $today): void {
                $query
                    ->notDiscarded()
                    ->whereDate('start_date', '<=', $referenceDate)
                    ->whereDate('end_date', '>=', $referenceDate)
                    ->when(
                        $referenceDate >= $today,
                        fn (Builder $current): Builder => $current->where('status', '!=', Status::Expired->value),
                    );
            })
            ->count();

        $newSignups = Member::query()
            ->whereBetween('created_at', [$range->start, $range->end])
            ->count();

        $renewals = Subscription::query()
            ->whereNotNull('renewed_from_subscription_id')
            ->whereBetween('start_date', [$range->start->toDateString(), $range->end->toDateString()])
            ->count();

        $expiredNotRenewed = Subscription::query()
            ->notDiscarded()
            ->whereBetween('end_date', [$range->start->toDateString(), $range->end->toDateString()])
            ->whereDoesntHave('renewals')
            ->count();

        return [
            'active_members' => $activeMembers,
            'new_signups' => $newSignups,
            'renewals' => $renewals,
            'expired_not_renewed' => $expiredNotRenewed,
        ];
    }

    /**
     * Count subscriptions that are expiring within the configured window.
     *
     * This is based on dates (not status), so it works even if status syncing
     * hasn't run yet.
     */
    public function expiringSubscriptionsCount(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today(AppConfig::timezone());
        $expiringDays = Helpers::getSubscriptionExpiringDays();
        $end = $today->addDays($expiringDays);

        return Subscription::query()
            ->where('start_date', '<=', $today->toDateString())
            ->whereBetween('end_date', [$today->toDateString(), $end->toDateString()])
            ->count();
    }

    /**
     * Count invoices that are currently overdue and still have due amount.
     */
    public function overdueInvoicesCount(): int
    {
        return Invoice::query()
            ->where('status', 'overdue')
            ->where('due_amount', '>', 0)
            ->count();
    }

    /**
     * Net collected by date for the given range (payments - refunds).
     *
     * @return array<string, float> Map of `Y-m-d` => amount
     */
    public function collectedTrendByDate(AnalyticsDateRange $range): array
    {
        $driver = (new InvoiceTransaction)->getConnection()->getDriverName();
        $localTime = $this->businessTimeExpression('occurred_at', $driver, $range);

        return $this->floatMap(
            $this->transactionsWithin($range)
                ->selectRaw("DATE({$localTime}) as day")
                ->selectRaw("SUM(CASE WHEN type = 'payment' THEN amount WHEN type = 'refund' THEN -amount ELSE 0 END) as net")
                ->groupBy('day')
                ->orderBy('day')
                ->pluck('net', 'day'),
        );
    }

    /**
     * Net collected by month for the given range (payments - refunds).
     *
     * @return array<string, float> Map of `Y-m` => amount
     */
    public function collectedTrendByMonth(AnalyticsDateRange $range): array
    {
        $driver = InvoiceTransaction::query()->getModel()->getConnection()->getDriverName();
        $localTime = $this->businessTimeExpression('occurred_at', $driver, $range);
        $monthExpression = $this->monthGroupExpression($localTime, $driver);

        return $this->floatMap(
            $this->transactionsWithin($range)
                ->selectRaw("{$monthExpression} as month")
                ->selectRaw("SUM(CASE WHEN type = 'payment' THEN amount WHEN type = 'refund' THEN -amount ELSE 0 END) as net")
                ->groupBy('month')
                ->orderBy('month')
                ->pluck('net', 'month'),
        );
    }

    /**
     * Expense totals by date for the given range.
     *
     * @return array<string, float> Map of `Y-m-d` => amount
     */
    public function expenseTrendByDate(AnalyticsDateRange $range): array
    {
        $driver = (new Expense)->getConnection()->getDriverName();
        $localTime = $this->businessTimeExpression('paid_at', $driver, $range);

        return $this->floatMap(
            $this->paidExpensesWithin($range)
                ->selectRaw("DATE({$localTime}) as day")
                ->selectRaw('SUM(amount) as total')
                ->groupBy('day')
                ->orderBy('day')
                ->pluck('total', 'day'),
        );
    }

    /**
     * Expense totals by month for the given range.
     *
     * @return array<string, float> Map of `Y-m` => amount
     */
    public function expenseTrendByMonth(AnalyticsDateRange $range): array
    {
        $driver = Expense::query()->getModel()->getConnection()->getDriverName();
        $localTime = $this->businessTimeExpression('paid_at', $driver, $range);
        $monthExpression = $this->monthGroupExpression($localTime, $driver);

        return $this->floatMap(
            $this->paidExpensesWithin($range)
                ->selectRaw("{$monthExpression} as month")
                ->selectRaw('SUM(amount) as total')
                ->groupBy('month')
                ->orderBy('month')
                ->pluck('total', 'month'),
        );
    }

    /**
     * Top plans by collected amount in the given range.
     *
     * Note: Table widgets that use array records require a unique `key` entry.
     *
     * @return Collection<int, array{key: string, plan_id: int, plan_name: string, collected: float, subscriptions: int}>
     */
    public function topPlansByCollected(AnalyticsDateRange $range, int $limit = 5): Collection
    {
        [$start, $end] = $range->utcBounds();

        /** @var Collection<int, object{plan_id:int, plan_name:string, collected: float, subscriptions:int}> $rows */
        $rows = Plan::query()
            ->select('plans.id as plan_id', 'plans.name as plan_name')
            ->leftJoin('subscriptions', 'subscriptions.plan_id', '=', 'plans.id')
            ->leftJoin('invoices', 'invoices.subscription_id', '=', 'subscriptions.id')
            ->leftJoin('invoice_transactions', function ($join) use ($start, $end): void {
                $join
                    ->on('invoice_transactions.invoice_id', '=', 'invoices.id')
                    ->where('invoice_transactions.occurred_at', '>=', $start)
                    ->where('invoice_transactions.occurred_at', '<', $end);
            })
            ->selectRaw("COALESCE(SUM(CASE WHEN invoice_transactions.type = 'payment' THEN invoice_transactions.amount WHEN invoice_transactions.type = 'refund' THEN -invoice_transactions.amount ELSE 0 END), 0) as collected")
            ->selectRaw('COUNT(DISTINCT subscriptions.id) as subscriptions')
            ->groupBy('plans.id', 'plans.name')
            ->orderByDesc('collected')
            ->limit($limit)
            ->get();

        return $rows->map(function (object $row): array {
            return [
                'key' => 'plan:'.(int) $row->plan_id,
                'plan_id' => (int) $row->plan_id,
                'plan_name' => (string) $row->plan_name,
                'collected' => (float) $row->collected,
                'subscriptions' => (int) $row->subscriptions,
            ];
        });
    }

    /**
     * Popular membership plans ranked by currently active subscriptions.
     *
     * Uses the workspace business date (`start_date <= today <= end_date` and
     * `Ongoing` / `Expiring` status) for both the plan ranking and total active count.
     *
     * @return array{
     *     total_active_subscriptions: int,
     *     plans: Collection<int, array{plan_id: int, name: string, amount: float, count: int}>
     * }
     */
    public function popularPlans(int $limit = 5, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today(AppConfig::timezone());
        $todayString = $today->toDateString();

        $baseQuery = Subscription::query()
            ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->whereNull('plans.deleted_at')
            ->whereDate('subscriptions.start_date', '<=', $todayString)
            ->whereDate('subscriptions.end_date', '>=', $todayString)
            ->whereIn('subscriptions.status', [
                Status::Ongoing->value,
                Status::Expiring->value,
            ]);

        $totalActiveSubscriptions = (clone $baseQuery)->count();

        /** @var Collection<int, object{plan_id: int, name: string, amount: string|float|int|null, subscriptions_count: int|string}> $rows */
        $rows = (clone $baseQuery)
            ->select('plans.id as plan_id', 'plans.name', 'plans.amount')
            ->selectRaw('COUNT(subscriptions.id) as subscriptions_count')
            ->groupBy('plans.id', 'plans.name', 'plans.amount')
            ->orderByDesc('subscriptions_count')
            ->orderByDesc('plans.amount')
            ->orderBy('plans.name')
            ->limit($limit)
            ->get();

        return [
            'total_active_subscriptions' => $totalActiveSubscriptions,
            'plans' => $rows->map(static fn (object $row): array => [
                'plan_id' => (int) $row->plan_id,
                'name' => (string) $row->name,
                'amount' => (float) ($row->amount ?? 0),
                'count' => (int) $row->subscriptions_count,
            ]),
        ];
    }

    /**
     * Expense totals by category for the given range.
     *
     * Note: Table widgets that use array records require a unique `key` entry.
     *
     * @return Collection<int, array{key: string, category: string, total: float}>
     */
    public function expenseBreakdownByCategory(AnalyticsDateRange $range, int $limit = 10): Collection
    {
        /** @var Collection<int, object{category: string, total: float}> $rows */
        $rows = $this->paidExpensesWithin($range)
            ->select('category')
            ->selectRaw('SUM(amount) as total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->limit($limit)
            ->get();

        return $rows->map(function (object $row): array {
            return [
                'key' => 'expense-category:'.(string) $row->category,
                'category' => (string) $row->category,
                'total' => (float) $row->total,
            ];
        });
    }

    /**
     * Expense category breakdown for charts with an optional "Other" bucket.
     *
     * @return Collection<int, array{category: string, total: float}>
     */
    public function expenseCategoryBreakdownForChart(AnalyticsDateRange $range, int $limit = 5): Collection
    {
        /** @var Collection<int, array{category: string, total: float}> $rows */
        $top = $this->expenseBreakdownByCategory($range, $limit)
            ->map(fn (array $row): array => [
                'category' => (string) $row['category'],
                'total' => (float) $row['total'],
            ])
            ->values();

        $allCategoriesTotal = Data::float($this->paidExpensesWithin($range)->sum('amount'));
        $otherTotal = round(max($allCategoriesTotal - Data::float($top->sum('total')), 0), 2);

        if ($otherTotal <= 0) {
            return $top;
        }

        $existingOtherIndex = $top->search(
            static fn (array $row): bool => strtolower($row['category']) === 'other'
        );

        if ($existingOtherIndex !== false) {
            $existing = $top->get($existingOtherIndex);

            $top->put($existingOtherIndex, [
                'category' => 'Other',
                'total' => round((float) ($existing['total'] ?? 0) + $otherTotal, 2),
            ]);

            return $top->values();
        }

        return $top->push([
            'category' => 'Other',
            'total' => $otherTotal,
        ]);
    }

    /**
     * @template TKey of array-key
     *
     * @param  Collection<TKey, mixed>  $values
     * @return array<TKey, float>
     */
    private function floatMap(Collection $values): array
    {
        return $values
            ->map(fn (mixed $value): float => round(Data::float($value), Currency::STORAGE_PRECISION))
            ->all();
    }
}
