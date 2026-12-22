# Server Deployment

Gymie includes an automated continuous deployment workflow in `.github/workflows/deploy.yml` targeting **EasyEngine v4** servers over SSH.

## Architecture Overview

- **Orchestration:** GitHub Actions via `appleboy/ssh-action`
- **Triggers:** Automatic on push to `3.x`, or manual via `workflow_dispatch` for any branch
- **Server Stack:** EasyEngine v4 (Dockerized PHP-FPM, Nginx, MariaDB)
  - Host OS runs Git operations and Vite asset builds (`npm run build`)
  - EasyEngine container (`ee shell`) runs Composer, migrations, and post-deploy Artisan commands as `www-data`

## 1. GitHub Secrets

Configure these under **Settings → Secrets and variables → Actions**:

| Secret | Required | Description |
| :--- | :---: | :--- |
| `SSH_HOST` | Yes | Server IP address or hostname |
| `SSH_USER` | Yes | SSH user (typically `root`) |
| `SSH_PRIVATE_KEY` | Yes | Private key matching the server's `authorized_keys` |
| `EE_SITE_NAME` | Yes | EasyEngine site domain / name |
| `SSH_PORT` | No | Custom SSH port (defaults to `22`) |
| `EE_SITE_DIR` | No | Custom htdocs path (defaults to `/opt/easyengine/sites/${SITE_NAME}/app/htdocs`) |
| `SSH_PASSPHRASE` | No | Private key passphrase, if set |

## 2. Server Prerequisites (One-Time)

1. **Deploy SSH Key:** Generate a dedicated key (`ssh-keygen -t ed25519 -f ~/.ssh/gymie_deploy`), add `.pub` to `/root/.ssh/authorized_keys`, and store the private key in `SSH_PRIVATE_KEY`.
2. **Git Remote:** Verify the site directory (`/opt/easyengine/sites/<site-name>/app/htdocs`) has a working `git remote` with read access to GitHub.
3. **Host Binaries:** Ensure `node`, `npm`, and `ee` are installed and available on the host.

## 3. Deployment Lifecycle

1. Load host environment (`PATH`, NVM, profiles) for non-interactive SSH.
2. Reset working tree (`git reset --hard HEAD` and `git clean -fd -e .env`) while preserving `.env`.
3. Fetch and check out the target branch (`git fetch origin <branch> && git reset --hard origin/<branch>`).
4. Build frontend assets on the host (`npm ci && npm run build`).
5. Set host ownership (`chown -R www-data:www-data .`).
6. Run `composer install --no-interaction --prefer-dist --optimize-autoloader && composer deploy-demo` inside `ee shell`.
7. Enforce `chown -R www-data:www-data .` and `chmod -R 775 storage bootstrap/cache`.
8. Reload PHP-FPM OPcache (`ee site reload <site> --php`).

## 4. Composer Deployment Scripts

| Script | Intended Use | Database Behavior |
| :--- | :--- | :--- |
| `composer deploy-demo` | Demo / staging environments | Runs `migrate:fresh --seed --force` (resets DB, seeds `test@example.com` / `test`) |
| `composer deploy` | Persistent / production environments | Runs `migrate --force` (preserves existing data) |

Both scripts link `public/storage`, generate Filament Shield permissions, upgrade Filament, publish Livewire assets, and rebuild Laravel caches (`optimize:clear` + `optimize`).

## 5. Manual Server Commands

```bash
ee shell <site-name> --command="composer deploy-demo"

cd /opt/easyengine/sites/<site-name>/app/htdocs
chown -R www-data:www-data .
chmod -R 775 storage bootstrap/cache

ee site reload <site-name> --php
```
