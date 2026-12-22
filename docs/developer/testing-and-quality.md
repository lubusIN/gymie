# Testing & Quality

## Test Suite (Pest)

Run the full Pest test suite:

```bash
composer run test
# or
php artisan test --compact
```

CI runs the suite on every pull request and push to `3.x` against both **SQLite** and **MySQL 8.4** on PHP 8.4.

## Code Style (Laravel Pint)

Format PHP files before committing:

```bash
vendor/bin/pint
```

## Dependency Security Audit

Check `composer.lock` for known advisories:

```bash
composer run security-audit
```
