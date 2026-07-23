# Module: Branch

**Phase:** 2, Vertical Slice 1
**Status:** Implemented and verified
**Namespace:** `AutoWashManager\Domain\Branch`, with persistence in `AutoWashManager\Infrastructure\Persistence\Branch`
**Governed by:** [ARCHITECTURE.md](../../ARCHITECTURE.md) — ADR-008, ADR-010, ADR-014, ADR-017, ADR-018

This is the **reference vertical slice**. Customer, Vehicle and every later domain
follow the shape established here: a pure domain aggregate, a repository interface
in the domain, a `wpdb` implementation in infrastructure, a mapper and (where
needed) a serializer at the JSON/SQL boundary, a migration, and unit plus
integration tests. Read this before starting the next domain.

---

## 1. Architecture overview

### Responsibility

A **Branch is a physical car wash location**. It owns three things nothing else
may own: its **schedule** (when it is open), its **timezone** (the frame that
schedule is read in), and its **currency** (the meaning of every amount recorded
against it). Every customer, vehicle and booking in the system belongs to exactly
one branch (ADR-008).

### What a Branch is not

- **Not a tenant.** Multi-tenancy, if it ever comes, is a permission layer above.
- **Not a franchise.** Franchise reporting groups branches; it is not a branch.
- **Not a WordPress site.** A second location must never require a second install.

### Aggregate boundary

`Branch` is the **aggregate root**. `WeeklySchedule`, `Timezone`, `Currency`,
`Slug` and the contact/address value objects are owned by it and mutated only
through it. Nothing outside reaches in to change a branch's hours; it asks the
branch, so every invariant is enforced in one place.

```
Branch  (aggregate root, entity, mutable)
├── Slug                 stable identifier, never changes on rename
├── BranchStatus         Active | Inactive   (never Deleted)
├── Timezone             IANA identifier, never a fixed offset
├── Currency             ISO 4217 + minor-unit exponent
├── WeeklySchedule       owns split shifts and overnight periods
│   └── OperatingHours[] per DayOfWeek
│       └── TimeOfDay    minutes since midnight, 0–1440
├── PhoneNumber?         E.164
├── EmailAddress?
└── address lines, city, country
```

### Layers and files

| Layer | File | Role |
|---|---|---|
| Domain | `Branch` | Aggregate root; behaviour + invariants + event recording |
| Domain | `BranchStatus` | Active/Inactive enum; `acceptsBookings()` |
| Domain | `BranchId` | Typed identifier (from Phase 2 Step 1) |
| Domain | `Slug` | Stable URL-safe identifier |
| Domain | `WeeklySchedule` | Recurring weekly opening pattern |
| Domain | `OperatingHours` | One continuous open period |
| Domain | `TimeOfDay` | Wall-clock time as minutes since midnight |
| Domain | `DayOfWeek` | ISO-8601 weekday enum |
| Domain | `Timezone` | Validated IANA identifier (shared VO) |
| Domain | `CurrencyChangeGuardInterface` | Decides if currency may still change |
| Domain | `NoFinancialRecordsGuard` | Phase-2 guard: always permits |
| Domain | `BranchRepositoryInterface` | Persistence contract — no `delete()` |
| Domain | `Event\Branch{Created,Updated,Activated,Deactivated}` | Domain events |
| Domain | `Exception\Branch{NotFound,Persistence}Exception` | Typed failures |
| Domain (shared) | `Pagination`, `PaginatedResult` | Bounded result sets |
| Infrastructure | `WpdbBranchRepository` | The `wpdb` implementation |
| Infrastructure | `BranchMapper` | Row ⇄ entity translation |
| Infrastructure | `WeeklyScheduleSerializer` | Schedule ⇄ JSON, the only JSON-aware class |
| Database | `AbstractRepository` | Shared query/hydration/pagination/scoping |
| Database | `Migration\Version\CreateBranchTable` | Migration 1.1.0 |
| Database | `Seed\DefaultBranchSeeder` | Creates the default branch on activation |
| Core | `Lifecycle\InstallationSeederInterface` | Seeder contract (inversion) |

