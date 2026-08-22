# AutoWash Manager

Premium Car Wash Management System for WordPress.

**Status:** Phase 1 — Foundation. No business features yet.

[`ARCHITECTURE.md`](ARCHITECTURE.md) is the single source of truth for this
project. Read it before changing anything, and update it before considering any
phase complete.

---

## Requirements

| | Minimum |
|---|---|
| PHP | 8.2 |
| WordPress | 6.4 |
| MySQL | 5.7 (InnoDB required — transactions are used) |
| Composer | 2.x (development only) |

---

## Getting started

```bash
composer install
```

The repository is **not** directly installable as a plugin: `vendor/` is
generated, and the release build namespace-scopes any third-party code
(ADR-005). Run `composer install` after cloning.

### Run it on WordPress

To try the plugin against a real WordPress + MySQL — with the React web app
(`webapp/`) served live by the REST API — see
[`docs/running-on-wordpress.md`](docs/running-on-wordpress.md). The short
version, using the bundled Docker setup:

```bash
composer install
cd webapp && npm ci && npm run build && cd ..
docker compose up -d          # WordPress at http://localhost:8080 (admin/admin)
```

The plugin activates automatically, migrates the schema, and seeds a default
branch, so **AutoWash → Web App** shows live data straight away.

---

## Quality gates

Run everything:

```bash
composer qa
```

Or individually:

```bash
composer lint     # recursive php -l
composer layers   # layer dependency rules (ARCHITECTURE.md §7)
composer cs       # PSR-12 + WPCS security ruleset
composer stan     # PHPStan level 8
composer test     # PHPUnit
```

All five run in CI on every push and pull request.

---

## Architecture in one screen

```
Presentation  (Admin · Frontend · Rest)   thin adapters, no business logic
      ↓
Application   (services, use cases, DTOs)
      ↓
Domain        (entities, value objects, repository interfaces)
      ↑
Infrastructure (wpdb, HTTP, notification channels)  implements Domain contracts
```

**The rule that matters most:** `Domain` depends on nothing — not on
Infrastructure, not on WordPress. It must run with WordPress unloaded. This is
enforced by `bin/check-layers.php`, which fails the build on violation.

---

## Conventions you will hit immediately

- `declare(strict_types=1);` in every file except `autowash-manager.php`.
- **Never modernise `autowash-manager.php`.** It is deliberately PHP 7.0-parseable
  so an unsupported host gets an admin notice instead of a white screen. The file
  explains this at the top.
- Money is stored as **integer minor units** (2550 = 25.50). Never float.
- Timestamps are stored **UTC**. Convert at the presentation boundary only.
- Never call `add_action()` in a constructor — implement `SubscriberInterface`.
- Never inject the container into a class. Constructor-inject dependencies.
- Every business table gets a `branch_id` (ADR-008).

---

## Adding things

**A new service:** bind it in the relevant provider under `src/Core/Provider/`.
Bind the interface via `alias()`, never the concrete class.

**A new hook:** implement `SubscriberInterface` and register the class in a
provider's `boot()`.

**A new migration:** add a class under `src/Database/Migration/Version/`, then
register it in `DatabaseProvider`. A migration that is not registered never runs.
**Once shipped, a migration is immutable** — correct mistakes with a new one.

**A new domain event:** extend `AbstractDomainEvent`, then document it in
ARCHITECTURE.md §11 including its dispatcher and every listener. An undocumented
listener makes system behaviour unpredictable from reading the code.

---

## Licence

Proprietary. All rights reserved.
