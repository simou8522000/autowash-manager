# Module: Customer

**Phase:** 2, Vertical Slice 2
**Status:** Implemented and verified
**Namespace:** `AutoWashManager\Domain\Customer`, persistence in `AutoWashManager\Infrastructure\Persistence\Customer`
**Governed by:** [ARCHITECTURE.md](../../ARCHITECTURE.md) — ADR-008, ADR-010, ADR-017, ADR-018
**Introduces no new ADR** — it applies the patterns Branch established.

Customer is the **reference branch-scoped repository**. It is the first production
consumer of `AbstractRepository`'s branch scoping, so its repository and its
integration tests are the template every later scoped domain (Vehicle, Booking)
copies.

---

## 1. Architecture overview

### Responsibility

A **Customer is a real client** — the person or business the front desk serves. It
owns identity (name and contacts), a lifecycle (active/inactive), and preferences
(marketing consent, language). It belongs to exactly one branch and is the parent
of vehicles.

### What it is not

- **Not the owner of its vehicles.** Vehicle is a separate aggregate root that
  references `CustomerId` (approved). A booking references a *vehicle* directly,
  so nesting vehicles inside Customer would force the whole graph to load for a
  single-vehicle operation.
- **Not a WordPress user.** A customer may never have a WP account; most walk-ins
  won't. `CustomerId` is distinct from any WP user id.
- **Not deletable.** Removal is deactivation (ADR-018).

### Layers and files

| Layer | File | Role |
|---|---|---|
| Domain | `Customer` | Aggregate root; behaviour, invariants, event recording |
| Domain | `CustomerId` | Typed identifier (from Phase 2 Step 1) |
| Domain | `CustomerStatus` | Active/Inactive enum |
| Domain | `CustomerType` | Individual/Business enum |
| Domain | `Name\CustomerName` | Polymorphic name contract |
| Domain | `Name\PersonName` | Individual: first + optional last |
| Domain | `Name\BusinessName` | Business: company name |
| Domain | `CustomerRepositoryInterface` | Persistence contract — no `delete()`, scoping made explicit |
| Domain | `Event\Customer{Created,Updated,Activated,Deactivated}` | Domain events, PII-free payloads |
| Domain | `Exception\Customer{NotFound,Persistence}Exception` | Typed failures |
| Infrastructure | `WpdbCustomerRepository` | The reference scoped repository |
| Infrastructure | `CustomerMapper` | Row ⇄ entity, incl. polymorphic name reassembly |
| Database | `Migration\Version\CreateCustomerTable` | Migration 1.2.0 |

### Reused, not rebuilt

Per the "extract, don't duplicate" instruction: `PhoneNumber`, `EmailAddress`,
`AbstractId`, `Pagination`/`PaginatedResult`, `AbstractRepository`,
`AbstractDomainEvent`, the event dispatcher, and the migration/provider patterns
are all reused unchanged. The only genuinely repeated shape is aggregate
lifecycle (`activate`/`deactivate`/status/timestamps/event coalescing), shared
with Branch. Per the approved **rule of three**, an `AbstractAggregate` is *not*
extracted yet — that decision waits until Vehicle shows whether the shape is
truly common.

---

## 2. Domain model

```mermaid
classDiagram
    class Customer {
        <<aggregate root>>
        -CustomerId? id
        -BranchId branchId
        -CustomerName name
        -PhoneNumber phone
        -EmailAddress? email
        -CustomerStatus status
        -bool marketingConsent
        +create() Customer
        +changePhone() void
        +deactivate() void
        +releaseEvents() list
    }
    class CustomerName {
        <<interface>>
        +displayName() string
        +type() CustomerType
    }
    class PersonName {
        +firstName
        +lastName
    }
    class BusinessName {
        +companyName
    }
    Customer --> CustomerName : has
    CustomerName <|.. PersonName
    CustomerName <|.. BusinessName
    Customer --> "1" BranchId : belongs to
    Customer ..> "0..*" Vehicle : owns (separate aggregate)
```

### Two identities, deliberately separated

| Identity | Type | Role | Why |
|---|---|---|---|
| **Phone number** | business key | How the counter finds a returning customer | It's what people give ("it's under 0501234567") |
| **CustomerId** | surrogate key | The stable technical PK | Phones change (new SIM); a natural PK would cascade through every vehicle and booking |