### Key decisions specific to this slice

**No delete, ever.** `BranchRepositoryInterface` has no `delete()` method, and
`BranchStatus` has no `Deleted` case. A branch accrues bookings and payments;
removing it would orphan or destroy revenue history. `deactivate()` expresses
everything a user means by "remove this location" while the record survives. The
capability is *absent*, not guarded — a method that does not exist cannot be
called by mistake (ADR-018).

**The default branch cannot be deactivated.** With no active branch, an install
can take no bookings and a single-location operator has no obvious route back
(the branch UI is hidden until a second branch exists). `Branch::deactivate()`
throws for the default.

**Currency becomes immutable once money moves.** Stored amounts are bare minor-
unit integers, so changing SAR→USD on a branch with history would silently
reinterpret every total. `changeCurrency()` requires a `CurrencyChangeGuard`,
which the entity cannot satisfy with an absent-minded `true` — see §4.

---

## 2. Sequence diagrams

### Creating and persisting a branch (post-commit events)

```mermaid
sequenceDiagram
    participant App as Application
    participant B as Branch (entity)
    participant Repo as WpdbBranchRepository
    participant Map as BranchMapper
    participant Ser as WeeklyScheduleSerializer
    participant DB as Database
    participant Disp as EventDispatcher

    App->>B: Branch::create(slug, name, tz, currency)
    Note over B: status=Active, schedule=closed<br/>records BranchCreated(id=0)
    App->>Repo: save(branch)
    Repo->>Repo: assertSlugAvailable(slug)
    Repo->>Map: toRow(branch)
    Map->>Ser: serialize(schedule)
    Ser-->>Map: JSON string
    Map-->>Repo: column values
    Repo->>DB: INSERT
    DB-->>Repo: new id
    Repo->>B: assignId(id)
    Note over B: backfills BranchCreated with real id
    Repo->>B: releaseEvents()
    B-->>Repo: [BranchCreated]
    Repo->>Disp: dispatch(BranchCreated)
    Note over Repo,Disp: dispatch happens only AFTER the write —<br/>a rolled-back branch emits nothing (ADR-010)
```

### Answering "is the branch open now?"

```mermaid
sequenceDiagram
    participant Caller
    participant B as Branch
    participant Sch as WeeklySchedule
    participant TZ as Timezone

    Caller->>B: isOpenAt(utcInstant)
    alt branch not active
        B-->>Caller: false
    else active
        B->>Sch: isOpenAt(utcInstant, timezone)
        Sch->>TZ: toDateTimeZone()
        Sch->>Sch: convert UTC → local day + time
        Sch->>Sch: check today's periods
        Sch->>Sch: check yesterday's overnight spill-over
        Sch-->>B: true / false
        B-->>Caller: result
    end
```

---

## 3. Entity relationship explanation

Migration 1.1.0 creates one table. The value objects become columns; the schedule
becomes one JSON column.

```mermaid
erDiagram
    BRANCH {
        bigint id PK
        varchar slug UK "UNIQUE — stable, never changes on rename"
        varchar name
        varchar status "active | inactive"
        varchar timezone "IANA identifier"
        char currency "ISO 4217"
        longtext operating_hours "JSON — WeeklySchedule"
        varchar phone "E.164, nullable"
        varchar email "nullable"
        varchar address_line_1 "nullable"
        varchar address_line_2 "nullable"
        varchar city "nullable"
        char country_code "nullable"
        tinyint is_default "exactly one row is 1"
        datetime created_at "UTC"
        datetime updated_at "UTC"
    }
```

**Indexes**

| Index | Columns | Serves |
|---|---|---|
| `PRIMARY` | `id` | Lookup by identifier |
| `idx_slug` **UNIQUE** | `slug` | Slug lookup; enforces uniqueness at the engine level |
| `idx_status_name` | `status, name` | The active-branch list, ordered by name |
| `idx_is_default` | `is_default` | Resolving the default branch |

