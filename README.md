<p align="center"><img width="160" src=".github/assets/logo.svg"></p>

![Gymie](.github/assets/banner.png)

[![Getting Started Wiki](https://img.shields.io/badge/Documentation-000?style=for-the-badge&logo=googledocs&logoColor=fff)](https://docs.gymie.in)
 [![Launch Playground](https://img.shields.io/badge/Launch%20Playground-0052FF?style=for-the-badge&logo=data:image/svg+xml;base64,IDxzdmcgeG1sbnM9Imh0dHA6Ly93d3cudzMub3JnLzIwMDAvc3ZnIiB3aWR0aD0iMTgiIGhlaWdodD0iMTgiIHZpZXdCb3g9IjAgMCA0OCA0OCIgZmlsbD0ibm9uZSI+CiAgICAgIDxwYXRoIGQ9Ik03IDM0IEgxMiBDMTggMzQgMTkgMTUgMzEgMTUgSDQwIiBzdHJva2U9IiNGRkZGRkYiIHN0cm9rZS13aWR0aD0iNS41IiBzdHJva2UtbGluZWNhcD0icm91bmQiIHN0cm9rZS1saW5lam9pbj0icm91bmQiIC8+CiAgICAgIDxwYXRoIGQ9Ik0yOSAzNCBINDAiIHN0cm9rZT0iI0ZGRkZGRiIgc3Ryb2tlLXdpZHRoPSI1LjUiIHN0cm9rZS1saW5lY2FwPSJyb3VuZCIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCIgLz4KPC9zdmc+&logoSize=auto)](https://playground.gymie.in/)

## Overview

Gymie is a Laravel-based web application for gym & club management, built with Filament and Livewire. Built for businesses that want clarity, ownership, and modern tools without the chaos of daily operations.

## Requirements

- PHP `>= 8.4`
- Composer `v2` & Node.js / npm
- Laravel `^13.0` • Filament `5.x` • Livewire `4.x`
- Laravel Herd *(optional for local development)*

## Quick Start

### 1. Clone & install dependencies

```bash
git clone git@github.com:lubusIN/gymie.git
cd gymie
composer install
npm install && npm run build
```

### 2. Prepare environment

```bash
composer run prepare-env
```

Update `.env` with your database credentials and `APP_URL`:

```env
APP_URL=https://gymie.test
```

### 3. Set up the database

Choose the setup that fits your environment:

- **Blank Setup (Production / Clean Start):**
  ```bash
  composer run setup
  ```
  Prompts you to create an admin user, runs migrations, and seeds world data.

- **Demo Setup (Local / Evaluation Only):**
  ```bash
  composer run setup-demo
  ```
  > [!CAUTION]
  > Resets the database and seeds demo data. Use only in local or demo environments.
  >
  > Demo login: `test@example.com` / `test`

### 4. Start developing

Run the app server (or use Laravel Herd), queue worker, and Vite watcher:

```bash
composer run dev
```

Or run individual processes (`php artisan serve`, `php artisan queue:work`, `php artisan schedule:work`).

## Documentation

Full guides, technical references, and operational docs live at **[docs.gymie.in](https://docs.gymie.in)**:

- **[Installation & Troubleshooting](https://docs.gymie.in/getting-started/installation):** Detailed setup, `.env` options, memory limits, and seeder tips
- **[First-Time Setup Wizard](https://docs.gymie.in/getting-started/onboarding-wizard):** Replaying onboarding locally with `gymie:setup-reset`
- **[Financial Dashboard Figures](https://docs.gymie.in/guide/financial-dashboard):** Revenue, collections, expenses, outstanding balances, and UTC rules
- **[Developer Guide](https://docs.gymie.in/developer/local-development):** Local services, queue/scheduler setup, Pint formatting, and Pest tests
- **[JSON API (v1)](https://docs.gymie.in/api/overview):** Sanctum bearer-token auth, query filtering, and idempotency keys
- **[Deployment Guide](https://docs.gymie.in/deployment/server-deployment):** Automated EasyEngine v4 deployments & Cloudflare Pages docs hosting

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
