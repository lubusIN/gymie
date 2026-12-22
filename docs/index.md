# Gymie

Open-source gym and club management software. Run it on your own server to manage members, subscriptions, attendance, invoicing, and expenses from one dashboard.

::: tip Try it before installing
Spin up the hosted **[Live Playground](https://playground.gymie.in/)** to explore Gymie in your browser, or visit **[www.gymie.in](https://www.gymie.in)**.
:::

## Guides & References

<div class="doc-cards">
  <a class="doc-card" href="/getting-started/installation">
    <div class="doc-card-title">Install Gymie</div>
    <p class="doc-card-desc">Check requirements, configure your environment, and initialize your database.</p>
  </a>
  <a class="doc-card" href="/getting-started/onboarding-wizard">
    <div class="doc-card-title">Onboarding Wizard</div>
    <p class="doc-card-desc">Set up your gym profile, or replay onboarding anytime locally.</p>
  </a>
  <a class="doc-card" href="/guide/financial-dashboard">
    <div class="doc-card-title">Financial Reporting</div>
    <p class="doc-card-desc">See how revenue, collections, expenses, and outstanding balances work.</p>
  </a>
  <a class="doc-card" href="/developer/local-development">
    <div class="doc-card-title">Local Development</div>
    <p class="doc-card-desc">Run the server, background queues, scheduled tasks, and test suite.</p>
  </a>
  <a class="doc-card" href="/api/overview">
    <div class="doc-card-title">JSON API</div>
    <p class="doc-card-desc">Authenticate with tokens and query resources with filters and sorting.</p>
  </a>
  <a class="doc-card" href="/deployment/server-deployment">
    <div class="doc-card-title">Deployment</div>
    <p class="doc-card-desc">Ship Gymie with EasyEngine and host docs on Cloudflare Pages.</p>
  </a>
</div>

## Quick Start

```bash
git clone git@github.com:lubusIN/gymie.git
cd gymie
composer install && npm install && npm run build
composer run setup-demo
composer run dev
```

See [Installation & Setup](/getting-started/installation) for production setup and configuration details.