**Why `operating_hours` is JSON, not columns (ADR-019).** The schedule is never
queried across rows — we never ask "which branches open before 08:00", only "is
*this* branch open at *this* time", always after loading the branch. A value
never used in a `WHERE` clause gains nothing from being a column, and fixed
columns (`mon_open`, `mon_close`, …) cannot express split shifts without a schema
change. The JSON is versioned so the format can evolve without a migration.

**Why one table.** Operating hours would be the only candidate for a child table,
and the reasoning above rules it out. Everything else is single-valued on the
branch.

**The `is_default` invariant** (exactly one row = 1) is enforced by the seeder and
the application, not by a database constraint — MySQL has no partial unique index.
This is documented as a known limitation, not an oversight.

---

## 4. Data flow

### Write

```
Application (create / rename / changeSchedule / deactivate …)
    │  value objects only — never raw arrays or scalars
    ▼
Branch aggregate
    │  validates invariant, mutates, RECORDS an event (does not dispatch)
    ▼
WpdbBranchRepository::save()
    │  insert or update (decided by whether the entity has an id)
    ▼
BranchMapper::toRow()  ──▶  WeeklyScheduleSerializer::serialize()  ──▶ JSON
    │  column values + wpdb format specifiers
    ▼
AbstractRepository  ──▶  $wpdb->insert / update   (prepared)
    ▼
Database
    │  on success:
    ▼
Branch::releaseEvents()  ──▶  EventDispatcher   (AFTER the write — ADR-010)
```

### Read

```
Database row (every column a string, as wpdb returns)
    ▼
AbstractRepository::hydrate()  ──▶  BranchMapper::toEntity()
    │                                    │
    │              WeeklyScheduleSerializer::deserialize(JSON) ──▶ WeeklySchedule
    ▼
Branch::reconstitute()   (records NO events — rebuilding is not a business act)
    ▼
Application  receives a fully-typed aggregate
```

### The JSON boundary, stated precisely

The **domain never sees JSON**. `WeeklySchedule` is a pure value object with no
knowledge of storage. `WeeklyScheduleSerializer` is the single class that knows
the schedule is persisted as JSON, and it reads the schedule only through its
public accessors. This is the rule from the brief realised in code: serialization
lives in Infrastructure, the domain works in value objects.

### The currency-change guard flow

`changeCurrency(Currency, CurrencyChangeGuardInterface)` takes the guard as a
collaborator rather than a boolean. The entity states its requirement — "prove
this is safe" — and cannot be satisfied by a caller passing `false` for
convenience. Phase 2 binds `NoFinancialRecordsGuard` (always true, because no
financial tables exist yet); when bookings land, a booking-aware implementation
replaces it in one container binding and every call site is protected unchanged.

---

## 5. Testing strategy

**251 tests, 408 assertions, `composer qa` exit 0.** Split into two suites with
different guarantees.

### Unit suite — WordPress not loaded

Everything in the domain and the JSON/mapping boundary is unit-tested with no
database. If any of it needed WordPress, that would prove a layer leak.

| Area | Representative cases |
|---|---|
| `TimeOfDay` | HH:MM parsing, the 24:00 boundary, comparisons, invalid input |
| `Timezone` | IANA acceptance; **fixed offsets rejected with a clear reason** |
| `WeeklySchedule` | split shift closed during the break; **overnight period covers after midnight**; overlap rejected; **UTC→local conversion**; local-day boundary |
| `OperatingHours` | zero-length rejected; all-day; midnight crossing |
| `Branch` | new branch active + closed; **default cannot be deactivated**; activation/deactivation idempotent; **rename does not change slug**; multi-field change coalesces to one event; **UTC timestamps**; currency guard blocks and permits |
| `WeeklyScheduleSerializer` | **round-trip fidelity**; versioned output; null/empty/malformed → closed; unknown future version → closed; one bad period dropped |
| `BranchMapper` | hydrate from all-string row; UTC read; round trip; format/column count match; malformed stored phone tolerated |

### Integration suite — real SQL engine

