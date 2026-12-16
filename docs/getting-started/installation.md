# Installation

Gymie is a standalone Laravel application for gym and club management. Try it online at [playground.gymie.in](https://playground.gymie.in/) or install it locally / on your own server.

## Requirements

- **PHP** `>= 8.4`
- **Composer** `v2`
- **Node.js & npm**
- **Database:** MySQL / MariaDB (or SQLite for local testing)
- **Stack:** Laravel `^13.0`, Filament `5.x`, Livewire `4.x`
- **Optional:** Laravel Herd for local development

## Installation Steps

### 1. Clone & install dependencies

```bash
git clone git@github.com:lubusIN/gymie.git
cd gymie
composer install
npm install && npm run build
```

### 2. Prepare `.env` & storage

```bash
composer run prepare-env
```

This copies `.env.example` to `.env` (if missing), clears the config cache, generates `APP_KEY`, and links `public/storage`.

### 3. Configure environment variables

Update `.env` for your environment. Key settings from `.env.example`:

| Variable | Default | Purpose |
| :--- | :--- | :--- |
| `APP_URL` | `http://localhost` | Base URL (e.g. `https://gymie.test`) |
| `DB_CONNECTION` | `mysql` | Database driver (`mysql`, `mariadb`, `sqlite`) |
| `DB_DATABASE` | `gymie` | Database name |
| `DB_USERNAME` / `DB_PASSWORD` | `root` / *(empty)* | Database credentials |
| `QUEUE_CONNECTION` | `database` | Queue driver (`database`, `redis`, `sync`) |
| `CACHE_STORE` | `database` | Cache store (`database`, `redis`, `file`) |
| `MAIL_MAILER` | `log` | Mail transport (`log` for local, `smtp` for production) |

### 4. Set up the database

#### Option A: Blank Setup (Recommended for Production)

```bash
composer run setup
```

::: info
Prompts you in the terminal to create an administrator account.
:::

Runs `prepare-env`, executes fresh migrations, seeds world data (`WorldSeeder`: countries, states, cities), creates a Filament super-admin user with Shield permissions, and prepares the workspace for the first-time setup wizard.

#### Option B: Demo Setup (Local / Evaluation Only)

```bash
composer run setup-demo
```

::: danger
Runs `migrate:fresh --seed` and **erases all existing data**. Never run this in production.
:::

- **Email:** `test@example.com`
- **Password:** `test`

## Troubleshooting

### PHP Memory Limit

If Composer, migrations, or PDF generation hit memory limits, raise `memory_limit` in `php.ini`:

```ini
memory_limit = 512M
```

### Seeder Performance

`WorldSeeder` inserts a large dataset of countries, states, and cities. On production servers, avoid full demo seeding and run only required seeders:

```bash
php artisan db:seed --class=WorldSeeder
```
