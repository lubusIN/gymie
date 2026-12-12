<p align="center"><img width="160" src=".github/assets/logo.svg"></p>

![Gymie](.github/assets/banner.png)

[![Launch Playground](https://img.shields.io/badge/Launch%20Playground-0052FF?style=for-the-badge&logo=data:image/svg+xml;base64,IDxzdmcgeG1sbnM9Imh0dHA6Ly93d3cudzMub3JnLzIwMDAvc3ZnIiB3aWR0aD0iMTgiIGhlaWdodD0iMTgiIHZpZXdCb3g9IjAgMCA0OCA0OCIgZmlsbD0ibm9uZSI+CiAgICAgIDxwYXRoIGQ9Ik03IDM0IEgxMiBDMTggMzQgMTkgMTUgMzEgMTUgSDQwIiBzdHJva2U9IiNGRkZGRkYiIHN0cm9rZS13aWR0aD0iNS41IiBzdHJva2UtbGluZWNhcD0icm91bmQiIHN0cm9rZS1saW5lam9pbj0icm91bmQiIC8+CiAgICAgIDxwYXRoIGQ9Ik0yOSAzNCBINDAiIHN0cm9rZT0iI0ZGRkZGRiIgc3Ryb2tlLXdpZHRoPSI1LjUiIHN0cm9rZS1saW5lY2FwPSJyb3VuZCIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCIgLz4KPC9zdmc+&logoSize=auto)](https://playground.gymie.in/)

## Overview
Laravel based web application for gym & club management. Currently being used by many fitness centers. For more information, visit - https://www.gymie.in

## Requirements

-   PHP >= 8.4
-   Laravel Framework ^13.0
-   Filament Admin Panel 5.x
-   Livewire 4.x
-   nnjeim/world ^1.1
-   barryvdh/laravel-dompdf ^3.1
-   Laravel Herd _(optional for local development)_

## Installation

To set up Gymie, follow these steps:

### 1. Clone the Repository

Clone the repository to your local system:

```bash
git clone git@github.com:lubusIN/gymie.git
```

### 2. Go to folder

```bash
cd gymie
```

### 3. Install dependencies

```bash
composer install
```

### 4. Prepare the environment

Run the following script to prepare your environment:

```bash
composer run prepare-env
```

This will:

-   Copy `.env.example` to `.env` (if missing)
-   Clear config cache
-   Generate application key
-   Create a symbolic link to the storage folder

### 5. Configure the `.env` file

-   Set your database credentials.
-   Update other relevant configuration values.
-   Set your application URL:
    ```env
    APP_URL=https://gymie.test
    ```

### 6. Database Setup

You can set up the database in one of two ways, depending on your requirements:

**Option 1: Blank Setup (Recommended for Production)**

Run the following command:

```bash
composer run setup
```

> [!NOTE]
> This command will prompt you to create an admin user via the terminal.

This will:

-   Set up the environment (.env, app key, storage link)
-   Run a fresh migration to create database tables
-   Seed the world data (countries, states, cities)
-   Create a default Filament admin user

**Option 2: Demo Setup**

If you want to explore the system with all demo data preloaded, use:

```bash
composer run setup-demo
```

This command will:

-   Reset the database
-   Seed all available demo data
-   Prepare the environment automatically

> [!CAUTION]
> This process will erase all existing data. Use it only in a local or demo environment.

Login credentials:

```bash
Email: test@example.com
Password: test
```

## Financial dashboard figures

- **Net revenue** is non-cancelled invoice totals (after discounts, including invoice tax) for the selected invoice dates, less refunds on those invoices recorded through the end of the period, with a minimum of zero. This is not cash received.
- **Total collected** is recorded payments minus refunds by transaction time. It can be negative. Cashflow uses the same date range and payment/refund definition.
- **Expenses** in cashflow and profit are paid expenses by payment time. The Expenses list instead groups records by expense date. **Net profit / loss** is net collections less those paid expenses.
- **Outstanding now** is the current amount due on issued, partial and overdue invoices dated through today. It does not change with the dashboard date range and is not a historical balance. The Invoices list shows current balances for the invoices in its selected date range.

Payment and expense timestamps are grouped by the workspace timezone. The existing Analytics API keeps the metric key `outstanding`, with the same current-balance meaning as the dashboard.

New payment and expense timestamps are written in UTC. Gymie configures its MySQL and MariaDB sessions to use `+00:00` without changing the server timezone or the workspace’s reporting timezone. Custom database connections should preserve this setting. Older records saved without an offset can’t be reliably distinguished from UTC records or assigned their original timezone. They are left unchanged and read as UTC, so some older entries near a day or month boundary may appear in a different reporting period. Verify questionable entries against original records; do not apply a blanket timezone correction.

Reversing a mistakenly recorded expense payment corrects spend in the original payment period. It returns the expense to Pending and logs the previous payment details, reason and actor. It does not move money.

When recording an offline invoice payment or refund through the API, send an `Idempotency-Key` header and reuse it only when retrying the same submission on the same invoice. A retry returns the original transaction; changing its details returns a validation error. Use a new key for a separate transaction, even if the amount is identical. Clients that omit the key are not deduplicated. Rolling back the submission-key migration removes replay protection for existing transactions, without removing the transactions themselves.

## Troubleshooting

**Memory Errors**

Ensure PHP has enough memory allocated. Edit your php.ini:

```ini
memory_limit = 512M
```

**Seeder Performance**

Seeders (like WorldSeeder) can add significant data and slow down performance. For production, avoid full seeding and run only necessary seeders:

```bash
php artisan db:seed --class=WorldSeeder
```

## Development

### 1. Start the development server:

```bash
php artisan serve
```

Or with Laravel Herd:

```bash
herd
```

### 2. Start the queue worker

To process background jobs:

```bash
php artisan queue:work
```

### 3. Start the Laravel scheduler

```bash
php artisan schedule:work
```

> [!NOTE]
> The scheduler must be running continuously to trigger time-based tasks (e.g., status updates).
>
> If those tasks dispatch queued jobs (like import/export or notifications), then the queue worker must also be running to process them.

### Replay the first-time setup wizard

To test onboarding in a local workspace (`APP_ENV=local`), run:

```bash
php artisan gymie:setup-reset
```

Confirm the reset, then reopen the dashboard as an administrator. The command clears only the onboarding draft and marks setup as pending. Saved business details, regional preferences, uploaded logos, and application database records are preserved. The wizard opens with your saved settings prefilled; clicking **Finish setup** saves any changes you make.

You can run the command again to replay the wizard. Use it instead of rerunning `composer setup`, which rebuilds the database.

## API (JSON, v1)

Gymie ships with a versioned JSON API under `routes/api.php` for integrations.

### Authentication (Sanctum Bearer Tokens)

-   Login: `POST /api/v1/auth/login`
-   Current user: `GET /api/v1/me`
-   Logout: `POST /api/v1/auth/logout`

Example:

```bash
curl -sX POST "$APP_URL/api/v1/auth/login" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"email":"user@example.com","password":"password"}'
```

Use the returned token:

```bash
curl -s "$APP_URL/api/v1/me" \
  -H "Accept: application/json" \
  -H "Authorization: Bearer <token>"
```

Notes:

-   The API is bearer-token only. Being logged into Filament in the browser does not authenticate API requests.
-   `/api/v1/me` always includes roles and permissions. Other user endpoints include permissions only when requested:
    -   `GET /api/v1/users?include=permissions` or `GET /api/v1/users?include_permissions=1`

### Index Query Parameters (Rich Filtering)

All index endpoints support allowlisted query params:

-   Search: `?q=...`
-   Pagination: `?page=...&per_page=...`
-   Sort (multi-sort): `?sort=-created_at,name`
-   Soft deletes (where supported): `?trashed=with|only`
-   Includes (allowlisted): `?include=service,subscription.member`
-   Filters (allowlisted): `?filter[field]=value`
    -   Range syntax for date/datetime: `?filter[date]=2026-03-01..2026-03-31`

Allowlists (searchable/sortable/includes/filters) are defined per resource in:

-   `app/Services/Api/Schemas/*Schema.php` via `::queryRules()`

## Support

This is an open-source project built and maintained by [LUBUS](https://lubus.in) in our own time alongside client work. We respond when we can, and clear, reproducible reports get the fastest answers.

* **Community Help:** Have a question, hit a bug, or want to suggest a feature? [Open an issue](../../issues) or [start a discussion](../../discussions) and we’ll point you in the right direction.
* **Commercial Support:** Need dedicated assistance, custom development, or priority support for your organization? [Book a call](https://book.lubus.in/).
* **Sponsor:** This project stays open and free. If it saves you time or powers your work, [sponsoring on GitHub](https://github.com/sponsors/lubusIN) buys us more time to ship improvements, fix issues faster, and share more tools with the community.

## Contributing

Contributions are welcome!

* **Guidelines:** Review our [Contributing Guidelines](https://github.com/lubusIN/.github/blob/main/CONTRIBUTING.md) before getting started.
* **Security:** Found a vulnerability? Please follow our [Security Policy](https://github.com/lubusIN/.github/blob/main/SECURITY.md) instead of opening a public issue.

## More Laravel Tools

Explore more open-source tools we're building for the Laravel ecosystem.

<table>
  <tr>
    <td width="50%" valign="top">
      <a href="https://github.com/lubusIN/laravel-playground">
        <img src="https://raw.githubusercontent.com/lubusIN/laravel-playground/master/.github/assets/logo.svg" alt="Laravel Playground" height="50">
      </a>
      <br>
      Run and experiment with Laravel entirely in your browser.
    </td>
    <td width="50%" valign="top">
      <a href="https://github.com/lubusIN/laravel-decomposer">
        <img src="https://raw.githubusercontent.com/lubusIN/laravel-decomposer/master/.github/assets/logo.svg" alt="Laravel Decomposer" height="50">
      </a>
      <br>
      Decompose and inspect your Laravel application environment, packages, and server details.
    </td>
  </tr>
</table>

[Explore all LUBUS projects →](https://github.com/lubusIN)

## Meet Your Artisans

[LUBUS](https://lubus.in/?utm_source=github&utm_medium=open-source&utm_campaign=laravel-gymie-v3) is a web design agency based in Mumbai.

<a href="https://book.lubus.in/">
<img src="https://raw.githubusercontent.com/lubusIN/.github/refs/heads/main/profile/banner.png" />
</a>

## License

Gymie is an open-sourced saas licensed under the [MIT license](LICENSE)
