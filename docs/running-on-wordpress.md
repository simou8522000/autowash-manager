# Running AutoWash Manager on WordPress

This guide takes the plugin from a fresh clone to a working Car Wash SaaS
admin inside WordPress — the React web app (`webapp/`) served live by the
plugin's REST API, authenticated by the WordPress session.

There are two paths:

- **A. One command, locally** — Docker spins up WordPress + MySQL with the
  plugin already active. Best for trying it out.
- **B. Your own WordPress** — install the plugin folder into an existing
  site. Best for a real deployment.

Both need the two generated artifacts built first, because neither is
committed to the repository (`vendor/` is namespace-scoped by the release
build per ADR-005; `webapp/dist/` is a Vite build output).

---

## 0. Build the two generated artifacts (both paths)

From the repository root:

```bash
# 1. PHP dependencies (the plugin's autoloader lives in vendor/)
composer install

# 2. The embedded web app (the wp-admin “Web App” screen serves webapp/dist/)
cd webapp
npm ci
npm run build
cd ..
```

If you skip step 2, the plugin still activates and the REST API still works —
the **AutoWash → Web App** screen simply shows a notice telling you to run the
build. Everything else (the classic wp-admin screens) works without it.

---

## A. One command, locally (Docker)

Requirements: Docker with Compose v2 (`docker compose`, not the old
`docker-compose`).

```bash
docker compose up -d
docker compose logs -f wp-cli    # wait for “AutoWash Manager activated.”
```

Then open **http://localhost:8080/wp-admin** and log in with **admin /
admin**. The plugin is already active, the schema is migrated, and a default
branch has been seeded (see “What activation does” below), so you can go
straight to **AutoWash → Web App**.

The web app is served from the plugin build you made in step 0. After changing
frontend code, rebuild it and refresh:

```bash
cd webapp && npm run build && cd ..
```

Tear it all down (and wipe the database) with:

```bash
docker compose down -v
```

`docker-compose.yml` at the repository root is a **developer convenience
only** — it is not used by CI and is not part of the distributable plugin.

---

## B. Your own WordPress

Requirements (from the project README): PHP 8.2+, WordPress 6.4+, MySQL 5.7+
with InnoDB (the plugin uses transactions). MariaDB 10.4+ works too.

1. Build the two artifacts (section 0).
2. Copy the whole repository into `wp-content/plugins/autowash-manager/` on the
   site — including `vendor/` and `webapp/dist/`. (For a clean package, copy
   everything except `node_modules/`, `.git/`, and the `tests/` directory.)
3. In wp-admin, go to **Plugins** and activate **AutoWash Manager**.
4. Open **AutoWash → Web App**.

---

## What activation does

Activating the plugin runs, in order:

1. **Schema migration** — creates every table (bookings, customers, vehicles,
   services, staff, payments, inventory, loyalty, coupons, …). Migrations are
   forward-only (ADR-004).
2. **Default-branch seeding** — every record belongs to a branch (ADR-008), so
   a single default branch is created from the site's own name, timezone and
   currency. This is idempotent and never throws: reactivating does not
   duplicate it. It is why the web app shows data the moment you open it,
   with no setup step.
3. **Capability install** — the `awm_*` capabilities are granted to
   administrators, which is what gates both the wp-admin screens and the REST
   API.

---

## How the web app talks to WordPress

The same `webapp/` build runs in two modes with no code change:

- **Standalone (mock data)** — `npm run dev`, served by Vite at
  `http://localhost:5173`. No WordPress; data is in-memory sample data.
- **Embedded (live data)** — mounted by the plugin in wp-admin. The
  `AppScreen` localizes an `awmApp` global carrying the REST base and a nonce;
  the app detects it and switches to the live REST API automatically.

The REST surface is namespaced `autowash/v1` and lives under
`/wp-json/autowash/v1/*`. Every route is branch-scoped and gated on the same
capability as its matching admin screen. The full endpoint list — reads and
writes — is in [`webapp-integration.md`](webapp-integration.md).

A quick check that the API is live (run while logged in, or it returns 401):

```
GET http://localhost:8080/wp-json/autowash/v1/dashboard/summary
```

---

## Troubleshooting

| Symptom | Cause / fix |
|---|---|
| **Web App** screen shows a “build” notice | `webapp/dist/` is missing — run section 0 step 2. |
| Fatal error on activation about a missing class | `vendor/` is missing — run `composer install`. |
| REST calls return `401` | You are not logged in, or the nonce expired — reload wp-admin. |
| REST calls return `409 no_branch` | The default branch failed to seed; create one under **AutoWash → Branches** and reload. |
| `docker compose` can't pull images | Check network/proxy; the images are `mysql:8.0`, `wordpress:6-php8.2-apache`, `wordpress:cli-php8.2`. |