**Uniqueness:** `UNIQUE(branch_id, phone)`. Unique *within* a branch, not globally
— the same person legitimately being a customer at two branches of a chain is
fine, and each branch's records are its own (ADR-008).

### The polymorphic name

A company is not a person with a blank last name. `CustomerName` has two real
implementations chosen by `CustomerType`; each reports its own type, so an
individual can never hold a company name. This is what keeps the model honest when
invoicing, VAT and legal-entity fields arrive — a business grows those without
disturbing the person model. `displayName()` is the single rendering every
consumer relies on, and the persistence layer denormalises it into an indexed
column.

### Entity relationship

```mermaid
erDiagram
    BRANCH ||--o{ CUSTOMER : "scopes"
    CUSTOMER ||--o{ VEHICLE : "owns (next slice)"

    CUSTOMER {
        bigint id PK
        bigint branch_id FK "immutable; part of identity"
        varchar type "individual | business"
        varchar display_name "denormalised, indexed"
        varchar first_name "individual"
        varchar last_name "individual, nullable"
        varchar company_name "business"
        varchar phone "E.164"
        varchar email "nullable"
        varchar status "active | inactive"
        text notes "nullable"
        tinyint marketing_consent "legal fact, day-one column"
        varchar preferred_language "nullable, day-one column"
        datetime created_at "UTC"
        datetime updated_at "UTC"
    }
```

**Indexes:** `UNIQUE(branch_id, phone)` (identity), `(branch_id, status)` (the
roster), `(branch_id, display_name)` (list/search sort), `(email)`.

**Deliberately absent:** vehicle data (separate aggregate) and tags (will be a
proper many-to-many table when they arrive, never JSON or a column).

---

## 3. Sequence diagram

### Registering a customer at the counter

```mermaid
sequenceDiagram
    participant Staff as Front desk
    participant App as Application
    participant Repo as WpdbCustomerRepository
    participant DB as Database
    participant Disp as EventDispatcher

    Staff->>App: register("Layla", "0501234567", branch A)
    App->>App: PhoneNumber::fromInput → +966501234567
    App->>App: PersonName::of("Layla")
    App->>Repo: save(Customer)
    Repo->>Repo: phoneExists(branch A, +966501234567)?  (scoped)
    alt already on file at this branch
        Repo-->>App: CustomerPersistenceException(duplicatePhone)
        App-->>Staff: "This number is already registered"
    else new
        Repo->>DB: INSERT
        DB-->>Repo: new id
        Repo->>Repo: assignId(id) → backfills CustomerCreated
        Repo->>Disp: dispatch(CustomerCreated) — AFTER commit (ADR-010)
        Repo-->>App: saved
    end
```

---

## 4. Data flow

### Branch scoping — the pattern later repositories copy

`WpdbCustomerRepository` inherits `AbstractRepository`'s default `branch_id`
column (unlike Branch, which set it to null). Every method makes its scoping
choice **visibly**:

| Method | Scoping | Why |
|---|---|---|
| `find(id)`, `get(id)` | **unscoped** (`unscopedWhere`) | Surrogate id is globally unique; a PK lookup can't leak a list. Authorising the branch is an application concern, checked against the loaded entity. |
| `findByPhone(branch, …)` | **scoped** (`scopedWhere`) | Phone is unique only per branch, so branch is required to resolve it. |
| `findAll`, `findActive`, `search`, `count*` | **scoped** | Collection queries — the leak-prone ones. Without scoping, branch A sees branch B's clients. |
| `phoneExists(branch, …)` | **scoped** | Uniqueness is per branch. |

The rule this establishes: **surrogate-key reads are unscoped; every collection or
business-key query is scoped.** Vehicle and Booking follow it.

### Write / read

```
Application (value objects only — PhoneNumber, PersonName, EmailAddress …)
    ▼
Customer aggregate  — validates, mutates, RECORDS an event
    ▼
WpdbCustomerRepository::save()  — phone-uniqueness check (scoped), insert/update
    ▼
CustomerMapper::toRow()  — instanceof split reassembles name columns
    ▼
AbstractRepository → $wpdb->insert/update (prepared)
    ▼
Database  ── on success ──▶  releaseEvents() → dispatch (post-commit)

Read: row (all strings) → CustomerMapper::toEntity() → reconstitute() → entity
      (the type column picks PersonName vs BusinessName)
```

