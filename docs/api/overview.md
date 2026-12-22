# Overview & Endpoints

Gymie includes a versioned JSON API under `/api/v1` (defined in `routes/api.php`) for integrations and external clients.

## Authentication (Sanctum Bearer Tokens)

| Action | Method & Path | Notes |
| :--- | :--- | :--- |
| Login | `POST /api/v1/auth/login` | Rate-limited (`throttle:api-login`); returns a Sanctum token |
| Current user | `GET /api/v1/me` | Always includes `roles` and `permissions` |
| Logout | `POST /api/v1/auth/logout` | Revokes the current bearer token |

### Example

```bash
# 1. Obtain a token
curl -sX POST "$APP_URL/api/v1/auth/login" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"email":"user@example.com","password":"password"}'

# 2. Call an authenticated endpoint
curl -s "$APP_URL/api/v1/me" \
  -H "Accept: application/json" \
  -H "Authorization: Bearer <token>"
```

::: info
The API is **bearer-token only**. An active Filament browser session does not authenticate API requests.
:::

For user endpoints other than `/api/v1/me`, permissions are included only when requested:

- `GET /api/v1/users?include=permissions`
- `GET /api/v1/users?include_permissions=1`

## Querying & Filtering

Index endpoints support allowlisted query parameters powered by `spatie/laravel-query-builder`:

| Parameter | Example | Behavior |
| :--- | :--- | :--- |
| Search | `?q=john` | Full-text / keyword search across allowlisted fields |
| Pagination | `?page=2&per_page=25` | Paginated collection response |
| Multi-sort | `?sort=-created_at,name` | Prefix `-` for descending |
| Soft deletes | `?trashed=with` or `?trashed=only` | Include or isolate trashed records (where supported) |
| Includes | `?include=service,subscription.member` | Eager-load allowlisted relationships |
| Filters | `?filter[status]=active` | Exact or allowlisted filter match |
| Date ranges | `?filter[date]=2026-03-01..2026-03-31` | Inclusive range for date/datetime filters |

Allowlists (`searchable`, `sortable`, `includes`, `filters`) are declared per resource in `app/Services/Api/Schemas/*Schema.php` via `::queryRules()`.

## Available Endpoints (`/api/v1`)

All endpoints below require `auth:sanctum` unless noted:

| Resource | Endpoints |
| :--- | :--- |
| **Settings** | `GET /settings`, `PUT /settings` |
| **Analytics** | `GET /analytics/financial`, `/membership`, `/cashflow-trend`, `/expense-categories`, `/top-plans`, `/recent-transactions` |
| **Roles & Permissions** | `GET /roles`, `GET /permissions` |
| **Users** | `apiResource('users')`, `POST /users/{user}/restore`, `DELETE /users/{user}/force` |
| **Members** | `apiResource('members')`, `POST /members/{member}/restore`, `DELETE /members/{member}/force` |
| **Services** | `apiResource('services')`, `POST /services/{service}/restore`, `DELETE /services/{service}/force` |
| **Plans** | `apiResource('plans')`, `POST /plans/{plan}/restore`, `DELETE /plans/{plan}/force` |
| **Subscriptions** | `apiResource('subscriptions')`, `POST /subscriptions/{subscription}/restore`, `DELETE /subscriptions/{subscription}/force`, `POST /subscriptions/{subscription}/renew` |
| **Invoices** | `apiResource('invoices')`, `POST /invoices/{invoice}/restore`, `DELETE /invoices/{invoice}/force`, `GET /invoices/{invoice}/pdf`, `GET /invoices/{invoice}/pdf/download` |
| **Invoice Transactions** | `GET /invoices/{invoice}/transactions`, `POST /invoices/{invoice}/transactions` |
| **Expenses** | `apiResource('expenses')` |
| **Enquiries** | `apiResource('enquiries')`, `POST /enquiries/{enquiry}/restore`, `DELETE /enquiries/{enquiry}/force`, `GET /enquiries/{enquiry}/follow-ups`, `POST /enquiries/{enquiry}/follow-ups` |
| **Follow-ups** | `apiResource('follow-ups')`, `POST /follow-ups/{followUp}/restore`, `DELETE /follow-ups/{followUp}/force` |

## Idempotency (`Idempotency-Key`)

When recording an offline invoice payment or refund via `POST /api/v1/invoices/{invoice}/transactions`:

- Send an `Idempotency-Key` header and reuse it **only** when retrying the same submission on the same invoice.
- Retrying returns the original transaction; changing payload details returns a validation error.
- Use a new key for a separate transaction, even if the amount is identical.
- Requests without `Idempotency-Key` are not deduplicated.

## Breaking Changes (3.0 Beta)

- Removed the invoice transaction deletion endpoint to prevent permanent loss of payment history.
