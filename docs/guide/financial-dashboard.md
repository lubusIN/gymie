# Financial Dashboard

This guide explains how Gymie calculates financial metrics across the dashboard, resource lists, and Analytics API, along with timestamp and correction rules.

## Metric Definitions

| Metric | Definition | Date Basis |
| :--- | :--- | :--- |
| **Net revenue** | Non-cancelled invoice totals (after discounts, including tax) minus refunds on those invoices recorded through period end, floored at `0`. **Not cash received.** | Invoice date |
| **Total collected** | Recorded payments minus refunds. Can be negative. Cashflow uses this same definition. | Transaction time |
| **Expenses** | Paid expenses (in cashflow and profit). *Note: the Expenses list groups by expense date.* | Payment time |
| **Net profit / loss** | Net collections (`Total collected`) minus paid expenses. | Payment / transaction time |
| **Outstanding now** | Current amount due on issued, partial, and overdue invoices dated through today. Does **not** change with the dashboard date range and is not a historical balance. | Current balance (through today) |

- The **Invoices list** shows current balances for invoices within its selected date range.
- The **Analytics API** keeps the metric key `outstanding` with the same current-balance meaning as the dashboard.

## Timezones & UTC Storage

- Payment and expense timestamps are grouped by the **workspace timezone** for reporting.
- New payment and expense timestamps are written in **UTC**.
- Gymie configures MySQL and MariaDB sessions to `+00:00` without altering the server timezone or the workspace reporting timezone. Custom database connections should preserve this behavior.

::: warning Legacy Timestamps
Older records saved without an offset cannot be reliably distinguished from UTC records or assigned their original timezone. They remain unchanged and are read as UTC, so entries near day or month boundaries may appear in an adjacent reporting period. Verify questionable entries against source records rather than applying a blanket timezone migration.
:::

## Reversing Expense Payments

Reversing a mistakenly recorded expense payment corrects spend in the original payment period:

- Returns the expense status to **Pending**.
- Logs the previous payment details, reason, and actor.
- Does not move money.

## Offline Payment & Refund Idempotency

When recording an offline invoice payment or refund via the API:

- Send an `Idempotency-Key` header and reuse it **only** when retrying the exact same submission on the same invoice.
- A retry returns the original transaction; changing payload details returns a validation error.
- Use a fresh key for a separate transaction, even if the amount is identical.
- Requests without `Idempotency-Key` are not deduplicated.

::: info
Rolling back the submission-key migration removes replay protection for existing transactions without deleting the transactions themselves.
:::
