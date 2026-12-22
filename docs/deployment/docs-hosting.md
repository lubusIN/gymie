# Docs Hosting

The documentation site in `docs/` is built with [VitePress](https://vitepress.dev/) and hosted on **Cloudflare Pages** at **`docs.gymie.in`**.

## Local Commands

```bash
npm --prefix docs install   # Install VitePress dependencies
npm --prefix docs run dev   # Start local dev server
npm --prefix docs run build # Build static output to docs/.vitepress/dist
npm --prefix docs run preview # Preview built site locally
```

## Cloudflare Pages Setup

1. In the **Cloudflare Dashboard**, go to **Workers & Pages → Create → Pages → Connect to Git**.
2. Select `lubusIN/gymie` and production branch `3.x`.
3. Set build options:
   - **Framework preset:** `VitePress` (or `None`)
   - **Root directory:** `docs`
   - **Build command:** `npm run build`
   - **Build output directory:** `.vitepress/dist`
   - **Environment variable:** `NODE_VERSION` = `22`
4. Bind **`docs.gymie.in`** under **Custom domains**.

::: tip
Keeping `docs/package.json` separate from the root `package.json` ensures Cloudflare Pages only installs VitePress, while the main Laravel app's CI/CD builds remain unaffected.
:::
