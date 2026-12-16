# Setup Wizard

On a fresh installation, Gymie launches a first-time setup wizard to configure your business profile, regional preferences, and branding.

## Replaying the Wizard Locally

In a local workspace (`APP_ENV=local`), you can replay the onboarding flow without wiping your database:

```bash
php artisan gymie:setup-reset
```

Confirm the prompt, then reopen the admin dashboard as an administrator.

| Effect | Details |
| :--- | :--- |
| **Cleared** | Onboarding draft and completion flag (setup is marked pending) |
| **Preserved** | Saved business details, regional preferences, uploaded logos, and all database records |

The wizard opens prefilled with your existing settings; clicking **Finish setup** saves any updates.

::: tip
Prefer `php artisan gymie:setup-reset` over `composer run setup` when testing onboarding—`composer run setup` rebuilds the entire database.
:::