Runs the **real** repository, mapper and serializer against a real SQLite
database through a `wpdb`-compatible adapter (`FakeWpdb`). This is not mocking:
real SQL executes, with real prepared statements and real transactions.

| Test group | Proves |
|---|---|
| `WpdbBranchRepositoryIntegrationTest` | insert assigns id; read-back fidelity; **schedule survives the storage round trip**; **UTC timestamps round-trip**; update does not insert; deactivation persists; **events dispatched after the write with the generated id**; slug uniqueness; pagination + totals; active filtering |
| `BranchScopingIntegrationTest` | **`AbstractRepository` branch scoping actually filters** — the reusable behaviour every future repository inherits — and the unscoped escape hatch crosses branches |
| `DefaultBranchSeederIntegrationTest` | **default branch created**; name from site; id recorded in config; **idempotent** (seeding twice = one branch); fixed-offset site timezone falls back to UTC |

### The gap, stated honestly (technical debt)

The integration suite runs against **SQLite, not MySQL**, because no MySQL server
is available in the current environment. It fully verifies repository *logic*, SQL
*portability* (the queries stay in the MySQL/SQLite common subset by design), and
the collaboration between repository, mapper and serializer. It does **not** verify
MySQL-specific behaviour: `utf8mb4` collation, exact index selection, `dbDelta`
schema creation, or MySQL `DATETIME` edge cases. Closing that gap requires a MySQL
service in CI and is tracked in [§6](#6-future-extension-points) and the
[Technical debt](#technical-debt) section.

### No skipped tests

There are no skipped or incomplete tests, per the brief. The SQLite limitation is
handled by making the tests genuinely run, not by skipping them.

---

## 6. Future extension points

### Designed for, no change required

| Future need | Seam already in place |
|---|---|
| Split shifts | `WeeklySchedule` holds multiple `OperatingHours` per day today |
| Overnight / 24-hour operation | `OperatingHours::crossesMidnight()`, all-day period |
| Schedule format evolution | Versioned JSON — a new shape is recognised on read |
| Multi-branch UI | Schema and scoping complete; only presentation is deferred (ADR-008) |
| Per-branch currency, multi-currency franchise | `Currency` on the branch; guard makes it safe |
| Booking-aware currency lock | Swap `NoFinancialRecordsGuard` for a real implementation — one binding |
| Branch contact via WhatsApp | `PhoneNumber` stored E.164, ready for `wa.me` |
| Audit trail, webhooks, "configure your hours" nudge | Listen to the four branch events |
| New repositories (Customer, Vehicle, Booking) | Extend `AbstractRepository`; scoping, pagination, hydration inherited |

### Deliberately open

- **`BranchStatus`** can gain states (e.g. `Suspended`) — `acceptsBookings()`
  centralises the rule so callers need not change.
- **Capacity / bays / staff** attach to the branch in later slices without
  touching this one.
- **`AbstractRepository`** intentionally exposes only the primitives every
  repository needs. New shared behaviour is added when a *second* repository
  proves it is shared, never speculatively.

### Deliberately closed

- **No `delete()`** on the repository, now or later. Removal is deactivation.
- **The domain will never see JSON.** Any new stored structure gets its own
  serializer in Infrastructure.
- **Currency will never change silently.** The guard is mandatory.
- **Timezones will never be fixed offsets.** IANA only.

### Technical debt

1. **MySQL integration coverage.** Integration tests run on SQLite; MySQL-specific
   behaviour is unverified until a MySQL service is added to CI. **Priority:
   before release.** Impact: low likelihood, high blast radius (schema/charset).
2. **`is_default` uniqueness** is enforced in code, not by a constraint (MySQL has
   no partial unique index). A future guard could add an application-level
   transaction check when branch management UI ships.
3. **`dbDelta` execution** is not exercised by tests; the migration's MySQL DDL is
   verified structurally only. Rolls up into item 1.

---

## Next

Vertical slice 2 — **Customer**, following this exact structure. Customer carries
`branch_id` and is the first repository to use `AbstractRepository`'s branch
scoping in production, which is why that behaviour was proven here first.
