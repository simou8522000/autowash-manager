# AutoWash Manager — Architecture

**Product:** AutoWash Manager — Car Wash Management System for WordPress
**Document status:** Living document — single source of truth
**Plugin version:** 0.1.0 (pre-release)
**Current phase:** Phase 2 — aggregate-infrastructure refactor (implemented, awaiting review)
**Schema version:** 1.3.0
**Last updated:** 2026-07-23

---

## How to use this document

This document is normative, not descriptive. Where the code and this document
disagree, that is a defect in one of them and must be resolved before the phase
is considered complete.

Rules of engagement:

1. No architectural decision is "made" until it appears in the [ADR](#4-architectural-decisions-adr) section.
2. Every phase ends by updating this document, including the [Decision Log](#18-decision-log).
3. ADRs are append-only. A decision that changes is **superseded**, never edited
   in place — the history of *why* is as valuable as the current state.

### ADR status legend

| Status | Meaning |
|---|---|
| **Accepted** | Decided and binding. Code must conform. |
| **Proposed** | Recommended by engineering, awaiting product sign-off. Not yet binding. |
| **Superseded** | Replaced by a later ADR. Retained for history. |
| **Deprecated** | No longer applies; not replaced. |

> **Open items as of this revision:** none. ADR-011 and ADR-012 were accepted on
> 2026-07-22; all binding.

### When something deserves an ADR

An ADR log is only valuable if every entry earns its place. The test is
longevity: **"will this decision still matter, and be expensive to reverse, two
years from now?"**

Create or update an ADR only when the decision is hard to reverse *and* touches
one of:

- overall architecture or a new architectural pattern,
- dependency direction, or an architectural / module boundary,
- database or persistence strategy,
- event or repository strategy,
- a public extension point or integration strategy,
- long-term scalability.

If the change could be implemented differently later **without major refactoring
or a data migration**, it is not an ADR. It belongs in:

| Kind of decision | Home |
|---|---|
| New module, migration, repository, tests, fixes, refactors, perf | [`CHANGELOG.md`](CHANGELOG.md) |
| Mapping, validation, serialization, repository behaviour, testing notes | `docs/modules/<module>.md` |
| Architecture evolution, new pattern, superseded decision | this document (ADR + [Decision Log](#19-decision-log)) |

When in doubt, ask before minting an ADR. This governance applies to every phase
unless product overrides it.

---

## Table of contents

1. [Project Vision](#1-project-vision)
2. [Core Principles](#2-core-principles)
3. [System Overview](#3-system-overview)
4. [Architectural Decisions (ADR)](#4-architectural-decisions-adr)
5. [Folder Structure](#5-folder-structure)
6. [Namespace Structure](#6-namespace-structure)
7. [Dependency Graph](#7-dependency-graph)
8. [Dependency Injection Flow](#8-dependency-injection-flow)
9. [Plugin Lifecycle](#9-plugin-lifecycle)
10. [Database Strategy](#10-database-strategy)
11. [Domain Events](#11-domain-events)
12. [Logging Strategy](#12-logging-strategy)
13. [Notification Architecture](#13-notification-architecture)
14. [Security Strategy](#14-security-strategy)
15. [Coding Standards](#15-coding-standards)
16. [Performance Strategy](#16-performance-strategy)
17. [Future Modules](#17-future-modules)
18. [Module Documentation Standard](#18-module-documentation-standard)
19. [Decision Log](#19-decision-log)

---

## 1. Project Vision

### 1.1 Purpose

AutoWash Manager is a premium WordPress plugin that turns a WordPress site into
the operational system of record for a car wash business.

It is not a booking form. It is a business management system: it owns the
customer, their vehicles, the service catalogue, the appointment schedule, the
staff who perform the work, and the reporting that tells the owner whether the
business is healthy.

The plugin targets the operator who already has a WordPress site and does not
want a second, disconnected SaaS subscription with its own login, its own
customer list, and its own monthly fee.

### 1.2 Product principles

- **The plugin owns behaviour; the site owner owns appearance.** Business rules
  are ours. Visual design belongs to Elementor and the theme. See [ADR-007](#adr-007--overridable-theme-templates-zero-html-in-core).
- **Correct beats fast.** A double-booked bay or a lost appointment destroys
  trust in a way no feature can win back.
- **The data is the customer's.** Exports are first-class. No lock-in through
  obscurity.
- **Small operators are the default.** A single-location wash with one owner and
  three staff must find the product immediately usable, with no configuration
  ceremony. Complexity is revealed progressively, never imposed.

### 1.3 Long-term goals

| Horizon | Goal |
|---|---|
| **Near** | Complete single-location operations: bookings, customers, vehicles, catalogue, admin dashboard, customer portal. |
| **Medium** | Notifications (WhatsApp, email, SMS), online payments, staff/employee management, reporting depth, Elementor widget suite. |
| **Long** | Multi-branch franchises, loyalty and memberships, mobile app and PWA on the REST API, AI-assisted scheduling and demand forecasting. |

### 1.4 Commercial vision

AutoWash Manager is built to be sold. That has concrete architectural
consequences that a hobby plugin would not carry:

- **We do not control the host environment.** The plugin must degrade gracefully
  on unexpected PHP versions, missing extensions, and aggressive object caches.
- **We share the process with unknown code.** Third-party dependencies must be
  namespace-scoped so we can never break an unrelated plugin. See [ADR-005](#adr-005--vendor-dependency-scoping).
- **We cannot assume Composer.** The distributed artifact ships a production
  `vendor/` directory.
- **Upgrades must be safe and reversible.** Migrations are versioned, forward-only,
  and never destructive without explicit operator consent.
- **Support cost is an architectural concern.** Structured logging, a diagnostics
  screen, and greppable hook registration exist to make a support ticket
  answerable in minutes rather than hours.

---

## 2. Core Principles

### 2.1 Clean Architecture

Dependencies point inward. The Domain layer is the centre and knows nothing
about WordPress, HTTP, or the database. Outer layers depend on inner layers,
never the reverse.

The practical test: **the Domain and Application layers must be unit-testable
with WordPress not loaded.** If a test requires `wp-load.php`, the code under
test is in the wrong layer.

### 2.2 SOLID

| Principle | How it manifests here |
|---|---|
| **Single Responsibility** | A service performs one use case. `BookingService` does not render, email, or log — it orchestrates and emits events. |
| **Open/Closed** | New notification channels, payment gateways, and report types are added by registering a class, never by editing a `switch`. |
| **Liskov Substitution** | Every `NotificationChannelInterface` implementation is interchangeable; callers never type-check the concrete class. |
| **Interface Segregation** | Narrow, role-specific interfaces. A read-only reporting consumer receives a read interface, not a full repository with `save()` and `delete()`. |
| **Dependency Inversion** | Application depends on `BookingRepositoryInterface` (Domain). The `wpdb` implementation lives in Infrastructure and is injected. This is the single most important rule in the codebase. |

### 2.3 Domain-Driven Design (applied selectively)

We adopt the tactical patterns that earn their keep and decline the ceremony
that does not.

**Adopted:**

- **Entities** — objects with identity and a lifecycle (`Booking`, `Customer`, `Vehicle`).
- **Value Objects** — immutable, compared by value (`Money`, `TimeSlot`, `PhoneNumber`, `BookingStatus`). These eliminate an entire category of bug: `Money` cannot be added to a raw integer, and `PhoneNumber` cannot hold an unvalidated string.
- **Repositories** — collection-like interfaces over persistence, defined in Domain.
- **Domain Events** — the record that something business-meaningful happened. See [§11](#11-domain-events).
- **Aggregates** — `Booking` is an aggregate root; its line items are modified only through it.

**Declined, with reasons:**

- **Full CQRS / event sourcing** — enormous complexity for a system whose read
  and write loads are both modest. Revisit only if reporting demands diverge
  sharply from transactional needs.
- **Bounded-context separation into packages** — premature at this size. The
  `Domain/*` sub-namespaces mark the seams if we ever need to split.

### 2.4 WordPress best practices

Modern architecture is not a licence to ignore the platform. We conform to
WordPress conventions wherever they do not actively harm the design:

- All output escaped at the point of output; all input sanitized on entry.
- All database access through `$wpdb->prepare()`.
- All state-changing requests protected by nonces and capability checks.
- All user-facing strings translatable, text domain `autowash-manager`.
- All global-namespace identifiers prefixed (`awm_` / `AWM_`).
- Uninstall genuinely removes plugin data when the operator opts in.
- No modification of core tables. No direct `$_REQUEST` access outside the
  request-handling layer.

---

## 3. System Overview

```
┌───────────────────────────────────────────────────────────────────┐
│                          PRESENTATION                             │
│   Admin screens  ·  Shortcodes  ·  Elementor widgets  ·  REST     │
│              (thin adapters — no business logic)                  │
└───────────────────────────────┬───────────────────────────────────┘
                                │  DTOs in, DTOs out
┌───────────────────────────────▼───────────────────────────────────┐
│                          APPLICATION                              │
│   Use cases: BookingService, AvailabilityCalculator,              │
│   CustomerService  ·  orchestration  ·  transactions  ·  events   │
└───────────────────────────────┬───────────────────────────────────┘
                                │  entities + repository interfaces
┌───────────────────────────────▼───────────────────────────────────┐
│                            DOMAIN                                 │
│   Entities · Value Objects · Domain Events · Repository           │
│   INTERFACES · business invariants   (zero framework knowledge)   │
└───────────────────────────────▲───────────────────────────────────┘
                                │  implements
┌───────────────────────────────┴───────────────────────────────────┐
│                        INFRASTRUCTURE                             │
│   wpdb repositories · migrations · notification channels ·        │
│   payment gateways · logging · caching · external HTTP            │
└───────────────────────────────────────────────────────────────────┘
```

Note the arrow direction between Domain and Infrastructure: Infrastructure
depends on Domain by *implementing its interfaces*. Domain never references
Infrastructure. This inversion is what keeps the business rules testable and
portable.

---

## 4. Architectural Decisions (ADR)

---

### ADR-001 — Custom database tables instead of Custom Post Types

**Status:** Accepted
**Date:** 2026-07-22
**Phase:** 0

**Decision**

Bookings, customers, vehicles, vehicle records, catalogue items, and branches
are stored in dedicated custom tables with explicit columns, types, and indexes.
They are not Custom Post Types and do not use `wp_postmeta`.

**Reason**

Booking data is transactional and heavily filtered. The defining query of this
product is some variation of:

> "All bookings for branch X, with status *confirmed*, scheduled between two
> dates, ordered by time."

Under CPT + postmeta that requires three or four self-joins against
`wp_postmeta` — a table shared with the entire site, holding no type
information and no useful composite indexes. Query cost grows with total site
content, not with booking count, which means an unrelated plugin writing meta
can degrade our performance.

With custom tables the same query is a single indexed scan against
`(branch_id, status, scheduled_at)`.

The precedent is decisive. WooCommerce invested years in High-Performance Order
Storage precisely to migrate orders *off* the CPT model, having hit exactly
these limits. Starting where the largest WordPress commerce product finished is
the correct posture.

Secondary benefits: real column types (`DECIMAL`, `DATETIME`, `TINYINT`),
foreign-key-shaped relationships, `NOT NULL` constraints, and a clean
`wp_posts` table that is not polluted with business records the site owner's
other tools will attempt to display.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| CPT + postmeta | Meta-join query degradation; no types; no indexes; pollutes shared tables; slow at the exact scale a successful customer reaches. |
| CPT + custom meta tables | Retains CPT overhead and the `wp_posts` row for every booking while surrendering most CPT benefits. Worst of both. |
| Hybrid — custom tables for bookings, CPT for catalogue | Genuinely defensible; the catalogue is content-like and admins would gain the WP editor. Rejected for consistency: one persistence idiom, one repository base class, one mental model. Revisit if operators demand rich catalogue descriptions with media. |

**Trade-offs (accepted costs)**

- We build our own admin list tables, sorting, filtering, and pagination.
- We build our own REST endpoints rather than inheriting them.
- No free revisions, autosave, or trash. Where these matter (booking history) we
  implement them deliberately via an audit trail.
- We own schema migrations forever. Mitigated by [ADR-004](#adr-004--versioned-forward-only-migration-system).

---

### ADR-002 — PSR-4 autoloading with Composer

**Status:** Accepted
**Date:** 2026-07-22
**Phase:** 0

**Decision**

All plugin classes are autoloaded via Composer's PSR-4 generated classmap under
the root namespace `AutoWashManager\` mapped to `src/`.

**Reason**

PSR-4 is the universal PHP standard. It makes file location deterministic from
a class name, removes hand-maintained `require` lists, enables optimized
classmap generation for production, and is a prerequisite for using any modern
tooling (PHPUnit, PHPStan, Rector) without fighting it.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| Manual `require_once` | Unmaintainable past ~30 files; loads everything on every request. |
| A hand-written SPL autoloader | Reimplements Composer badly; still needs a dependency strategy. |
| WordPress `class-*.php` convention + custom loader | Conflicts with PSR-4 file naming; see [ADR-009](#adr-009--psr-12-base-style-with-wpcs-as-a-security-ruleset). |

**Trade-offs**

- Introduces a build step (`composer install --no-dev --optimize-autoloader`)
  between the repository and the distributable artifact.
- The shipped ZIP must contain `vendor/`; we cannot assume the customer has
  Composer. Release tooling must enforce this.
- Requires the file-naming conflict with WPCS to be resolved explicitly
  ([ADR-009](#adr-009--psr-12-base-style-with-wpcs-as-a-security-ruleset)).

---

### ADR-003 — Custom lightweight PSR-11 service container

**Status:** Accepted
**Date:** 2026-07-22
**Phase:** 1

**Decision**

We implement our own PSR-11-compatible container (target: under ~200 lines)
supporting factory bindings, singleton (shared) bindings, and interface-to-
implementation aliasing. We do **not** bundle a third-party DI framework.

**Reason**

A booking plugin needs three things from a container: resolve a service by
identifier, share singletons, and map interfaces to implementations. Full
frameworks like PHP-DI or Laravel's container additionally provide reflection
autowiring, compiled containers, attribute configuration, and contextual
bindings — none of which we need, all of which we would ship, scope, and
maintain.

Every bundled dependency in a commercial WordPress plugin is a permanent
liability: it must be scoped ([ADR-005](#adr-005--vendor-dependency-scoping)),
security-tracked, and updated. Fewer runtime dependencies is a feature.

Implementing PSR-11 (`ContainerInterface`) rather than an ad-hoc API keeps the
option open to swap in a third-party container later without touching consumers.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| PHP-DI | Heavy; autowiring and compilation caching are solving problems we do not have. Adds significant scoping surface. |
| Laravel Illuminate Container | Pulls a non-trivial dependency graph into a WordPress plugin. |
| Pimple | Small and reasonable, but at that size writing ~200 lines is cheaper than owning an external dependency forever. |
| No container (static factories / singletons) | Untestable, hidden dependencies, global state. Directly contradicts the project's stated goals. |

**Trade-offs**

- Explicit binding required for every service; no reflection autowiring. This is
  arguably a benefit — bindings are documented in one readable place.
- We own and test the container ourselves.

---

### ADR-004 — Versioned, forward-only migration system

**Status:** Accepted
**Date:** 2026-07-22
**Phase:** 1

**Decision**

Schema changes are expressed as numbered migration classes implementing
`MigrationInterface`. A `Migrator` compares the schema version stored in the
`awm_db_version` option against available migrations and applies pending ones in
order, inside a guard against concurrent execution. Migrations are forward-only;
there are no `down()` methods.

**Reason**

`dbDelta()` alone is insufficient. It cannot express data transformation, index
removal, or conditional backfills, and it silently ignores much of what real
schema evolution requires. Relying on it means schema drift between installs
that upgraded and installs that activated fresh — the single hardest class of
bug to reproduce in a distributed product.

Explicit numbered migrations give a deterministic, testable, auditable upgrade
path, and let us verify that "upgrade from 1.0 to 2.0" produces byte-identical
schema to "fresh install of 2.0".

Forward-only is deliberate: rollback migrations in a product we do not operate
are a dangerous fiction. We cannot test every downgrade path against real
customer data, and a half-applied rollback loses data. Recovery is via backup,
which is honest about what actually protects the operator.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| `dbDelta()` on every load | Expensive, imprecise, cannot transform data, causes schema drift. |
| Full ORM migrations (Doctrine) | Vastly disproportionate; heavy dependency. |
| Reversible up/down migrations | Untestable against unknown customer data; false safety. Backups are the real answer. |

**Trade-offs**

- Migrations must be written carefully and are effectively immutable once
  shipped to a customer.
- Long-running migrations on large datasets need batching; the interface
  accommodates resumable migrations from the start.

---

### ADR-005 — Vendor dependency scoping

**Status:** Accepted
**Date:** 2026-07-22
**Phase:** 1

**Decision**

All third-party Composer dependencies shipped at runtime are namespace-prefixed
into `AutoWashManager\Vendor\*` during the release build, using PHP-Scoper or
Strauss. Development-only dependencies (PHPUnit, PHPCS, PHPStan) are excluded
from the distributed artifact entirely.

**Reason**

WordPress loads all active plugins into one PHP process with one global class
namespace and no dependency resolution. If two plugins ship different versions
of the same library, the first autoloader registered wins, and the second plugin
receives a class with the wrong API — typically a fatal error.

The critical detail: **the resulting white screen is frequently blamed on the
innocent plugin.** In a commercial product this is both a support-cost problem
and a reputational one. Scoping makes our dependency graph physically incapable
of colliding with anyone else's.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| Ship unscoped `vendor/` | Standard practice, and the standard cause of catastrophic conflicts. Unacceptable for a paid product. |
| Zero dependencies | Attractive and partially adopted (see ADR-003), but impractical for future payment SDKs and HTTP clients. |
| `composer install` on the customer's server | Most hosts lack CLI access or Composer. Not viable. |

**Trade-offs**

- Adds a build step; the repository is not directly installable as a plugin.
- Scoped code is harder to debug in stack traces.
- Requires release tooling and CI discipline from day one.

---

### ADR-006 — Hook subscribers instead of scattered `add_action` calls

**Status:** Accepted
**Date:** 2026-07-22
**Phase:** 1

**Decision**

Classes that respond to WordPress hooks implement `SubscriberInterface`,
exposing a static `getSubscribedEvents(): array` map of hook name → handler
(with priority and accepted-args). A central `HookLoader` registers all
subscribers during bootstrap. Calling `add_action()` inside a constructor is
prohibited.

**Reason**

Three concrete problems with constructor-registered hooks:

1. **Discoverability.** In a mature plugin, "what runs on `init`?" becomes
   unanswerable without reading every file. With subscribers, one grep over
   `getSubscribedEvents` yields the complete hook surface.
2. **Testability.** A constructor with a side effect cannot be instantiated in a
   test without WordPress loaded. Subscribers are pure data until registered.
3. **Ordering control.** Priorities become declarative and visible in one place
   rather than scattered across constructors.

The pattern is proven — it is essentially Symfony's `EventSubscriberInterface`
adapted to the WordPress hook system.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| `add_action()` in constructors | Untestable, invisible, side effects during object construction. |
| A single central bootstrap file listing all hooks | Better discoverability, but divorces the hook declaration from the class implementing it; the file becomes a merge-conflict magnet. |
| Attribute-based hook registration (PHP 8 attributes) | Elegant, and genuinely tempting. Requires reflection scanning at runtime (slow) or a build step (complex). Revisit if the subscriber map becomes burdensome. |

**Trade-offs**

- Marginally more boilerplate per class.
- Indirection: the hook registration is not at the call site.

---

### ADR-007 — Overridable theme templates, zero HTML in core

**Status:** Accepted
**Date:** 2026-07-22
**Phase:** 0

**Decision**

The Domain, Application, and Infrastructure layers emit no markup whatsoever.
All HTML lives in `templates/`, resolved by a `TemplateLocator` that checks, in
order:

1. `{child theme}/autowash-manager/{template}.php`
2. `{parent theme}/autowash-manager/{template}.php`
3. `{plugin}/templates/{template}.php`

Templates receive a prepared DTO or view model. They never call a repository,
never query, and never contain business logic.

**Reason**

This is the structural enforcement of the product principle that the site owner
owns appearance. The three-tier lookup is the WooCommerce convention, which
means every WordPress developer who touches this plugin already knows how to
override a template without documentation.

Shipping default templates is deliberate and represents a considered amendment
to the original "never hardcode frontend layouts" instruction. A booking form is
not a layout — it is a control surface requiring markup, validation, nonces, and
state management. A plugin that ships no markup is not usable until a designer
intervenes, which is unacceptable for a commercial product. The resolution:

- Default templates are **functional and structurally minimal**.
- The plugin ships **almost no opinionated CSS** — visual design remains
  Elementor's territory.
- Elementor widgets consume the **same Application services**, so any screen can
  be rebuilt visually without touching PHP.

The intent of the original rule (design belongs to Elementor) is fully honoured;
only the literal reading (ship no markup) is amended.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| Elementor widgets only | Hard-couples a core product to a third-party page builder. Users of Gutenberg, Bricks, or classic themes are excluded. |
| A PHP templating engine (Twig/Blade) | Additional dependency to scope; unfamiliar to WordPress developers; blocks the override convention users expect. |
| Filter-based markup assembly | Produces unreadable, undebuggable HTML construction. |

**Trade-offs**

- Template files become public API. Changing markup between versions can break
  a customer's override — requires a deprecation policy.
- Some duplication between shortcode templates and Elementor widget rendering.

---

### ADR-008 — `branch_id` present in the schema from the first migration

**Status:** Accepted
**Date:** 2026-07-22
**Phase:** 1

**Decision**

Every business table carries a `branch_id` column from migration #1. A default
branch is created on activation. All repository queries are branch-scoped by
default through the base repository. Branch management UI is deferred; until a
second branch exists, the concept is hidden entirely from the interface.

**Reason**

Multi-tenancy is the canonical example of a dimension that is nearly free to add
before launch and extremely expensive to add afterwards. Retrofitting requires:
a data migration across every table, backfilling a synthetic default branch,
auditing every query in the codebase for an unscoped read, and shipping all of
it to installations holding live production data.

Cost today: one indexed column per table and a scoping concern in the base
repository class. Cost deferred: a high-risk migration release.

The same reasoning is applied to money — see [§10.5](#105-money-and-time-conventions).

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| Add branches when the feature is scheduled | Guarantees a painful migration against live customer data, and an audit of every query written in the interim. |
| WordPress Multisite, one site per branch | Enormous operational complexity for the operator; cross-branch reporting becomes near-impossible; hosting cost multiplies. |
| Separate table sets per branch | Unbounded table proliferation; schema migrations multiply per branch. |

**Trade-offs**

- Slight schema and query overhead for single-branch installations (the large
  majority at launch).
- Developers must be disciplined: an unscoped query is a data-leak bug. The base
  repository makes scoping the default so that leaking requires explicit opt-out.

---

### ADR-009 — PSR-12 base style with WPCS as a security ruleset

**Status:** Accepted
**Date:** 2026-07-22
**Phase:** 1
**Supersedes:** the ambiguous "WordPress Coding Standards" instruction from Phase 0

**Decision**

PSR-12 is the formatting standard. WordPress Coding Standards is retained as a
**security and correctness** ruleset only. Specifically:

| Concern | Standard applied |
|---|---|
| File naming | **PSR-4** (`BookingService.php`) |
| Class naming | **PSR-12** (`StudlyCase`) |
| Internal method naming | **camelCase** |
| Hooked callbacks / public API functions | **snake_case**, prefixed `awm_` |
| Escaping, sanitization, nonces, SQL preparation | **WPCS — enforced, non-negotiable** |
| i18n / text domain | **WPCS — enforced** |
| Global prefixing | **WPCS — enforced** |
| Yoda conditions, alignment, brace style | **PSR-12 wins; WPCS sniffs disabled** |

Disabled sniffs are enumerated with justification comments in `phpcs.xml.dist`.

**Reason**

The two standards are mutually incompatible on file naming
(`class-booking-service.php` vs `BookingService.php`) and method naming. PSR-4
autoloading requires PSR-style filenames, so the conflict must be resolved in
PSR's favour or [ADR-002](#adr-002--psr-4-autoloading-with-composer) collapses.

However, the genuinely valuable part of WPCS is not its brace style — it is the
security sniffs. `WordPress.Security.EscapeOutput`,
`WordPress.Security.NonceVerification`, and `WordPress.DB.PreparedSQL` catch
real vulnerabilities in review. We keep all of those and discard the cosmetic
rules that conflict with modern PHP.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| Full WPCS including naming | Incompatible with PSR-4; would require abandoning Composer autoloading. |
| PSR-12 only, no WPCS | Discards the security sniffs, which are the most valuable static analysis available for WordPress code. |

**Trade-offs**

- A custom, non-standard ruleset that must be documented for new contributors.
- Ineligible for WordPress.org's strictest style review (not a concern for a
  commercially distributed plugin).

---

### ADR-010 — Domain events with a synchronous in-process dispatcher

**Status:** Accepted
**Date:** 2026-07-22
**Phase:** 1 (infrastructure) / Phase 3 (first real events)

**Decision**

Application services emit immutable domain event objects to an
`EventDispatcherInterface`. Listeners subscribe by event class. Dispatch is
synchronous and in-process by default, occurring **after** the database
transaction commits. Each event is additionally mirrored to a WordPress action
(`awm_booking_created`, etc.) to provide a stable third-party integration
surface.

**Reason**

Without events, `BookingService::create()` accumulates responsibilities on every
release: send confirmation, award loyalty points, notify staff, sync calendar,
fire webhook, write audit log. Each addition edits a class that should be
stable, and each is a chance to break booking creation itself.

With events, the service emits `BookingCreated` and finishes. Notifications,
loyalty, audit, and webhooks are listeners added without touching the service.
This is the Open/Closed Principle where it pays for itself most.

**Dispatch after commit** is critical and easy to get wrong: emitting inside the
transaction means a confirmation message can be sent for a booking that is
subsequently rolled back. A customer receiving a message about a booking that
does not exist is a serious defect.

**Mirroring to WordPress actions** gives integrators the idiom they already know
without exposing our internal object graph as a compatibility commitment.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| Direct service calls (`$this->notifier->send(...)`) | Couples the booking use case to every downstream concern; the class grows without bound. |
| WordPress actions only | No typed payload; array payloads are undocumented and unrefactorable; no IDE support. |
| Asynchronous queue by default (Action Scheduler) | Correct eventually for slow listeners, but a hard dependency and significant complexity before it is needed. The dispatcher interface allows a queued implementation to be introduced later without changing emitters. |

**Trade-offs**

- Control flow becomes indirect; "what happens when a booking is created?"
  requires consulting the listener registry. Mitigated by documenting every
  event and its listeners in [§11](#11-domain-events).
- A slow synchronous listener (an external HTTP call) delays the user's request.
  This is the specific pressure that will justify moving to a queue.

---

### ADR-011 — Distribution and licensing model

**Status:** Accepted (2026-07-22)
**Date:** 2026-07-22
**Blocks:** Phase 10; influences Phase 1 bootstrap design

**Decision**

Ship version 1 as a single premium plugin with license-key-gated updates, while keeping
extension seams (container bindings, event listeners, hook subscribers) clean
enough that a free-core / paid-addon split remains possible later.

**Reason**

A free-core / pro-addon architecture requires an add-on loader, a published
extension API, cross-plugin version compatibility checks, and a stable public
hook contract — all designed at day one, all difficult to retrofit. A single
premium plugin avoids that overhead. Because the container and event dispatcher
already provide natural extension points, converting to an add-on model later is
feasible, if not free.

**Alternatives considered**

| Alternative | Trade-off |
|---|---|
| Free core on WordPress.org + paid add-ons | Best distribution reach and trial funnel; substantially more architecture, plus .org review constraints. |
| Single premium plugin | Simplest; no free-tier acquisition channel. |
| Tiered licensing in one codebase | Requires an entitlement/feature-flag layer; middle ground on complexity. |
| Internal / single client | Removes licensing, update server, and compliance work entirely. |

**Product direction (2026-07-22):** single premium plugin for version 1. The
architecture must nonetheless remain modular enough to support a Free Edition, a
Pro Edition and extension modules without architectural change. The container,
event dispatcher and hook-subscriber registry are the three seams that make that
possible; none of them may be bypassed.

---

### ADR-012 — Payments and catalogue relationship to WooCommerce

**Status:** Accepted (2026-07-22)
**Date:** 2026-07-22
**Blocks:** Phase 5+

**Decision**

The core is standalone: its own catalogue, its own `PaymentGatewayInterface`, no
WooCommerce dependency. An **optional** integration module may delegate checkout
to WooCommerce when it is active.

**Reason**

Hard-coupling to WooCommerce would inherit its gateway ecosystem, tax engine,
coupons, and invoicing at no cost — a genuinely large benefit. It would also
bind our data model and release cadence to WooCommerce's, force every customer
to install and maintain a large e-commerce plugin they may not otherwise want,
and make our booking records subordinate to an order model designed for physical
products.

Standalone-with-optional-bridge preserves the benefit for those who want it
without imposing the cost on those who do not.

**Alternatives considered**

| Alternative | Trade-off |
|---|---|
| WooCommerce-dependent | Free gateways/tax/coupons; hard coupling, forced dependency, subordinate data model. |
| Standalone only | Full control; we build every gateway integration ourselves. |
| Standalone + optional bridge | Most flexible; additional integration module to build and test. |
| No online payments | Simplest; gateway interface still defined for future use. |

**Product direction (2026-07-22):** the plugin remains fully standalone.
WooCommerce integration ships later as an optional bridge. **There must never be
a hard dependency on WooCommerce** — no `class_exists( 'WooCommerce' )` guard may
ever become a requirement, only a capability check.

---

### ADR-013 — Zero runtime Composer dependencies

**Status:** Accepted
**Date:** 2026-07-22
**Phase:** 1
**Relates to:** [ADR-003](#adr-003--custom-lightweight-psr-11-service-container), [ADR-005](#adr-005--vendor-dependency-scoping)

**Decision**

The plugin ships **no third-party runtime code**. Composer is used for PSR-4
autoloading and development tooling only. Contracts that would normally come
from a PSR package are declared locally, with signatures identical to the
standard:

| Standard contract | Local declaration |
|---|---|
| `Psr\Container\ContainerInterface` | `Core\Container\ContainerInterface` |
| `Psr\Log\LoggerInterface` | `Core\Logging\LoggerInterface` |

**Reason**

ADR-005 establishes that any bundled dependency must be namespace-scoped,
because WordPress loads every active plugin into one process with one global
class namespace and no dependency resolution. ADR-013 observes that the cheapest
dependency to scope is the one not shipped at all.

The `psr/log` case is the strongest. Versions 1.x and 3.x carry **incompatible
method signatures**, and it is among the most frequently duplicated packages in
the WordPress ecosystem. Two plugins shipping different major versions produce a
fatal error, and the plugin loaded second is usually blamed for a failure it did
not cause.

The cost is close to zero. `LoggerInterface` is eight method signatures;
`ContainerInterface` is two. Both are stable specifications that have changed
twice in a decade. Because the signatures match exactly, adopting the real PSR
interfaces later is a one-line `implements` change with no consumer impact.

This does not retire ADR-005. When a genuine SDK becomes necessary — a payment
gateway client, for instance — it will be scoped at build time exactly as ADR-005
specifies. ADR-013 simply keeps that day as far away as possible.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| Depend on `psr/log` + `psr/container`, scoped | Requires the scoping build pipeline before it is otherwise needed, for two interface-only packages totalling ten method signatures. |
| Depend on them unscoped | The exact conflict ADR-005 exists to prevent. |
| Depend on `psr/container` only, declare our own logger | Inconsistent: two rules for the same category of decision, which is harder to explain and to enforce than one. |

**Trade-offs**

- Our `LoggerInterface` is not literally `Psr\Log\LoggerInterface`, so a
  third-party library expecting the real PSR type would need a thin adapter.
  No such library is currently used.
- Two small interfaces to maintain, both frozen by the specification they mirror.

---

### ADR-014 — The Core layer: role, boundaries and admission criteria

**Status:** Accepted
**Date:** 2026-07-23
**Phase:** 1
**Relates to:** [§7 Dependency Graph](#7-dependency-graph)

**Decision**

`Core` is the **innermost shared layer**. It supplies contracts and plumbing that
every other layer may depend on, and it **depends on nothing internal**.

Core imports from `Core` only. The composition root — `Core\Plugin` and
`Core\Provider\*` — is the sole exemption, because binding an interface to its
implementation necessarily means naming both. Confining that knowledge to the
composition root is precisely what keeps every other file clean.

**What belongs in Core**

| Permitted | Examples |
|---|---|
| Dependency injection | `Container`, `ContainerInterface` |
| Composition root | `Plugin`, service providers |
| Framework plumbing | `HookLoader`, `SubscriberInterface` |
| Event mechanism | `EventInterface`, dispatchers |
| Cross-cutting **contracts** | `LoggerInterface`, `SchemaUpdaterInterface` |
| Configuration access | `Config` |
| Security primitives | `Capabilities` |
| Lifecycle | `Activator`, `Deactivator`, `Upgrader` |

**What is forbidden in Core**

| Forbidden | Why |
|---|---|
| **Business logic of any kind** | Core is infrastructure. A booking rule in Core is a rule no domain test can reach. |
| Entities, value objects, repositories, use cases | These are Domain and Application. |
| HTML, templates, markup | Presentation. |
| Direct SQL or persistence | Database and Infrastructure, reached through contracts. |
| Imports from Domain, Application, Infrastructure, Database, Admin, Frontend, Rest | Would invert the dependency graph. |
| HTTP clients, external SDK calls | Infrastructure. |

**Admission criteria — the test for "does this belong in Core?"**

A candidate must satisfy **all four**:

1. **Framework-shaped, not business-shaped.** It would still make sense in a
   plugin that had nothing to do with car washes.
2. **Depended upon by two or more layers.** A helper used only by Application
   belongs in Application.
3. **Contract, or mechanism — never policy.** Core may define *how* logging
   works; it may not decide *what* is worth logging about a booking.
4. **Nameable without a business noun.** If the class name needs the word
   Booking, Customer, Vehicle, Branch or Wash, it is not Core.

**Reason**

This ADR was written in response to a hole found by implementing §7 as
executable code. The layer checker carried no rules for Core, so
`Core\Lifecycle\Upgrader` importing `Database\Migration\Migrator` passed silently
— a Core→Database dependency that inverted the graph.

The correction is ordinary Dependency Inversion:
[`SchemaUpdaterInterface`](src/Core/Lifecycle/SchemaUpdaterInterface.php) is
declared in Core, implemented by `Migrator` in Database, and connected by
`DatabaseProvider`. Core now imports nothing outward, and
`bin/check-layers.php` enforces it.

The deeper reason is the failure mode this prevents. **"Core" is the most
common junk-drawer namespace in commercial codebases.** It has no obvious
boundary, every developer under deadline can construct an argument that their
class is "shared plumbing," and after two years it holds a third of the project
with no coherent responsibility and no test strategy. The four admission
criteria exist so that the question has an answer that does not depend on who is
asking or how close the deadline is.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| Leave Core unconstrained | The status quo that produced the hole. Guarantees Core becomes a junk drawer. |
| Extract `Lifecycle` into a separate Composition layer | Defensible, and honest about lifecycle being composition. Rejected as premature: it adds a top-level layer to solve a problem one small interface solves. Revisit if lifecycle grows substantially. |
| Exempt `Core/Lifecycle` from the checker alongside providers | Widens the exemption instead of fixing the dependency — the hole with paperwork. |

**Trade-offs**

- One extra interface, and one extra indirection between `Upgrader` and
  `Migrator`.
- New contracts in Core require a judgement call against the admission criteria.
  That judgement is the point; the criteria make it reviewable rather than
  arbitrary.

---

### ADR-015 — `autowash` as the single global prefix

**Status:** **Superseded by [ADR-016](#adr-016--awm-retained-as-the-internal-prefix)** (2026-07-23)
**Date:** 2026-07-23
**Phase:** 1

> **Not adopted.** Proposed by engineering and rejected by product on the same
> day. Retained in full because the reasoning — and the WPCS behaviour it
> uncovered — remains relevant. See ADR-016 for the decision in force.

**Decision**

One prefix, `autowash`, applied uniformly across every global identifier:

| Surface | Proposed form | Example |
|---|---|---|
| Global PHP constants | `AUTOWASH_` | `AUTOWASH_VERSION` |
| Global PHP functions | `autowash_` | `autowash_bootstrap()` |
| Database tables | `{wp_prefix}autowash_` | `wp_autowash_bookings` |
| Options | `autowash_` | `autowash_db_version` |
| Hooks | `autowash_` | `autowash_booking_created` |
| Capabilities and roles | `autowash_` | `autowash_manage_bookings` |
| Cron hooks | `autowash_` | `autowash_prune_logs` |
| CSS classes | `autowash-` | `autowash-booking-form` |
| Text domain | unchanged | `autowash-manager` |
| PHP namespace | unchanged | `AutoWashManager\` |

**Reason**

WPCS enforces a **four-character minimum** on plugin prefixes. `awm` is three,
so the sniff rejected it outright — and because it then recognised no prefix at
all, a single configuration fact produced **74 of the 121 initial PHPCS
errors**.

The sniff is right, and the reason matters more than the rule. WordPress loads
every active plugin into one process sharing one global namespace, one options
table, one hook registry and one capability set. A three-letter prefix is a
genuine collision risk across an ecosystem of ~60,000 plugins, and a collision
in this class of identifier does not degrade gracefully: a duplicated constant is
a fatal error, a duplicated option key is silent data corruption, and a
duplicated capability is a security problem.

The timing argument is the same one that drove ADR-008. Every one of these
identifiers is **public API the moment a customer installs the plugin**. Hook
names appear in customers' integration code. Option keys appear in their
migration scripts. Table names appear in their reporting queries. Capabilities
appear in their role-management plugins. Changing any of them after release
means a data migration plus a breaking change for every integrator. Changing
them today costs one search-and-replace across eighteen files and zero
customers.

A single prefix was proposed over splitting by surface — `AUTOWASH_` for PHP
symbols where collisions are fatal, `awm_` for data where they are merely
awkward. Two prefixes would satisfy the tooling equally, but every developer
would then have to remember which applied where, and that is exactly the kind of
arbitrary distinction that produces inconsistency under deadline.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| Keep `awm`, disable `ShortPrefixPassed` | Suppresses the finding without addressing the collision risk, and disables prefix checking wholesale — the sniff cannot verify a prefix it has rejected. |
| `awmgr` (5 characters) | Satisfies the tool and preserves the initialism, but reads as an abbreviation of an abbreviation. Poor ergonomics for something appearing in customer-facing hook names. |
| Split prefixes by surface | Satisfies tooling; imposes a rule with no natural mnemonic. |

**Trade-offs**

- Longer identifiers. `wp_autowash_booking_items` is verbose, but table names are
  written by developers and read by tooling, not typed repeatedly.
- The rename would be irreversible in practice once a customer installs, which is
  precisely why it was proposed before any release.

**Outcome**

Rejected by product on 2026-07-23 in favour of retaining the shorter internal
prefix. One claim in this ADR was also found to be wrong on closer inspection:
the "Alternatives considered" row above asserts that excluding
`ShortPrefixPassed` merely "suppresses the finding". It does worse than that —
it disables the sniff entirely. See [ADR-016](#adr-016--awm-retained-as-the-internal-prefix).

---

### ADR-016 — `awm` retained as the internal prefix

**Status:** Accepted
**Date:** 2026-07-23
**Phase:** 1
**Supersedes:** [ADR-015](#adr-015--autowash-as-the-single-global-prefix)

**Decision**

`awm` is the internal prefix for every identifier the project owns.
Product-facing naming is unchanged.

| Surface | Form | Example |
|---|---|---|
| PHP namespace | `AutoWashManager\` | `AutoWashManager\Domain\Booking` |
| Plugin slug | `autowash-manager` | `autowash-manager/autowash-manager.php` |
| Text domain | `autowash-manager` | `__( 'text', 'autowash-manager' )` |
| Global PHP constants | `AWM_` | `AWM_VERSION` |
| Global PHP functions | `awm_` | `awm_bootstrap()` |
| Database tables | `{wp_prefix}awm_` | `wp_awm_bookings` |
| Options | `awm_` | `awm_db_version` |
| Hooks | `awm_` | `awm_booking_created` |
| Capabilities and roles | `awm_` | `awm_manage_bookings` |
| Cron hooks | `awm_` | `awm_prune_logs` |
| CSS classes | `awm-` | `awm-booking-form` |
| JavaScript events | `awm:` | `awm:booking-created` |

**Reason**

Product decision: a concise internal API is worth more than the marginal
collision protection of a longer string. `awm_settings` and
`awm_booking_created` are what developers and integrators type, read and grep
every day, and brevity there compounds.

The tooling accommodates this **with no suppression at all**, which is the part
worth recording:

> **The prefix is declared to WPCS as `awm_`, not `awm`.** WPCS requires four
> characters; the underscore counts. `awm_` therefore satisfies the minimum
> while matching exactly the identifiers actually in use. Matching is
> case-insensitive, so the single entry also covers `AWM_VERSION`.

**The trap this avoids.** The obvious workaround is to keep the prefix as `awm`
and exclude the `ShortPrefixPassed` error. That *appears* to work — PHPCS
reports zero errors — but it is checking nothing. WPCS **discards a rejected
prefix entirely**, leaving the sniff with an empty prefix list. Verified
directly: with that exclusion in place, a deliberately unprefixed global
function was **not** reported. The configuration would have silently disabled
prefix enforcement for the remaining life of the project while showing green.

With `awm_` declared and no exclusion, both directions were verified: an
unprefixed global function **is** reported, and the real files pass.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| Rename everything to `autowash` (ADR-015) | Rejected by product. Verbose in exactly the identifiers developers touch most. |
| Keep `awm`, exclude `ShortPrefixPassed` | Silently disables the sniff. A green build that checks nothing is worse than a red one. |
| Drop `PrefixAllGlobals` entirely | Discards a real safeguard and would let an unprefixed global reach a release unnoticed. |

**Trade-offs — the residual risk, stated plainly**

A three-letter prefix carries more collision risk than a longer one across an
ecosystem of roughly 60,000 plugins. The exposure is confined to symbols in the
true global namespace — the seven constants and five functions in
`autowash-manager.php` and `uninstall.php`. Everything in `src/` is namespaced
and structurally immune.

| Symbol | If it collides | Mitigation in place |
|---|---|---|
| `AWM_*` constants | PHP notice; constant keeps its first value | Bootstrap already returns early when `AWM_VERSION` is defined |
| `awm_*` global functions | **Fatal: cannot redeclare** | None |
| Options, tables, hooks, capabilities | Data corruption or unexpected behaviour | None, though collision requires another plugin to choose the identical name |

The fatal case — global function collision — has no mitigation and is accepted
knowingly. Should it ever be worth closing without changing the project prefix,
the narrow fix is to rename only the five bootstrap functions, which are private
plumbing never referenced by integrators and therefore not public API, while
leaving every internal identifier as `awm_`. Recorded here so the option is not
rediscovered under pressure.

---

### ADR-017 — Domain events live in the Domain; Core depends inward on them

**Status:** Accepted
**Date:** 2026-07-23
**Phase:** 2
**Amends:** [ADR-010](#adr-010--domain-events-with-a-synchronous-in-process-dispatcher), [ADR-014](#adr-014--the-core-layer-role-boundaries-and-admission-criteria)

**Decision**

The domain event *contract* and base class — `EventInterface` and
`AbstractDomainEvent` — live in `Domain\Shared\Event`, not `Core\Event`. The
event *dispatch* plumbing (`EventDispatcherInterface`, `EventDispatcher`,
`DeferringEventDispatcher`) stays in Core and depends **inward** on the Domain
event contract.

The layer checker is updated: Core may import from `Domain\Shared\Event`, and
nothing else in Domain. This is expressed as a narrow allow-list
(`ALLOWED_EXCEPTIONS` in `bin/check-layers.php`), so Core remains forbidden from
every Domain aggregate.

**Reason**

Phase 1 placed the event base in `Core\Event` when no domain events existed, so
nothing tripped the rule. Phase 2 introduced the first real domain events
(`BranchCreated` and siblings), and they naturally extend the base — which made
**Domain depend on Core**, the single most important forbidden dependency. The
layer checker caught it on the first run, exactly as intended.

A domain event is a domain concept: the Domain must be able to define and emit
one without reaching outward. The dispatch *mechanism* — which touches
`do_action` and logging — is plumbing and belongs in Core. So the events move to
Domain and the dispatcher depends inward on them, which is the correct dependency
direction (outer→inner) in Clean Architecture.

The alternative — letting Domain depend on `Core\Event` — was rejected. Domain
purity ("depends on nothing", testable with WordPress unloaded) is the crown
jewel of the architecture; the first "it's only a contract" hole in it invites
the second. Putting the narrow inward dependency in Core instead keeps Domain
absolutely pure and costs only a documented, aggregate-free allowance on Core.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| Domain events extend a `Core\Event` base (status quo) | Domain → Core. Erodes the strictest, most valuable rule in the codebase. |
| Move the whole event subsystem, dispatcher included, into Domain | The dispatcher is framework plumbing (`do_action`, logging); it does not belong in the pure domain. |
| A per-event Infrastructure adapter wrapping domain events for the Core dispatcher | Breaks class-based listener routing — listeners keyed on `BranchCreated::class` would receive the wrapper. |

**Trade-offs**

- The layer checker gains its first allow-list entry. Kept to one prefix and
  tied to this ADR, so the exception is auditable rather than a widening of the
  rule.
- `Core\Event` now references `Domain\Shared\Event`. Justified: a dispatcher of
  domain events must know the domain event shape.

---

### ADR-018 — Branches are deactivated, never deleted

**Status:** Accepted
**Date:** 2026-07-23
**Phase:** 2

**Decision**

`BranchRepositoryInterface` exposes no `delete()` method, and `BranchStatus` has
no `Deleted` case. Removing a branch from service is `deactivate()`, which sets
the status to `Inactive` while the row and all its history remain. The default
branch cannot be deactivated.

The capability is **absent**, not present-and-guarded: there is no delete method
to call by mistake, and no reviewer has to notice a guard.

**Reason**

A branch accumulates bookings, customers, vehicles and payments. A hard delete
would either orphan those records (dangling `branch_id`) or cascade into
destroying revenue history an operator may be legally required to retain.
"Remove this location" almost always means "stop taking bookings here and hide
it", which is exactly deactivation — with the history intact for reporting and
audit.

This generalises the reasoning already applied to uninstall (ADR default: data
survives) to the branch lifecycle.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| `delete()` with a cascade | Destroys revenue and booking history; irreversible; a legal risk. |
| `delete()` that throws when history exists | A method that exists only to refuse is a trap; absence is clearer. |
| Soft-delete flag distinct from Inactive | Two concepts for one meaning; Inactive already covers it. |

**Trade-offs**

- A genuinely mistaken branch (a typo on first setup) cannot be erased, only
  deactivated. Acceptable: the cost of an extra inactive row is trivial next to
  the cost of a deletable revenue record. A dedicated administrative archival
  tool can be added later if ever needed, with its own safeguards.

---

### ADR-019 — Weekly schedule stored as versioned JSON

**Status:** Accepted
**Date:** 2026-07-23
**Phase:** 2
**Qualifies:** [ADR-001](#adr-001--custom-database-tables-instead-of-custom-post-types)

**Decision**

A branch's `WeeklySchedule` is stored as a single JSON column (`operating_hours
LONGTEXT`), not as fixed time columns and not as a child table. The JSON carries
a format version. Serialization lives solely in
`Infrastructure\Persistence\Branch\WeeklyScheduleSerializer`; the Domain never
sees JSON.

**Reason**

ADR-001 establishes a strong preference for real, queryable columns over
serialized blobs, precisely to avoid the meta-blob query degradation that drove
the CPT decision. This schedule is the deliberate, reasoned exception, and the
test is ADR-001's own logic: **columns earn their place by being queried across
rows.** The schedule never is. The system never asks "which branches open before
08:00"; it asks "is *this* branch open at *this* moment", always after the branch
is already loaded. A value that never appears in a `WHERE` clause gains nothing
from being a column.

Against that, fixed columns actively harm: fourteen columns
(`mon_open`, `mon_close`, …) cannot represent a split shift (07:00–12:00,
16:00–22:00) or an overnight period without a schema change, and split shifts are
an ordinary requirement, not an edge case.

The **version field** is what keeps a JSON column from becoming a liability: the
schedule is the one structured value in the schema, so it is the one that can
change shape without a migration. Recording `"v": 1` costs two bytes and lets a
future format be recognised and upgraded on read.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| Fixed day columns | Cannot express split shifts or overnight periods without a migration. |
| Child `branch_hours` table | The only value that could justify a child table, and it is never queried across rows, so it earns nothing — while adding a join to every branch load. |
| Unversioned JSON | The mistake that makes JSON columns a future liability: no way to evolve the format safely. |
| Native MySQL `JSON` type | MariaDB and older MySQL differ in support; we validate structure in PHP regardless, so LONGTEXT is the portable choice. |

**Trade-offs**

- The schedule cannot be filtered in SQL. Accepted: it is never needed, and if a
  reporting need ever arises it is served by a derived read model, not by
  reshaping the source of truth.
- JSON integrity depends on the serializer. Mitigated: decoding is defensive
  (malformed content → a closed schedule plus a logged warning, never a fatal),
  and the round trip is covered by unit tests.

---

### ADR-020 — Shared aggregate infrastructure by composition, not a base class

**Status:** Accepted
**Date:** 2026-07-23
**Phase:** 2 (post-Vehicle refactor)

**Decision**

Every aggregate root composes two traits and implements one marker interface,
all in `Domain\Shared\Aggregate`:

| Element | Provides |
|---|---|
| `RecordsDomainEvents` (trait) | the event buffer; `releaseEvents()`, `hasRecordedEvents()`; and the `recordThat()` / `mapRecordedEvents()` plumbing |
| `HasTimestamps` (trait) | `createdAt` (readonly) / `updatedAt`, their accessors, `touch()`, `toUtc()` |
| `AggregateRoot` (interface) | a marker declaring only the event-release surface |

Extraction was deferred until three aggregates existed (Branch, Customer,
Vehicle) and performed only once the shape was proven identical.

**What the abstraction contains:** only pure, domain-free infrastructure — the
event buffer and the timestamp pair — that was byte-identical across all three
aggregates.

**What it deliberately excludes** (this boundary is the decision):

- **Identity** — each aggregate keeps its own typed id (`BranchId` ≠
  `CustomerId` ≠ `VehicleId`) and its own `assignId()`. A shared, untyped
  identity would regress the type safety typed IDs exist to provide.
- **Lifecycle** — activate/deactivate, status enums, state machines, transition
  guards. Booking's five-state lifecycle (Scheduled → InProgress → Completed /
  Cancelled / NoShow) is the proof: it does not resemble activate/deactivate, so
  any shared lifecycle would be dead weight or a straitjacket.
- **Event construction** — which event class an aggregate emits, and its
  payload, stay in the aggregate. The traits only move buffered events around;
  aggregates supply the mapper.

**Reason**

The reasoning is the aggregate-infrastructure review. Traits (composition) were
chosen over an `AbstractAggregateRoot` base class for three reasons: PHP single
inheritance is not spent; typed identity is preserved by *not* extracting it;
and a base class is a standing invitation for lifecycle and business behaviour to
creep in over the years, which is exactly what turns a shared root into a god
class. A trait pair that contains only a buffer and two timestamps has nothing
for domain logic to accrete onto.

This is recorded as an ADR — rather than only a changelog entry — because it
introduces a **new architectural pattern that every current and future aggregate
follows** (Booking, Employee, ServiceItem, Payment, Loyalty…), which is squarely
within the ADR admission criteria.

**Alternatives considered**

| Alternative | Why rejected |
|---|---|
| `AbstractAggregateRoot` base class (events + timestamps + typed identity) | Spends single inheritance; forces constructor-promotion changes; invites lifecycle creep. The extra identity DRY does not justify it. |
| Identity in a trait | A trait cannot preserve the distinct id types — it would type everything as `AbstractId`, regressing safety. |
| No extraction | Leaves a fourth duplicate at Booking; the rule of three has genuinely been met. |

**Trade-offs**

- Identity scaffolding (`id()`, `requireId()`, `isPersisted()`, `assignId()`)
  remains lightly duplicated per aggregate — a deliberate trade to keep typed IDs
  and constructor clarity.
- The timestamp constructor parameters are de-promoted (the trait owns the
  properties), a small verbosity cost in each constructor.

---

## 5. Folder Structure

Entries marked **[P1]** exist as of Phase 1. Unmarked entries are planned.

```
autowash-manager/
│
├── autowash-manager.php     [P1] Plugin header + environment guards + handoff.
│                                 Contains NO business logic. Must parse on
│                                 PHP 7.0 so version guards can emit a notice
│                                 instead of a fatal error.
├── uninstall.php            [P1] Data removal, gated on operator opt-in.
├── composer.json            [P1] PSR-4 map, dev tooling, QA scripts.
├── phpcs.xml.dist           [P1] PSR-12 + WPCS security ruleset (ADR-009).
├── phpstan.neon.dist        [P1] Static analysis, level 8.
├── phpunit.xml.dist         [P1] Unit and Integration suites.
├── ARCHITECTURE.md          [P1] This document.
│
├── bin/                     [P1] Developer and CI tooling.
│   ├── check-layers.php     [P1] Executable layer rules (§7). Fails the build
│   │                             on a forbidden dependency.
│   └── lint.php             [P1] Cross-platform recursive syntax check.
│
├── .github/workflows/
│   └── ci.yml               [P1] Architecture, standards, analysis, tests.
│
├── src/                          All PHP classes. PSR-4 root.
│   │
│   ├── Core/                     Framework-level plumbing owned by us.
│   │   ├── Container/       [P1] Container, contract, exceptions.
│   │   ├── Provider/        [P1] Service providers — register() and boot().
│   │   ├── Hook/            [P1] SubscriberInterface, HookLoader.
│   │   ├── Event/           [P1] Event contracts, dispatcher, deferring
│   │   │                         decorator.
│   │   ├── Logging/         [P1] LoggerInterface + LogLevel. CONTRACT ONLY —
│   │   │                         implementations live in Infrastructure. Placed
│   │   │                         in Core because Application must be able to log
│   │   │                         and may not depend on Infrastructure (§7).
│   │   ├── Config/          [P1] Typed settings access.
│   │   ├── Security/        [P1] Capabilities and roles.
│   │   ├── Lifecycle/       [P1] Activator, Deactivator, Upgrader.
│   │   └── Support/              Narrow shared utilities. Guarded against
│   │                             becoming a junk drawer.
│   │
│   ├── Database/                 Persistence mechanics (not domain logic).
│   │   ├── Migration/       [P1] Migrator, registry, contract, base class.
│   │   │   └── Version/     [P1] Numbered migration classes.
│   │   ├── Schema/          [P1] Table name registry.
│   │   ├── Transaction/     [P1] TransactionManager — owns event release.
│   │   └── Repository/           AbstractRepository: wpdb access, branch
│   │                             scoping, hydration, pagination. DEFERRED to
│   │                             Phase 2 — a base class written before its first
│   │                             two subclasses is speculative generality.
│   │
│   ├── Domain/                   The business model. ZERO WordPress code.
│   │   ├── Booking/              Booking entity, BookingStatus, TimeSlot,
│   │   │                         BookingRepositoryInterface, booking events.
│   │   ├── Customer/             Customer entity, PhoneNumber, interface.
│   │   ├── Vehicle/              Vehicle entity, PlateNumber, interface.
│   │   ├── Catalog/              ServiceItem entity, Duration, pricing rules.
│   │   ├── Branch/               Branch entity, OperatingHours.
│   │   └── Shared/               Money, DateRange, and other cross-cutting
│   │                             value objects.
│   │
│   ├── Application/              Use cases. Orchestration, not business rules.
│   │   ├── Booking/              BookingService, AvailabilityCalculator,
│   │   │                         CancellationService.
│   │   ├── Customer/             CustomerService, registration, merging.
│   │   ├── Reporting/            Read-model queries for reports.
│   │   └── DTO/                  Data transfer objects crossing the boundary
│   │                             into Presentation.
│   │
│   ├── Infrastructure/           Implementations of Domain interfaces + all
│   │   │                         external-world adapters.
│   │   ├── Persistence/          wpdb repository implementations.
│   │   ├── Notification/         NotificationChannelInterface, channel
│   │   │                         registry, WhatsApp/Email/SMS drivers.
│   │   ├── Payment/              PaymentGatewayInterface, gateway registry.
│   │   ├── Logging/         [P1] Logger, LogRecord, SecretRedactor, handlers.
│   │   ├── Cache/                Object cache and transient abstraction.
│   │   └── Http/                 Outbound HTTP client wrapper over wp_remote_*.
│   │
│   ├── Admin/                    WP-admin presentation. Thin.
│   │   ├── Page/                 Screen controllers.
│   │   ├── ListTable/            WP_List_Table subclasses.
│   │   ├── Settings/             Settings registration and rendering.
│   │   └── Notice/          [P1] Admin notice service.
│   │
│   ├── Frontend/                 Public presentation. Thin.
│   │   ├── Shortcode/            Shortcode handlers.
│   │   ├── Elementor/            Widget registration and widget classes.
│   │   ├── Template/             TemplateLocator, template data preparation.
│   │   └── Assets/               Script/style registration and enqueueing.
│   │
│   └── Rest/                     REST API. Thin.
│       ├── Controller/           Route controllers extending a base.
│       ├── Schema/               JSON schema definitions per resource.
│       └── Auth/                 Permission callbacks, token handling.
│
├── templates/                    The ONLY location containing HTML.
│   ├── booking/
│   ├── portal/
│   └── emails/
│
├── assets/
│   ├── src/                      Un-built JS/CSS sources.
│   └── dist/                     Built, versioned assets (shipped).
│
├── languages/                    .pot file and translations.
│
└── tests/
    ├── Unit/                [P1] No WordPress. Domain + Application.
    ├── Integration/              WordPress + database loaded.
    ├── bootstrap.php        [P1] Deliberately minimal — see below.
    └── phpstan-constants.php [P1] Constant declarations for static analysis.
```

### A note on `tests/bootstrap.php`

Unit tests run with **WordPress not loaded**. That is not a convenience; it is
the enforcement mechanism for §2.1. If a Domain or Application test cannot run
without WordPress, the code under test is in the wrong layer.

The bootstrap stubs a very small number of WordPress functions. **That list must
not grow casually.** Each stub added is evidence that framework knowledge has
leaked somewhere it should not, and the correct response is almost always to move
the dependency behind an interface rather than to add another stub.

### Folder responsibility rules

- **`Domain/` may not contain the strings `wpdb`, `add_action`, `get_option`, or
  `$_POST`.** This is checkable in CI and should be enforced there.
- **`Admin/`, `Frontend/`, and `Rest/` may not contain business rules.** They
  translate a request into a service call and a service result into a response.
- **`Core/Support/` is watched.** Any file there that grows past a single clear
  responsibility is promoted to a real named component.

---

## 6. Namespace Structure

Root namespace: `AutoWashManager\` → `src/`

| Namespace | Responsibility | May depend on |
|---|---|---|
| `AutoWashManager\Core` | Container, providers, hooks, events, lifecycle, config | Nothing internal (foundation layer) |
| `AutoWashManager\Domain` | Entities, value objects, domain events, repository interfaces | `Domain` only |
| `AutoWashManager\Application` | Use cases, orchestration, DTOs | `Domain`, `Core` |
| `AutoWashManager\Database` | Migration engine, schema, repository base | `Core`, `Domain` (for interfaces) |
| `AutoWashManager\Infrastructure` | Interface implementations, external adapters | `Domain`, `Core`, `Database` |
| `AutoWashManager\Admin` | WP-admin screens | `Application`, `Core`, DTOs |
| `AutoWashManager\Frontend` | Shortcodes, Elementor, templates | `Application`, `Core`, DTOs |
| `AutoWashManager\Rest` | REST controllers | `Application`, `Core`, DTOs |
| `AutoWashManager\Vendor` | Scoped third-party code (build-generated) | — |

**Naming note — a deliberate disambiguation.** The word "Service" is overloaded
in this project: a *wash service* (a product the business sells) and a *service*
(an application-layer class). Ambiguous vocabulary corrodes a codebase over
time. Therefore:

- The **business concept** is `Domain\Catalog\ServiceItem`.
- The word **"Service"** alone always means an Application-layer class
  (`BookingService`).

This convention is binding.

---

## 7. Dependency Graph

```
        ┌──────────────────────────────────────────────┐
        │  PRESENTATION   Admin · Frontend · Rest      │
        └───────────────────┬──────────────────────────┘
                            │ allowed
        ┌───────────────────▼──────────────────────────┐
        │  APPLICATION    Services · DTOs · Use cases  │
        └───────────────────┬──────────────────────────┘
                            │ allowed
        ┌───────────────────▼──────────────────────────┐
        │  DOMAIN         Entities · VOs · Interfaces  │
        └───────────────────▲──────────────────────────┘
                            │ implements (inversion)
        ┌───────────────────┴──────────────────────────┐
        │  INFRASTRUCTURE  wpdb · HTTP · channels      │
        └──────────────────────────────────────────────┘
```

### Allowed dependencies

| From | To |
|---|---|
| Presentation | Application, DTOs, Core |
| Application | Domain, Core, repository **interfaces** |
| Domain | Domain only |
| Infrastructure | Domain (implements its interfaces), Core, Database |
| Database | Core, Domain interfaces |

### Forbidden dependencies

| Forbidden | Why |
|---|---|
| Domain → anything outside Domain | Destroys testability and portability. The single most important rule here. |
| Domain → WordPress | Same. `Domain` must run with WordPress unloaded. |
| Application → Infrastructure (concrete) | Application depends on interfaces only; concretes arrive via the container. |
| Presentation → Domain entities directly | Presentation receives DTOs. Leaking entities into templates couples markup to the model and makes refactoring the model a breaking change. |
| Presentation → Infrastructure | Bypasses all business rules. |
| Infrastructure → Presentation | Nonsensical inversion; indicates markup has leaked into a repository. |
| **Core → any other layer** | Core is the innermost shared layer ([ADR-014](#adr-014--the-core-layer-role-boundaries-and-admission-criteria)). Declare a contract in Core and let the outer layer implement it. Composition root exempt. |
| **Core → business logic of any kind** | Core is framework plumbing. A business rule there is a rule no domain test can reach. |
| Core → Domain — **one exception** | Core's event dispatcher may import `Domain\Shared\Event` (the event contract), and nothing else in Domain (ADR-017). Enforced by the checker's `ALLOWED_EXCEPTIONS`. |
| Any layer → `$_GET` / `$_POST` outside request handlers | Untrusted input must be sanitized once, at a single controlled boundary. |

### Enforcement

These rules are intended to be machine-checked in CI (PHPStan rules or a
dependency-analysis tool). An architecture that is not enforced is a suggestion,
and suggestions decay.

---

## 8. Dependency Injection Flow

### 8.1 Container

A PSR-11 `ContainerInterface` implementation ([ADR-003](#adr-003--custom-lightweight-psr-11-service-container)) supporting:

| Binding type | Behaviour |
|---|---|
| **Factory** | A new instance on every `get()`. Default for stateful objects. |
| **Shared (singleton)** | Instantiated once, memoized. Used for the logger, dispatcher, repositories, config. |
| **Alias** | Interface identifier → concrete identifier. The mechanism of Dependency Inversion. |
| **Instance** | A pre-built object registered directly (e.g. `$wpdb`). |

Resolution is **lazy**: a binding is a closure, invoked only when the service is
first requested. Registering fifty services costs fifty closures, not fifty
object graphs — this is what keeps time-to-first-byte flat as the plugin grows.

### 8.2 Service providers

Each module contributes a provider with two phases:

```
register()  →  Bind definitions into the container.
               MUST NOT resolve services.
               MUST NOT touch WordPress.
               Runs for ALL providers first.

boot()      →  Resolve services, register hooks and subscribers,
               perform startup work.
               Runs only after every provider has registered.
```

The two-phase split exists to remove ordering dependencies between providers. If
`boot()` work happened during registration, provider order would silently
determine correctness — a class of bug that is painful to diagnose and trivial
to avoid.

Planned providers: `CoreProvider`, `DatabaseProvider`, `DomainProvider`,
`ApplicationProvider`, `AdminProvider`, `FrontendProvider`, `RestProvider`,
`NotificationProvider`.

### 8.3 Factories

Used where construction requires runtime arguments the container cannot know
(hydrating a `Booking` from a database row, building a gateway from operator
settings). Factories are themselves container-registered, keeping the
construction logic injectable and testable.

### 8.4 Resolution flow

```
WordPress loads autowash-manager.php
        │
        ▼
Environment guards pass  (PHP ≥ 8.2, WP ≥ 6.4, ext present)
        │
        ▼
Composer autoloader registered
        │
        ▼
Plugin::instance()  →  new Container()
        │
        ▼
Providers registered   ── register() on each, in order ──▶ bindings only
        │
        ▼
Providers booted       ── boot() on each ──▶ services resolved, hooks attached
        │
        ▼
HookLoader registers all SubscriberInterface implementations
        │
        ▼
WordPress fires hooks  →  subscribers  →  Application services  →  Domain
                                              │
                                              ▼
                                        Repository interface
                                              │
                                        (container-resolved)
                                              ▼
                                        wpdb implementation
```

**The service locator anti-pattern is prohibited.** Classes receive their
dependencies through the constructor. The container is referenced only in
service providers and the bootstrap. A class that accepts `ContainerInterface`
and calls `get()` inside a method has hidden its dependencies and defeated the
entire arrangement.

---

## 9. Plugin Lifecycle

### 9.1 Bootstrap (every request)

`autowash-manager.php` executes in a deliberately primitive style — **it must
parse under PHP 7.0.** If the entry file uses PHP 8 syntax, a customer on PHP 7.4
receives a parse error (a white screen with no explanation) instead of our
diagnostic notice. This constraint applies to this one file only.

Sequence:

1. `defined('ABSPATH') || exit;`
2. Define `AWM_VERSION`, `AWM_FILE`, `AWM_PATH`, `AWM_URL`.
3. Guard PHP version (≥ 8.2). On failure: admin notice, self-deactivate, return.
4. Guard WordPress version (≥ 6.4). Same failure handling.
5. Guard `vendor/autoload.php` exists. On failure: developer-facing notice.
6. Require the autoloader.
7. `Plugin::instance()->boot()`.

**Failures must never fatal.** A commercial plugin that white-screens a site on
activation is unrecoverable for a non-technical operator, who cannot reach the
admin area to deactivate it.

### 9.2 Activation

Runs once, via `register_activation_hook`:

1. Re-verify environment (activation can occur after a PHP downgrade).
2. Acquire a transient lock against concurrent activation.
3. Run all pending migrations ([§10](#10-database-strategy)).
4. Seed the default branch ([ADR-008](#adr-008--branch_id-present-in-the-schema-from-the-first-migration)).
5. Register custom roles and capabilities.
6. Store `awm_version`, `awm_db_version`, `awm_activated_at`.
7. Schedule cron events.
8. Flush rewrite rules (once — never on `init`).

Activation is **idempotent**. Deactivate/reactivate must not duplicate data.

### 9.3 Migration

Runs on activation **and** on `admin_init` when `awm_db_version` is behind the
code's expected version — because plugin updates via FTP or a managed host do
not necessarily fire the activation hook. Detail in [§10](#10-database-strategy).

### 9.4 Initialization

On `plugins_loaded`: providers register and boot; text domain loads; subscribers
attach. Integration modules (Elementor, WooCommerce) check for their dependency
here and register only if present — never assume a third party is loaded.

### 9.5 Runtime

Normal request handling. Everything is lazy: admin services are not constructed
on frontend requests, REST controllers are not constructed outside REST requests,
Elementor widgets are not registered when Elementor is inactive.

### 9.6 Deactivation

Deliberately conservative — **deactivation must never destroy data.** Operators
deactivate to troubleshoot, and a plugin that deletes on deactivate is
catastrophic.

1. Clear scheduled cron events.
2. Flush transients and object cache groups.
3. Flush rewrite rules.
4. Leave all tables, options, and roles intact.

### 9.7 Uninstall

`uninstall.php`, gated on an explicit operator setting (`awm_delete_data_on_uninstall`, default **off**):

- **Off (default):** remove only transients and cron. Data survives, so a
  reinstall restores the business.
- **On:** drop plugin tables, delete options and user meta, remove roles and
  capabilities.

The default is off because an accidental uninstall must not be an
extinction-level event for the operator's business records.

---

## 10. Database Strategy

### 10.1 Migration system

```php
interface MigrationInterface {
    public static function version(): string;   // e.g. '1.0.0'
    public function up(): void;
    public function description(): string;
}
```

The `Migrator`:

1. Reads `awm_db_version`.
2. Collects registered migrations, sorted by version.
3. Filters to those greater than the stored version.
4. Acquires a lock (transient + `GET_LOCK` where available) to prevent
   concurrent execution on multi-worker hosts.
5. Applies each in order, updating `awm_db_version` **after each individual
   migration** — so a failure part-way leaves a known, resumable state rather
   than an ambiguous one.
6. Logs every applied migration.
7. Releases the lock.

Long migrations over large tables are batched and resumable via cron, so a
shared host's `max_execution_time` cannot leave the schema half-built.

### 10.2 Versioning

Two distinct, independently-tracked versions:

| Option | Meaning |
|---|---|
| `awm_version` | Plugin code version. |
| `awm_db_version` | Schema version. Advances only when a migration ships. |

Keeping them separate means most releases require no migration at all, and the
upgrade path is legible.

### 10.3 Table naming

Pattern: `{$wpdb->prefix}awm_{plural_snake_case}`

| Table | Purpose |
|---|---|
| `{prefix}awm_branches` | Locations. Seeded with one default. |
| `{prefix}awm_customers` | Customer records, optionally linked to `wp_users`. |
| `{prefix}awm_vehicles` | Vehicles, belonging to a customer. |
| `{prefix}awm_service_items` | Catalogue of wash services. |
| `{prefix}awm_bookings` | Appointments (aggregate root). |
| `{prefix}awm_booking_items` | Line items per booking. |
| `{prefix}awm_settings` | Structured settings not suited to `wp_options`. |
| `{prefix}awm_logs` | Structured application log. |
| `{prefix}awm_event_log` | Domain event audit trail. |

`$wpdb->prefix` (not `base_prefix`) is used so multisite installations receive
per-site data by default.

### 10.4 Indexes

Indexes are designed against known query patterns, not added reactively:

| Table | Index | Serves |
|---|---|---|
| `bookings` | `(branch_id, scheduled_at)` | Calendar / day view — the highest-frequency query. |
| `bookings` | `(branch_id, status, scheduled_at)` | Filtered dashboard lists. |
| `bookings` | `(customer_id, scheduled_at DESC)` | Customer booking history. |
| `bookings` | `(reference)` UNIQUE | Public lookup by reference code. |
| `customers` | `(branch_id, phone)` | Phone lookup — the primary identifier at the counter. |
| `customers` | `(user_id)` | Portal login mapping. |
| `vehicles` | `(customer_id)` | Vehicle list per customer. |
| `vehicles` | `(branch_id, plate)` | Plate lookup at the counter. |

Column order in composite indexes follows equality-first, range-last — the
leading `branch_id` also makes every index compatible with branch scoping.

### 10.5 Money and time conventions

Two conventions that are effectively irreversible after launch, and are
therefore fixed now:

**Money.** Stored as `BIGINT` in **minor units** (2550 = 25.50), with an
explicit `currency` column (ISO 4217). Never `FLOAT`, never `DOUBLE`. Floating
point cannot represent 0.10 exactly; accumulated rounding error in financial
totals is a defect that destroys operator trust. All arithmetic passes through
the `Money` value object.

**Time.** All timestamps stored **UTC**, converted to site or branch timezone at
the presentation boundary only. Booking times additionally record the originating
timezone. This is not optional for a scheduling product: without it, a daylight
saving transition silently shifts every future appointment by an hour.

### 10.6 Future scalability

- Repositories return paginated result sets; unbounded `SELECT *` is prohibited.
- Reporting uses purpose-built read queries and materialized daily rollups, not
  aggregation over the full transactional table.
- The repository interface allows a different persistence implementation
  (external database, read replica) with no change to Application code.
- `awm_logs` and `awm_event_log` are subject to scheduled retention pruning so
  they cannot grow without bound.

### 10.7 Multi-branch support

Per [ADR-008](#adr-008--branch_id-present-in-the-schema-from-the-first-migration):

- Every business table carries `branch_id` from migration #1.
- `AbstractRepository` applies branch scoping **by default**; retrieving
  cross-branch data requires an explicit, named opt-out method.
- Capabilities are branch-aware, enabling a per-branch manager role later.
- Single-branch installs never see the concept in the UI.

Making the scoped query the default and the unscoped query explicit means the
safe path is also the easy path.

---

## 11. Domain Events

### 11.1 Mechanics

- Events are **immutable** objects (readonly properties), named in the **past
  tense** — they record what happened, not what should happen.
- Dispatched **after transaction commit** ([ADR-010](#adr-010--domain-events-with-a-synchronous-in-process-dispatcher)).
- Each is mirrored to a WordPress action, `awm_{snake_case_event_name}`, for
  third-party integration.
- Listeners must be **idempotent** and must not throw. A failing listener is
  logged; it never breaks the originating use case.

### 11.2 Event catalogue

Status legend: **Planned** = designed, not yet implemented. **Live** = emitted by
shipped code. Events carry a scalar payload only and are mirrored to an
`awm_{name}` WordPress action ([§11.1](#111-mechanics)).

| Event | Dispatched by | Listeners | Status |
|---|---|---|---|
| `BranchCreated` | `Branch::create()` → `WpdbBranchRepository::save()` | (none yet) · (future) audit log, "configure hours" nudge | **Live** — Phase 2 |
| `BranchUpdated` | `Branch::{rename,changeSchedule,changeTimezone,changeCurrency,changePhone,changeEmail,changeAddress}()` | (none yet) · (future) audit log | **Live** — Phase 2 |
| `BranchActivated` | `Branch::activate()` | (none yet) · (future) audit log | **Live** — Phase 2 |
| `BranchDeactivated` | `Branch::deactivate()` | (none yet) · (future) cancel/reschedule future bookings, remove from public forms | **Live** — Phase 2 |
| `CustomerCreated` | `Customer::create()` → `WpdbCustomerRepository::save()` | (none yet) · (future) welcome notification, audit log, loyalty enrolment | **Live** — Phase 2 |
| `CustomerUpdated` | `Customer::{changeName,changePhone,changeEmail,changeNotes,setMarketingConsent,changePreferredLanguage}()` | (none yet) · (future) audit log, marketing sync | **Live** — Phase 2 |
| `CustomerActivated` | `Customer::activate()` | (none yet) · (future) audit log | **Live** — Phase 2 |
| `CustomerDeactivated` | `Customer::deactivate()` | (none yet) · (future) audit log, exclude from booking flows | **Live** — Phase 2 |
| `VehicleCreated` | `Vehicle::register()` → `WpdbVehicleRepository::save()` | (none yet) · (future) audit log | **Live** — Phase 2 |
| `VehicleUpdated` | `Vehicle::{changePlate,changeType,changeVin,changeSpecification,changeNotes}()` | (none yet) · (future) audit log | **Live** — Phase 2 |
| `VehicleActivated` | `Vehicle::activate()` | (none yet) · (future) audit log | **Live** — Phase 2 |
| `VehicleDeactivated` | `Vehicle::deactivate()` | (none yet) · (future) audit log | **Live** — Phase 2 |
| `VehicleOwnershipTransferred` | `Vehicle::transferOwnership()` via `VehicleService` | (none yet) · (future) loyalty re-attribution, ownership-history table | **Live** — Phase 2 |
| `BookingCreated` | `BookingService::create()` | Customer confirmation · staff alert · audit log · (future) calendar sync, webhook | Planned — Phase 3 |
| `BookingConfirmed` | `BookingService::confirm()` | Customer confirmation · audit log | Planned — Phase 3 |
| `BookingRescheduled` | `BookingService::reschedule()` | Customer notification · slot release · audit log | Planned — Phase 3 |
| `BookingCancelled` | `BookingService::cancel()` | Customer notification · slot release · (future) refund · audit log | Planned — Phase 3 |
| `BookingCompleted` | `BookingService::complete()` | Receipt · (future) loyalty points, review request · audit log | Planned — Phase 3 |
| `BookingNoShow` | `BookingService::markNoShow()` | Audit log · (future) customer reliability scoring | Planned — Phase 3 |
| `PaymentReceived` | `PaymentService::record()` | Receipt · audit log | Planned — Phase 7 |
| `PaymentFailed` | `PaymentService::fail()` | Operator alert · audit log | Planned — Phase 7 |

### 11.3 Listener registration

Listeners are bound in service providers, keeping the wiring explicit and
greppable. **Every event must have its listeners documented in the table above.**
An undocumented listener is a maintenance hazard — it makes system behaviour
unpredictable from reading the code.

---

## 12. Logging Strategy

### 12.1 Architecture

A PSR-3 `LoggerInterface` implementation, injected wherever logging is needed.
PSR-3 is chosen so the logger can be swapped for Monolog, or piped to an
external service, without touching a single call site.

**Handlers:**

| Handler | Destination | Use |
|---|---|---|
| `DatabaseHandler` | `awm_logs` | Default. Queryable from the admin diagnostics screen. |
| `FileHandler` | `wp-content/uploads/awm-logs/` (`.htaccess`-protected, non-guessable filename) | High-volume or debug-level output. |
| `WpDebugHandler` | `error_log()` | Active only when `WP_DEBUG` is on. |
| `NullHandler` | — | Test environments. |

### 12.2 Levels

Standard PSR-3 levels. Configured minimum level defaults to `warning` in
production and `debug` when `WP_DEBUG` is enabled.

| Level | Used for |
|---|---|
| `emergency` / `critical` | Migration failure, data corruption, unusable plugin state. |
| `error` | Failed payment capture, notification delivery failure, unhandled exception. |
| `warning` | Deprecated usage, retryable API failure, suspicious input rejected. |
| `notice` / `info` | Booking created, migration applied, settings changed. |
| `debug` | Query traces, API payloads. Never in production by default. |

### 12.3 Rules

- **Structured context, not string interpolation.** `$log->info('Booking created', ['booking_id' => 42])` — never `"Booking {$id} created"`. Structured entries are filterable and machine-readable.
- **Never log secrets.** API keys, tokens, and full payment details are redacted by a scrubbing processor before any handler sees them.
- **PII is minimized.** Log identifiers, not names, phone numbers, or plate
  numbers, unless the entry's purpose requires them.
- **Retention is bounded.** A scheduled task prunes entries older than a
  configurable window (default 30 days) so logs cannot fill a customer's disk.
- **Logging never breaks the request.** All handler failures are swallowed.

---

## 13. Notification Architecture

### 13.1 Pipeline

```
 Domain Event  (BookingCreated)
        │
        ▼
 NotificationListener      Decides IF a message is warranted
        │                  (operator settings, customer opt-in, quiet hours)
        ▼
 NotificationService       Selects channels, resolves recipient,
        │                  builds the message from a template
        ▼
 ChannelRegistry           Resolves configured, available channels
        │
        ├──▶ WhatsAppCloudChannel
        ├──▶ EmailChannel
        ├──▶ SmsChannel        (Twilio, etc.)
        └──▶ ClickToChatChannel (link generation, no API)
        │
        ▼
 Delivery attempt  →  logged  →  retried on transient failure
```

### 13.2 Channel contract

```php
interface NotificationChannelInterface {
    public function id(): string;
    public function isConfigured(): bool;
    public function supports(NotificationInterface $n): bool;
    public function send(NotificationInterface $n): DeliveryResult;
}
```

Adding WhatsApp Cloud API, Twilio, or any future provider is **one new class
plus one container binding**. No existing file is modified. This is the
Open/Closed Principle delivering its actual value.

### 13.3 Templates and localization

Message bodies are templates with typed placeholders, editable by the operator,
translatable, and resolved through the same theme-override mechanism as visual
templates ([ADR-007](#adr-007--overridable-theme-templates-zero-html-in-core)).
Placeholder substitution is escaped per channel — an HTML email and a plain-text
SMS have different escaping requirements, and the channel owns that concern.

### 13.4 Reliability

- **Failures never break the originating action.** A booking succeeds even if
  every notification channel is down.
- **Retry with backoff** for transient failures, capped, via scheduled events.
- **Delivery is recorded** — attempt, status, provider response — so an operator
  asking "did the customer get the message?" has an answer.
- **Rate limits are respected** per provider.
- **Quiet hours** are enforced per branch: a car wash should not text a customer
  at 03:00.

### 13.5 Consent

Opt-in state is stored per customer per channel and checked before every send.
This is a legal requirement in most markets, not a courtesy, and it belongs in
the pipeline rather than in each listener.

---

## 14. Security Strategy

Security is layered; no single control is trusted alone.

### 14.1 Input

- All input sanitized at the boundary with the type-appropriate function.
- Superglobals are accessed **only** in request-handling classes, never in
  Application or Domain.
- Validation happens twice, deliberately: **format** at the boundary, **business
  rules** in the Domain. A value object like `PhoneNumber` cannot hold an invalid
  value, which makes invalid state unrepresentable rather than merely unlikely.

### 14.2 Output

- Every echo is escaped at the point of output — `esc_html`, `esc_attr`,
  `esc_url`, `wp_kses_post`. Escaping "earlier, once" is an anti-pattern; it
  loses track of context.
- JSON responses via `wp_send_json_*`.
- Enforced by the WPCS `EscapeOutput` sniff in CI ([ADR-009](#adr-009--psr-12-base-style-with-wpcs-as-a-security-ruleset)).

### 14.3 Database

- **Every** query uses `$wpdb->prepare()`. No exceptions, no "it's just an
  integer".
- Table and column names are never interpolated from user input; identifiers come
  from an allowlist.
- `LIKE` operands passed through `$wpdb->esc_like()`.

### 14.4 Authorization

- **Custom capabilities**, never bare `manage_options`:
  `awm_manage_bookings`, `awm_view_reports`, `awm_manage_settings`,
  `awm_manage_customers`, `awm_manage_branches`.
- Roles: `awm_manager`, `awm_staff`, plus administrator grants.
- Capability checks in **every** admin handler and REST `permission_callback`.
- Ownership verified for customer-facing actions: a customer may read their own
  booking and no one else's. This is checked in the Application layer, not the
  controller, so every entry point inherits it.
- Branch-scoped capability checks, ready for per-branch managers ([ADR-008](#adr-008--branch_id-present-in-the-schema-from-the-first-migration)).

### 14.5 Request integrity

- Nonces on all state-changing requests, admin and frontend.
- REST uses cookie auth + nonce for same-origin, application passwords or tokens
  for external clients.
- Rate limiting on public endpoints (booking creation, lookup) to prevent
  enumeration and spam.
- No sensitive data in URLs — a booking reference in a query string ends up in
  server logs, browser history, and referrer headers.

### 14.6 Secrets

- API keys stored in options, never in code or version control.
- Encrypted at rest where the host provides a key; otherwise access-restricted
  and redacted from all logs and diagnostics output.
- Never exposed via REST, never rendered into an admin page's HTML source.

### 14.7 Files and dependencies

- `defined('ABSPATH') || exit;` at the top of every PHP file.
- No direct file execution paths; no user-supplied paths in `include`.
- Uploads (if introduced) validated by MIME and extension, stored outside the
  webroot or in a directory with execution disabled.
- Dependencies minimized ([ADR-003](#adr-003--custom-lightweight-psr-11-service-container)) and scoped ([ADR-005](#adr-005--vendor-dependency-scoping)). Every dependency is an attack surface we did not write.

### 14.8 Data protection

- Personal data export and erasure integrated with WordPress's privacy tools —
  a GDPR requirement, and cheap to implement when designed in.
- PII minimized in logs ([§12.3](#123-rules)).
- Configurable retention for completed bookings.

---

## 15. Coding Standards

### 15.1 Language baseline

- **PHP 8.2 minimum.** Enforced by a runtime guard that degrades to an admin
  notice, not a fatal error ([§9.1](#91-bootstrap-every-request)).
- `declare(strict_types=1);` in **every** PHP file, without exception. Type
  coercion is a defect source; strict types convert silent wrong answers into
  loud failures.
- Modern PHP is used where it improves clarity: readonly properties, enums,
  constructor promotion, first-class callables, named arguments, `never`, and
  intersection/union types.
- **Enums for all fixed sets** (`BookingStatus`, `PaymentStatus`,
  `NotificationChannel`). String constants permit invalid values; enums do not.

### 15.2 Style

PSR-12, with WPCS retained for security and i18n sniffs ([ADR-009](#adr-009--psr-12-base-style-with-wpcs-as-a-security-ruleset)).

### 15.3 Naming conventions

| Element | Convention | Example |
|---|---|---|
| Namespace | `StudlyCase`, singular | `AutoWashManager\Domain\Booking` |
| Folder | `StudlyCase`, matching namespace | `src/Domain/Booking/` |
| Class file | `{ClassName}.php` (PSR-4) | `BookingService.php` |
| Class | `StudlyCase`, noun | `BookingService` |
| Interface | `StudlyCase` + `Interface` | `BookingRepositoryInterface` |
| Abstract class | `Abstract` + `StudlyCase` | `AbstractRepository` |
| Trait | `StudlyCase` + `Trait` | `HasTimestampsTrait` |
| Enum | `StudlyCase`, singular | `BookingStatus` |
| Event | `StudlyCase`, **past tense** | `BookingConfirmed` |
| Internal method | `camelCase`, verb-first | `findByCustomer()` |
| Hooked callback / public API function | `snake_case`, prefixed | `awm_get_booking()` |
| Property / variable | `camelCase` | `$scheduledAt` |
| Class constant | `SCREAMING_SNAKE_CASE` | `DEFAULT_DURATION` |
| Global constant | `AWM_` prefix | `AWM_VERSION` |
| DB table | `{prefix}awm_` + plural snake | `wp_awm_bookings` |
| DB column | `snake_case` | `scheduled_at` |
| Option key | `awm_` + snake | `awm_db_version` |
| Hook | `awm_` + snake | `awm_booking_created` |
| Text domain | fixed | `autowash-manager` |
| CSS class | `awm-` + kebab | `awm-booking-form` |

### 15.4 Documentation

- DocBlocks required on all public methods; `@throws` documented.
- Comments explain **why**, never **what**. Code that needs a comment to explain
  what it does should be rewritten.
- Complex business rules cite the requirement they implement.

### 15.5 Quality gates

| Tool | Requirement |
|---|---|
| PHPCS | Zero errors against `phpcs.xml.dist`. |
| PHPStan | Level 8, zero errors. |
| PHPUnit | Domain and Application logic covered; every bug fix ships with a regression test. |
| Layer boundaries | Enforced in CI ([§7](#7-dependency-graph)). |

---

## 16. Performance Strategy

Performance is a design constraint, not a later optimization pass. The target: a
site with 100,000 bookings performs indistinguishably from one with 100.

### 16.1 Indexes

Designed against known access patterns ([§10.4](#104-indexes)). Every new query
pattern is checked against `EXPLAIN` before it ships; a full table scan in a
user-facing path is a defect.

### 16.2 Caching

Layered, all through a cache abstraction so the strategy can change centrally:

| Layer | Use |
|---|---|
| Request-scoped memoization | Prevents the same entity being loaded twice in one request. |
| `wp_cache_*` object cache | Hot reads — settings, catalogue, branches. Backed by Redis/Memcached where available, in-memory otherwise. |
| Transients | Expensive, tolerably-stale computations: report aggregates, availability grids. |

**Invalidation is event-driven**, keyed to domain events rather than TTL
guessing. Cache groups are versioned so a bulk invalidation is a single version
bump rather than an unbounded key deletion.

### 16.3 Lazy loading

- Container bindings are closures; nothing is constructed until requested
  ([§8.1](#81-container)).
- Admin, REST, Elementor, and frontend services register conditionally by
  context.
- Assets enqueue **only** on screens that need them. A booking plugin must not
  load its calendar JavaScript on every page of the site.
- Entity relations load on demand, with explicit eager-loading available to avoid
  N+1 queries in list views.

### 16.4 Pagination

- **All** repository list methods are paginated. There is no unbounded `findAll()`.
- Cursor-based pagination for large exports; offset pagination degrades badly at
  depth.
- Row counts cached separately — `COUNT(*)` on a large table is not free.

### 16.5 Query discipline

- Select named columns; never `SELECT *`.
- N+1 patterns eliminated by batch loading.
- Aggregate in SQL, not PHP.
- Bulk operations batched, never row-by-row in a loop.
- Reporting reads from daily rollups rather than scanning the transactional table.

### 16.6 Frontend

- No jQuery dependency in new code.
- Assets versioned by plugin version for cache-busting; minified in `assets/dist/`.
- Booking availability fetched asynchronously so initial page render is never
  blocked on a schedule computation.

---

## 17. Future Modules

Each entry names the **seam** that makes it additive rather than invasive. If a
future module has no seam, that is a gap in the current architecture and should
be treated as a finding.

| Module | Seam | Depends on |
|---|---|---|
| **Employees / Staff** | New Domain + tables; `branch_id` already present; assignment via booking line items | Phase 3 |
| **Multiple Branches (UI)** | Schema already complete ([ADR-008](#adr-008--branch_id-present-in-the-schema-from-the-first-migration)); UI + branch-scoped capabilities only | Phase 4 |
| **Online Payments** | `PaymentGatewayInterface` + registry; `PaymentReceived` event | [ADR-012](#adr-012--payments-and-catalogue-relationship-to-woocommerce) resolution |
| **WhatsApp Cloud API** | `NotificationChannelInterface` — one class | Phase 7 |
| **Click to Chat** | `NotificationChannelInterface` (link generation, no API) | Phase 7 |
| **SMS (Twilio et al.)** | `NotificationChannelInterface` | Phase 7 |
| **Email notifications** | `NotificationChannelInterface` | Phase 7 |
| **Loyalty Program** | Listener on `BookingCompleted`; no change to booking code | Phase 3 events |
| **Memberships / Subscriptions** | New Domain; pricing strategy interface in catalogue | Payments |
| **REST API** | Phase 6 deliverable; already in the layer plan | Phase 6 |
| **Mobile app** | Consumes the same REST API and the same Application services | Phase 6 |
| **PWA** | Frontend layer + REST; no core change | Phase 6 |
| **AI features** (demand forecasting, smart scheduling) | Services return DTOs rather than markup, so they are directly model-consumable; `AvailabilityCalculator` is strategy-swappable | Phase 3 |
| **Webhooks** | Listener on any domain event | Phase 3 events |
| **Calendar sync** (Google/Outlook) | Listener on booking events + `Infrastructure\Http` | Phase 3 events |
| **Multi-currency** | `Money` value object already carries currency ([§10.5](#105-money-and-time-conventions)) | — |

---

## 18. Module Documentation Standard

**Effective from Phase 2.** Every new module ships with documentation, and the
documentation is part of the deliverable — a module without it is not complete
and is not reviewable.

Module documentation lives in `docs/modules/{module}.md` and is linked from this
document. ARCHITECTURE.md remains the architectural source of truth; module docs
describe how one module realises it.

### Required sections

Every module document must contain all six. "Not applicable" is an acceptable
entry, but the heading stays so its absence is a visible decision rather than an
oversight.

**1. Architecture explanation**
What the module is responsible for, and — as importantly — what it is *not*.
Which layers it occupies, which contracts it defines, which it implements. Any
deviation from the general patterns in this document, with justification.

**2. Sequence diagram (if applicable)**
Required for any flow crossing three or more classes, and for anything involving
a transaction, an external call, or event dispatch. Mermaid `sequenceDiagram`,
inline. Booking creation will need one; a value object will not.

**3. Entity relationship explanation**
Entities and value objects owned by the module. Cardinality, ownership, and
aggregate boundaries — which entity is the root, and which objects may only be
modified through it. Mermaid `erDiagram` where more than two entities relate.
Every foreign key documented with its ownership and deletion semantics.

**4. Data flow explanation**
How data enters the module (shortcode, REST, admin form, event), how it is
validated, where it is transformed, where it is persisted, and what leaves.
Explicit about the DTO boundary: entities must never reach Presentation.

**5. Testing strategy**
What is unit-tested without WordPress, what requires integration tests, and
what is deliberately not tested — with reasons. Named edge cases that must be
covered. For anything touching money, time, or booking state, this section is
mandatory and specific.

**6. Future extension points**
Where the module is designed to be extended: hooks fired, events emitted,
interfaces intended for further implementation, and settings anticipated. Also
what is deliberately closed, and why. This section is what prevents a later
feature becoming a refactor.

### Rules

- Documentation is written **with** the code, not afterwards. A phase that ships
  code without its module docs is incomplete.
- Every domain event introduced must also be added to [§11](#11-domain-events)
  with its dispatcher and every listener.
- Every architectural decision made while building a module becomes an ADR here
  before the phase closes.
- When code and documentation disagree, that is a defect in one of them and is
  resolved before review, not noted for later.

---

## 19. Decision Log

### Phase 0 — Architecture proposal (2026-07-22)

**New decisions**

| ADR | Decision |
|---|---|
| ADR-001 | Custom tables instead of CPT |
| ADR-002 | PSR-4 + Composer |
| ADR-007 | Overridable theme templates; zero HTML in core |
| ADR-008 | `branch_id` from day one |

**Notable amendments to the original brief**

1. **Multi-branch moved from "future" to "foundation."** Engineering
   recommendation, accepted. Retrofitting tenancy across live customer data is a
   high-risk release; the column costs almost nothing now. → ADR-008
2. **"Never hardcode frontend layouts" clarified.** The intent (design belongs
   to Elementor) is fully preserved. The literal reading (ship no markup) was
   amended: a booking form is a control surface, and a product that is unusable
   until a designer intervenes is not shippable. Resolution: functional,
   minimally-styled, theme-overridable defaults with negligible CSS. → ADR-007

**Open questions raised**

- Distribution / licensing model → ADR-011
- Payments and WooCommerce relationship → ADR-012

---

### Phase 1 — Foundation (implemented 2026-07-22, awaiting review)

**New decisions**

| ADR | Decision |
|---|---|
| ADR-003 | Custom lightweight PSR-11-shaped container instead of a DI framework |
| ADR-004 | Versioned, forward-only migration system |
| ADR-005 | Vendor dependency scoping via PHP-Scoper / Strauss |
| ADR-006 | Hook subscribers instead of scattered `add_action` |
| ADR-009 | PSR-12 base style with WPCS as a security ruleset |
| ADR-010 | Domain events with a synchronous, post-commit dispatcher |
| ADR-013 | Zero runtime Composer dependencies |

**Decisions accepted by product**

- **ADR-011** — single premium plugin for v1, with the modularity to support
  Free/Pro/extension editions later without architectural change.
- **ADR-012** — fully standalone; WooCommerce only ever an optional bridge, never
  a hard dependency.

**Modified decisions**

- **Coding standard resolved.** Phase 0 carried an unresolved conflict between
  "WordPress Coding Standards" and PSR-4. Product direction specified PSR-12, so
  the conflict is settled. → ADR-009.
- **`LoggerInterface` relocated from Infrastructure to Core.** As originally
  written, §5 placed the logging contract in Infrastructure. That is
  incompatible with §7: Application services must be able to log, and
  Application → Infrastructure is a forbidden dependency. The contract now lives
  in `Core\Logging`; implementations remain in `Infrastructure\Logging`. A
  documentation defect caught by implementing the rules as executable code —
  which is the argument for doing so.

**Scope added**

- **Domain Events** were introduced by product direction after the Phase 0
  proposal. Assessed as a strong addition: the seam that makes notifications,
  loyalty, webhooks and calendar sync additive rather than invasive edits to
  `BookingService`. → ADR-010.
- **Continuous Integration** approved for Phase 1: composer validation, lint,
  layer rules, PHPCS, PHPStan, PHPUnit across PHP 8.2/8.3/8.4.
- **Executable architecture enforcement** approved. `bin/check-layers.php`
  implements §7 as a build gate rather than a convention.

**Scope deliberately excluded from Phase 1**

- **Business tables.** Migration 1.0.0 creates only `awm_logs` and
  `awm_event_log`. Branches, customers, vehicles, catalogue and bookings arrive
  in Phase 2 with the entities that give their columns meaning. A shipped
  migration cannot be edited (ADR-004), so guessing at a schema before the domain
  model exists is a permanent commitment to a guess.
- **Default branch seed.** Moves to Phase 2 with the `branches` table. ADR-008 is
  unaffected — the schema commitment stands.
- **`AbstractRepository`.** Deferred to Phase 2. Designing a base class before its
  first two concrete subclasses exist is speculative generality.
- **Settings table.** Phase 1 settings live in a single `wp_options` row via
  `Core\Config\Config`. The `awm_settings` table arrives when structured,
  queryable settings are actually needed.

**Deprecated decisions**

- None.

**Still open**

- Whether the wash-service catalogue should be a CPT rather than a custom table
  ([ADR-001](#adr-001--custom-database-tables-instead-of-custom-post-types)
  alternatives) — deferred to Phase 2, low cost to revisit at that point.

---

### Phase 1 — Review amendments (2026-07-23)

Raised during Phase 1 review and resolved before acceptance.

**New decisions**

| ADR | Decision |
|---|---|
| ADR-014 | Core layer role, boundaries and admission criteria |

**Code changes**

- **Core→Database dependency eliminated.** `Activator` and `Upgrader` imported
  `Database\Migration\Migrator` directly. `SchemaUpdaterInterface` is now
  declared in `Core\Lifecycle`, implemented by `Migrator`, and connected by
  `DatabaseProvider`. Core imports nothing outward.
- **`bin/check-layers.php` now enforces the Core rule**, so the hole cannot
  reopen silently. This was previously the one boundary the checker did not
  cover.

**Process changes**

- **[§18 Module Documentation Standard](#18-module-documentation-standard)**
  added. From Phase 2, every module ships six documented sections. Documentation
  is part of the deliverable.
- **`.claude/` and other editor/AI metadata are git-ignored.**

---

### Phase 1 — Verification (2026-07-23)

**Verification debt: RESOLVED.** PHP 8.2.31 and Composer 2.10.2 were installed on
the development machine and the full pipeline executed.

| Gate | Result |
|---|---|
| `composer install` | 36 packages, no conflicts |
| `php bin/lint.php` | 53 files, no syntax errors |
| `php bin/check-layers.php` | 36 files, no forbidden dependencies |
| PHPCS (PSR-12 + WPCS security) | 0 errors, 0 warnings |
| PHPStan level 8 | 0 errors, 0 suppressions |
| PHPUnit | 45 tests, 66 assertions, all passing |
| `composer qa` | **exit code 0** |

**New decisions**

| ADR | Decision |
|---|---|
| ADR-015 | `autowash` as the single global prefix — **proposed, then rejected** |
| ADR-016 | `awm` retained as the internal prefix; declared to WPCS as `awm_` |

**Defects found by execution, and fixed**

The pipeline found genuine faults, not just style noise. Recorded because each
justifies the tooling that caught it:

1. **`bin/check-layers.php` caught a real architecture violation on its first
   run.** `Admin\Notice\NoticeService` (Presentation) imported
   `Database\Migration\Migrator` to read its failure-option key. Fixed by adding
   `SchemaFailure` and `SchemaUpdaterInterface::lastFailure()` in Core, so
   presentation reports a schema failure without touching persistence.
2. **Unsound container type.** `bind()` and `singleton()` documented their
   factory as `Closure(ContainerInterface)` while resolution passes the concrete
   `Container`. A closure accepting the narrower type is not substitutable for
   one accepting the interface. Corrected rather than suppressed.
3. **Two dynamically-built SQL statements.** `columnExists()` and `indexExists()`
   used `sprintf()` to interpolate a table identifier into `SHOW COLUMNS` /
   `SHOW INDEX`. Rewritten against `information_schema`, where the table name is
   a bound parameter and the query string is a literal.
4. **Non-existent sniff reference.** `WordPress.CodeAnalysis.EmptyPHPStatement`
   moved to `Generic.` in WPCS 3.x, which made PHPCS abort rather than run — the
   ruleset had never been exercised.
5. **PHPCompatibility enum false positives.** Reports `$this` and `self` in enum
   methods as invalid. Excluded by error code with justification; our minimum is
   PHP 8.2 where both are valid.
6. **Global scope leak in `uninstall.php`.** Loop variables at file scope.
   Wrapped in a function.

**Notes**

- PHPStan printed an advisory that version 2.x is available (adds level 10, list
  types, lower memory). Deliberately **not** upgraded: changing the analyser
  mid-phase would mix tooling churn with foundation work. Worth scheduling
  between phases.
- `phpstan.neon.dist` carries **no `ignoreErrors` entries**. Every finding had a
  real fix. Any future entry must document why the code cannot be corrected
  instead.
- `tests/Integration/` exists but is empty. The foundation is deliberately
  testable without WordPress; the first integration tests arrive in Phase 2 with
  the repositories, where real-MySQL behaviour cannot be verified with a double.

**Phase 1 is verified and complete.**

---

### Phase 1 — Acceptance (2026-07-23)

Phase 1 formally accepted by product.

**Reversal**

- **ADR-015 rejected; [ADR-016](#adr-016--awm-retained-as-the-internal-prefix)
  adopted.** The `awm` internal prefix is restored across all 18 files. Product
  judged a concise internal API more valuable than the marginal collision
  protection of a longer prefix, and directed that the PHPCS configuration be
  adjusted rather than the naming convention.

**What the reversal uncovered**

Implementing it revealed that the obvious configuration adjustment is a trap.
Excluding `ShortPrefixPassed` does not "keep the prefix and skip the length
check" — WPCS discards the rejected prefix and the sniff then has nothing to
enforce, reporting success while checking nothing. Declaring the prefix as
`awm_` (four characters including the underscore) satisfies WPCS with **no
exclusion**, and both directions were verified empirically. Full detail in
ADR-016.

**Pipeline after reversal:** lint 53 files · layers 36 files · PHPCS 0/0 ·
PHPStan level 8 clean · PHPUnit 45 tests, 66 assertions · `composer qa` exit 0.

**Phase 1 accepted. Phase 2 authorised.**

---

### Phase 2 — Step 1: Value Objects (2026-07-23)

Module documentation: [`docs/modules/value-objects.md`](docs/modules/value-objects.md)

**Decisions taken by product**

| Decision | Choice | Consequence |
|---|---|---|
| Phone validation | Own E.164 normaliser, no dependency | Honours ADR-013. Validates structure, not assignment; unassigned-but-well-formed numbers fail at delivery instead. |
| Entity identifiers | Typed ID value objects | `CustomerId` and `VehicleId` are distinct types. Transposed-argument bugs become static-analysis errors instead of silent data corruption. |
| Currency | Carried inside `Money` | Cross-currency arithmetic throws. Costs one column now; retrofitting would be a migration on financial records. |

**Delivered**

`Money`, `Currency`, `PhoneNumber`, `EmailAddress`, `DateRange`, `AbstractId`,
`BranchId`, `CustomerId`, `VehicleId`, `PlateNumber`, `InvalidValueException`.

**Design notes worth carrying forward**

- **The currency exponent is data, not an assumption.** JPY is exponent 0, KWD is
  3. Hard-coding "two decimal places" would charge 100× or 1000× the correct
  amount, silently.
- **`DateRange` is half-open, `[start, end)`.** A bay booked 09:00–10:00 and
  another 10:00–11:00 must not collide, or availability reports "full" on a
  half-empty day.
- **`PlateNumber` stores two forms** — display and comparable. Matching on raw
  input creates duplicate vehicles and splits the service history a wash business
  depends on.
- **Private constructors, named factories.** `new Money(2550, $usd)` gives no
  clue whether 2550 is cents or dollars; `fromMinorUnits()` does.
- **Domain exceptions are untranslated.** Domain cannot call `__()` — WordPress
  is not loaded. Translation happens where the failure is caught.

**Verification:** lint 67 files · layers 47 files · PHPCS 0/0 · PHPStan level 8
clean · PHPUnit **146 tests, 210 assertions** · `composer qa` exit 0.

**Next:** Step 2 — Branch domain, including the default-branch seed deferred
from Phase 1.

---

### Phase 2 — Namespace standardisation and process correction (2026-07-23)

**Namespace changed:** `AutoWash\Manager\` → `AutoWashManager\`

Single-segment PSR-4 root, by product direction. Applied across 201 occurrences
in 70 files: composer autoload maps, every `namespace` and `use` statement,
`@package` tags, the fully-qualified bootstrap calls, `ROOT_NAMESPACE` in
`bin/check-layers.php` (which the layer rules key off), and all documentation.

Done at this point specifically because every file added from here would
otherwise have needed migrating too. Directory layout, plugin slug, text domain
and the `awm_` prefix are unchanged.

**Process correction — recorded because it is binding**

The agreed workflow is:

> **Explain → wait for approval → implement → review → wait again.**

This was breached during Phase 2 Step 1: architectural options were presented,
answers received, and ~1,100 lines implemented in the same pass without an
approval gate. **Answering a design question is not approval to build.** The
gate exists to catch a wrong pattern before it is replicated, which is the whole
economic argument for the phased process.

Applies even when the recommendation looks obvious — arguably most of all then,
since that is when the temptation to skip the gate is strongest.

**Development strategy — vertical slices**

Superseding the horizontal ordering originally planned for Phase 2 (all domains
→ all schema → all repositories → all tests). Each domain is now completed
end to end before the next begins:

> Architecture → Entity → Value Objects → Migration → Repository → Tests →
> Documentation → Review

**Reason:** a horizontal pass would build three repositories against an
unvalidated pattern, so a flaw in the repository shape would be found three
times and fixed three times. A vertical slice validates the pattern once, on
Branch, while it is still cheap to change.

**Order:** Branch → Customer → Vehicle. Branch is first because both of the
others carry `branch_id` (ADR-008), so its shape constrains theirs.

---

### Phase 2 — Branch vertical slice (2026-07-23)

Module documentation: [`docs/modules/branch.md`](docs/modules/branch.md)

**New decisions**

| ADR | Decision |
|---|---|
| ADR-017 | Domain events live in `Domain\Shared\Event`; Core's dispatcher depends inward on them |
| ADR-018 | Branches are deactivated, never deleted (no `delete()`, no `Deleted` status) |
| ADR-019 | Weekly schedule stored as versioned JSON, serialized only in Infrastructure |

**Delivered**

- **Domain:** `Branch` (aggregate root), `BranchStatus`, `Slug`, `WeeklySchedule`,
  `OperatingHours`, `TimeOfDay`, `DayOfWeek`, `Timezone` (shared),
  `CurrencyChangeGuardInterface` + `NoFinancialRecordsGuard`,
  `BranchRepositoryInterface`, four branch events, two typed exceptions,
  `Pagination` + `PaginatedResult` (shared).
- **Infrastructure:** `WpdbBranchRepository`, `BranchMapper`,
  `WeeklyScheduleSerializer`.
- **Database:** `AbstractRepository`, migration 1.1.0 (`CreateBranchTable`),
  `DefaultBranchSeeder`, `InstallationSeederInterface` (Core contract).

**Architecture caught by the checker, and fixed**

- **Domain → Core event dependency.** Branch events extending `Core\Event`'s base
  made Domain depend on Core. Resolved by relocating the event contract to
  `Domain\Shared\Event` and having the Core dispatcher depend inward (ADR-017).
  The layer checker gained its first `ALLOWED_EXCEPTIONS` entry, scoped to
  `Domain\Shared\Event` and tied to the ADR.
- **Presentation → Database** had already been caught and fixed in Phase 1; the
  same discipline applied here.

**Deferred item now delivered**

- The **default-branch seed** deferred from Phase 1 ships here as
  `DefaultBranchSeeder`, wired into the `Activator` through the new
  `InstallationSeederInterface`.

**Reusable patterns established for later slices**

- Aggregate records events; the repository releases them after a successful
  write (upholds ADR-010 end to end, verified by integration test).
- Repository interface in Domain, `wpdb` implementation in Infrastructure, a
  mapper and (where a structured value is stored) a serializer at the boundary.
- `AbstractRepository` provides scoping, hydration, pagination and prepared-SQL
  helpers, and nothing else. Branch scoping is opt-out; the unscoped read is an
  explicitly named method.

**Verification**

- lint 108 files · layers 73 files · PHPCS 0/0 · PHPStan level 8 · PHPUnit
  **251 tests, 408 assertions** · `composer qa` **exit 0**.
- One PHPStan `ignoreErrors` entry added, documented: `wpdb::prepare()` is typed
  `literal-string`, and `AbstractRepository` is the single audited place that
  assembles a query from controlled fragments before preparing it.
- Integration tests run against **SQLite**, not MySQL (no MySQL available in the
  environment). Logged as technical debt in `docs/modules/branch.md`; a MySQL CI
  service must close the gap before release.

**Technical debt recorded**

1. MySQL integration coverage (integration suite is SQLite-backed).
2. `is_default` single-row invariant enforced in code, not by a DB constraint.
3. `dbDelta` migration execution not exercised by tests.

**Still open**

- Whether the wash-service catalogue should be a CPT (ADR-001 alternatives) —
  revisited when the Catalog slice begins.

---

### Phase 2 — Customer vertical slice (2026-07-23)

Module documentation: [`docs/modules/customer.md`](docs/modules/customer.md)

**No new ADRs.** The slice applies existing decisions — a deliberate outcome. The
Branch slice established the aggregate/repository/mapper/migration pattern and
ADR-018 (deactivate, never delete); Customer follows them. Product direction:
create ADRs only for genuinely new architectural decisions, not implementation.

**Delivered**

- **Domain:** `Customer` (aggregate root), `CustomerStatus`, `CustomerType`, the
  polymorphic name (`CustomerName` + `PersonName` + `BusinessName`),
  `CustomerRepositoryInterface`, four events, two exceptions.
- **Infrastructure:** `WpdbCustomerRepository`, `CustomerMapper`.
- **Database:** migration 1.2.0 (`CreateCustomerTable`) — **schema version → 1.2.0**.

**Design decisions of record (applying existing principles)**

- **Two identities.** Phone is the business key (`UNIQUE(branch_id, phone)`);
  `CustomerId` is the surrogate PK. Phones change; a natural PK would cascade
  through vehicles and bookings.
- **Polymorphic name** (product decision #2). A business is not a person with a
  blank surname; `PersonName` and `BusinessName` are distinct, chosen by
  `CustomerType`, so invoicing/VAT can grow the business case without disturbing
  the person case.
- **Customer is the first production consumer of branch scoping.** The repository
  fixes the reusable rule: surrogate-key reads are unscoped (the id is globally
  unique); every collection and business-key query is scoped. Vehicle and Booking
  copy this.
- **PII-minimal events.** Customer events carry identifiers and changed field
  names, never personal data — applying §14.8 and the pattern `BranchUpdated`
  set.
- **`AbstractAggregate` deferred** to the rule of three (product decision #4),
  evaluated after Vehicle.
- **Tags deferred** — a future many-to-many table, never JSON or a column.

**Verification**

- lint 129 files · layers 89 files · PHPCS 0/0 · PHPStan level 8 (the one
  documented `ignoreErrors` entry is unchanged) · PHPUnit **303 tests, 524
  assertions** · `composer qa` **exit 0**.

**Technical debt recorded** (in `docs/modules/customer.md`)

1. MySQL integration coverage (shared with Branch; integration suite is SQLite).
2. **Phone search matches the stored E.164 form** — searching the local `0502…`
   format won't match a customer stored `+966502…`. Normalise the search term
   when it looks like a phone. Low effort, deferred to keep the slice focused.
3. `search()` uses `LIKE '%term%'`, un-indexable; fine at expected volumes.

---

### Phase 2 — Vehicle vertical slice (2026-07-23)

Module documentation: [`docs/modules/vehicle.md`](docs/modules/vehicle.md)

**No new ADRs.** The slice applies existing decisions. Two calls that might look
new are both applications of existing patterns:

- **Plate is a soft lookup key, not a hard-unique identity.** The "no two active
  vehicles share a plate" rule is enforced in the Application layer, not by a DB
  UNIQUE constraint (so legitimate plate re-use over time is not blocked). This
  was decided and approved in the Vehicle architecture review; it is a module
  rule recorded in the module doc, not an architecture-wide decision.
- **`Core\Transaction\TransactionInterface`.** So the new Application layer can
  control transaction boundaries without depending on Database. This is the same
  Core-contract inversion as ADR-014 (SchemaUpdaterInterface), not a new pattern.

**Delivered**

- **Domain:** `Vehicle` (aggregate root), `VehicleStatus`, `VehicleType`, reused
  `VehicleId`/`PlateNumber`, `VehicleRepositoryInterface`, five events, four
  exceptions.
- **Application (first use-case layer):** `VehicleService`, `RegisterVehicle`
  command. Owns cross-aggregate orchestration, the duplicate-active-plate rule,
  and transaction boundaries.
- **Infrastructure:** `WpdbVehicleRepository`, `VehicleMapper`.
- **Database:** migration 1.3.0 (`CreateVehicleTable`) — **schema version → 1.3.0**.
- **Core:** `TransactionInterface` (contract for the Database `TransactionManager`).

**Firsts for the project**

- **The Application layer is now real.** `VehicleService` is the first use-case
  service and the template Bookings will follow.
- **Transactions are used end to end for the first time.** Writes run inside
  `transactional()`, so events are buffered and released post-commit (ADR-010),
  finally exercising the Phase 1 machinery in production code.

**Verification:** lint 153 files · layers 108 files · PHPCS **0 errors, 0
warnings** · PHPStan level 8 (the single documented `ignoreErrors` entry
unchanged) · PHPUnit **363 tests, 662 assertions** · `composer qa` **exit 0**. No
skipped tests, no TODOs in production code.

**Technical debt recorded** (in the module doc)

1. MySQL integration coverage (SQLite-backed; project-wide).
2. Duplicate-plate check-then-write race (no DB constraint, by design).
3. Plate/`LIKE` search limitations (same family as Customer).
4. VIN has no value object yet (approved).

**Rule-of-three checkpoint reached.** Branch, Customer and Vehicle now share a
lifecycle shape. Whether to extract an `AbstractAggregate` is the next
evaluation — deliberately separate from this slice, awaiting review.

---

### Aggregate-infrastructure refactor (2026-07-23)

**New decision**

| ADR | Decision |
|---|---|
| ADR-020 | Shared aggregate infrastructure by composition (traits + marker), not a base class |

**What changed**

Three shared pieces added in `Domain\Shared\Aggregate` — `RecordsDomainEvents`,
`HasTimestamps`, `AggregateRoot` — and adopted by Branch, Customer and Vehicle,
one at a time with a full green pipeline after each. The extraction covers only
the byte-identical event buffer and timestamp pair. Identity (typed per
aggregate) and lifecycle (per aggregate) were deliberately left out — see
ADR-020 for the boundary and the reasoning.

**Nature of the change:** pure refactoring, zero functional change. No test
assertion changed; the existing suite was the safety net (any red would have
signalled altered behaviour). No public API, event, schema or migration change.

**Verification:** lint 156 files · layers 111 files · PHPCS 0/0 · PHPStan level 8
· PHPUnit **363 tests, 662 assertions** · `composer qa` **exit 0** after each of
the three aggregate refactors.

**Impact on future aggregates:** Booking and every later aggregate compose the
two traits and implement the marker, inheriting consistent event/timestamp
handling with no boilerplate, while keeping their own typed identity and their
own lifecycle. Booking's state machine is precisely why lifecycle was not
shared.

---

*End of document. Update before considering any phase complete.*