### PII in events

Customer events carry **identifiers, never personal data** (§14.8). `CustomerCreated`
is `{customer_id, branch_id, type}`; `CustomerUpdated` carries changed *field
names*, not values. A listener needing the phone loads the customer by id. This
keeps PII out of the public `awm_*` action payloads and the event log.

---

## 5. Testing strategy

**303 tests, 524 assertions, `composer qa` exit 0.** Two suites.

### Unit — WordPress unloaded

| Area | Cases |
|---|---|
| `PersonName` / `BusinessName` | join first+last, mononym, empty rejected, **person ≠ business even with equal display names** |
| `Customer` | active on creation; **CustomerCreated carries no PII**; id backfill; **branch immutable** (no `changeBranch`); activate/deactivate idempotent; name-type transition reports both fields; **multi-field change coalesces to one event**; no-op changes record nothing; UTC timestamps; consent recorded |
| `CustomerMapper` | all-string hydration; **individual → PersonName, business → BusinessName**; round trip both types; denormalised display_name; format/column count match; UTC read; unknown status → inactive |

### Integration — real SQL engine (the reference)

| Case | Proves |
|---|---|
| insert/round-trip (individual + business) | persistence and hydration, both name types |
| UTC timestamps round-trip | §10.5 holds through the database |
| **different formatting of one number is a duplicate** | phone normalisation + the unique constraint |
| findByPhone normalises the lookup | a differently-typed search finds the same row |
| phoneExists ignores the updated customer | update doesn't collide with itself |
| **same phone at two branches = two customers** | branch scoping isolates identity |
| findAll / findByPhone / search / findActive scoped | **branch A never sees branch B** — the headline |
| events dispatched post-commit with generated id | ADR-010 end to end |

The integration suite reuses the shared `IntegrationTestCase` harness (SQLite-
backed `FakeWpdb`), extended here with `createCustomersTable()`. That harness is
the reusable artifact; Vehicle's tests will extend it the same way.

### The honest gap

Same as Branch: integration runs on **SQLite, not MySQL** (none available). It
verifies repository logic, SQL portability and scoping; MySQL-specific behaviour
needs a MySQL CI service. Tracked below.

### No skipped or ignored tests.

---

## 6. Future extension points

### Designed for, no change required

| Future need | Seam in place |
|---|---|
| Vehicles per customer | Vehicle references `CustomerId`; no change here |
| Invoicing / VAT / legal entities | `BusinessName` grows fields without touching `PersonName` |
| Marketing automation | `marketing_consent` column + `CustomerUpdated` event on every change |
| Localised notifications | `preferred_language` column from day one |
| WhatsApp / SMS to customers | `PhoneNumber` stored E.164, ready for `wa.me` |
| Loyalty, memberships | New aggregates referencing `CustomerId` |
| Every future scoped repository | Copy `WpdbCustomerRepository`'s scoping pattern |

### Deliberately deferred

- **Tags** — will be a many-to-many `awm_customer_tags` table (they *are* queried
  across rows: "all VIP customers"). Not built here; not half-built as a column.
- **GDPR anonymisation** — a dedicated future service that erases PII while
  preserving financial records. Not `delete()`.
- **`AbstractAggregate`** — deferred to the rule of three, evaluated after Vehicle.

### Deliberately closed

- No `delete()`, ever. Deactivate only.
- Customer never sees WordPress, wpdb or JSON.
- Branch is immutable on a customer.

### Technical debt

1. **MySQL integration coverage** — integration tests are SQLite-backed. *Priority:
   before release.* (Shared with Branch — one MySQL CI service closes both.)
2. **Phone search matches the stored E.164 form.** A staff member searching the
   local `0502222` form will not match a customer stored as `+966502222222`.
   *Improvement:* when a search term looks like a phone number, normalise it to
   E.164 (or a suffix) before the `LIKE`. Low effort, good UX payoff; deferred to
   keep this slice focused.
3. **`search()` uses `LIKE '%term%'`**, which cannot use an index on large tables.
   Fine at expected customer volumes; if a branch ever holds hundreds of thousands
   of customers, revisit with a fulltext index or a dedicated search column.

---

## Next

Vertical slice 3 — **Vehicle**, referencing `CustomerId`, and the third data point
for the `AbstractAggregate` rule-of-three evaluation.
