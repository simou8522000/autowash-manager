# Module: Value Objects

**Phase:** 2, Step 1
**Status:** Implemented and verified
**Namespace:** `AutoWash\Manager\Domain\Shared`, plus per-domain identifiers
**Governed by:** [ARCHITECTURE.md](../../ARCHITECTURE.md) §2.3, §10.5, §18

---

## 1. Architecture explanation

### Responsibility

This module supplies the vocabulary the rest of the domain is written in. It owns
no behaviour of its own beyond making invalid values unrepresentable.

Its single purpose: **move whole classes of bug from runtime to construction
time.** A `PhoneNumber` cannot hold an unvalidated string. A `Money` cannot be a
float. A `CustomerId` cannot be passed where a `VehicleId` belongs. Each of those
is a defect that would otherwise be found by a customer.

### What it is not

- **Not entities.** These have no identity and no lifecycle. Two `Money` objects
  of 25.50 USD are interchangeable; two `Customer` entities never are.
- **Not persistence-aware.** Nothing here knows a database exists.
- **Not presentation.** `Money::toDecimalString()` produces `"25.50"`, never
  `"$25.50"` or `"25,50 €"`. Currency symbols, separators and placement depend on
  the viewer's locale, and Domain has no business knowing about locales.

### Layer position

Entirely within `Domain`, the innermost layer. Enforced by
`bin/check-layers.php`: these files may not import from Application,
Infrastructure, Database or Presentation, and may not reference `wpdb`,
`add_action`, `get_option` or superglobals. **They run with WordPress
unloaded** — which is why the entire unit suite executes in 37ms with no
bootstrap.

### Inventory

| Class | Namespace | Purpose |
|---|---|---|
| `Money` | `Domain\Shared` | Integer minor units + currency, arithmetic, allocation |
| `Currency` | `Domain\Shared` | ISO 4217 code + minor-unit exponent |
| `PhoneNumber` | `Domain\Shared` | E.164 normalisation |
| `EmailAddress` | `Domain\Shared` | Validated, domain-normalised address |
| `DateRange` | `Domain\Shared` | Half-open time interval |
| `AbstractId` | `Domain\Shared` | Base for typed identifiers |
| `BranchId` | `Domain\Branch` | Branch identifier |
| `CustomerId` | `Domain\Customer` | Customer identifier |
| `VehicleId` | `Domain\Vehicle` | Vehicle identifier |
| `PlateNumber` | `Domain\Vehicle` | Registration plate, display + comparable forms |
| `InvalidValueException` | `Domain\Shared\Exception` | Single failure type |

### Design decisions specific to this module

**Private constructors, named static factories.** `Money::fromMinorUnits()` and
`Money::fromDecimalString()` are unambiguous where a two-argument constructor
would not be — `new Money(2550, $usd)` gives no clue whether 2550 is cents or
dollars. That ambiguity is exactly how a price ends up wrong by 100×.

**`readonly` throughout.** Every operation returns a new instance. A value that
can be mutated after validation is a value that can become invalid.

**`Currency` is a class, not an enum.** Enums cannot be extended. A commercial
product must support a currency we did not anticipate without a change to a
sealed type.

**The currency exponent is data, not an assumption.** "Two decimal places" is
wrong for JPY (0) and KWD (3). Encoding the exponent alongside the code makes
that error structurally impossible rather than merely unlikely.

**Domain exceptions are untranslated.** Messages are developer-facing English.
Domain cannot call `__()` — WordPress is not loaded. User-facing wording is
produced where the failure is caught, at the presentation boundary.

---

## 2. Sequence diagram

Value objects are constructed, not orchestrated, so most have no meaningful
sequence. Two are worth drawing.

### Customer lookup by phone — why normalisation is load-bearing

```mermaid
sequenceDiagram
    participant Staff as Front desk
    participant UI as Presentation
    participant App as Application
    participant VO as PhoneNumber
    participant Repo as CustomerRepository

    Staff->>UI: types "050 123 4567"
    UI->>App: findByPhone(raw, defaultCode)
    App->>VO: fromInput("050 123 4567", "966")
    Note over VO: strip punctuation<br/>trunk 0 → country code<br/>validate 8–15 digits
    VO-->>App: +966501234567
    App->>Repo: findByPhone(PhoneNumber)
    Repo-->>App: existing Customer
    App-->>UI: Customer + vehicles + history
    Note over Staff,Repo: Without normalisation the lookup misses,<br/>a duplicate customer is created,<br/>and the service history splits in two.
```

### Money allocation — splitting a total without losing a unit

```mermaid
sequenceDiagram
    participant App as Application
    participant Total as Money 10.00
    participant Parts as Allocated shares

    App->>Total: allocate([1, 1, 1])
    Note over Total: 1000 minor units ÷ 3<br/>truncate → 333 each = 999<br/>remainder = 1
    Total->>Parts: distribute remainder to earliest share
    Parts-->>App: [3.34, 3.33, 3.33]
    Note over App,Parts: Sum is exactly 10.00.<br/>Deterministic, so the books balance.
```

---

## 3. Entity relationship explanation

Value objects have **no identity and no table of their own**. They are stored as
columns on the entities that own them. This diagram shows how they will land in
the Phase 2 schema.

```mermaid
erDiagram
    BRANCH ||--o{ CUSTOMER : "scopes"
    CUSTOMER ||--o{ VEHICLE : "owns"

    BRANCH {
        bigint id PK "BranchId"
        varchar currency_code "Currency"
        varchar phone "PhoneNumber e164"
    }
    CUSTOMER {
        bigint id PK "CustomerId"
        bigint branch_id FK "BranchId"
        varchar phone_e164 "PhoneNumber - indexed"
        varchar email "EmailAddress nullable"
    }
    VEHICLE {
        bigint id PK "VehicleId"
        bigint customer_id FK "CustomerId"
        bigint branch_id FK "BranchId"
        varchar plate_display "PlateNumber display"
        varchar plate_comparable "PlateNumber comparable - indexed"
    }
```

### Storage rules established here

| Value object | Columns | Rationale |
|---|---|---|
| `Money` | `*_amount BIGINT` + `currency CHAR(3)` | Two columns. A Money without its currency is a number, not an amount. |
| `PhoneNumber` | one `VARCHAR(20)`, E.164 | Canonical form only. Storing raw input as well would invite lookups against the wrong column. |
| `EmailAddress` | `VARCHAR(254)` nullable | 254 is the RFC 5321 maximum. Nullable — walk-ins often give only a phone. |
| `PlateNumber` | **two columns**: display + comparable | The comparable column is indexed and matched on; the display column is shown. |
| `AbstractId` | `BIGINT UNSIGNED` | Maps to AUTO_INCREMENT. Unsaved entities hold `null`, never `0`. |
| `DateRange` | two `DATETIME` columns, UTC | Stored as start + end rather than start + duration, so range queries are indexable. |

**Cardinality note.** `CUSTOMER` and `VEHICLE` both carry `branch_id` even though
it is reachable through the parent. This is deliberate denormalisation for
ADR-008: the composite indexes that make branch-scoped queries fast require the
column on the row itself.

---

## 4. Data flow explanation

```
Untrusted input (form, REST, import, WhatsApp webhook)
        │
        ▼
[Presentation]  sanitize_text_field() — strip hostile encoding only
        │       Does NOT validate meaning.
        ▼
[Application]   PhoneNumber::fromInput($raw, $branchDefaultCode)
        │       Throws InvalidValueException on malformed input.
        ▼
[Domain]        Value object exists ⇒ value is valid. Nothing downstream
        │       re-checks, because nothing downstream can hold an invalid one.
        ▼
[Infrastructure] Repository maps VO → column(s) via $wpdb->prepare()
        │
        ▼
        Database
```

Reading reverses it: `wpdb` returns strings, the repository rebuilds value
objects (`CustomerId::fromScalar('42')` handles the string-typed column), and the
entity is returned fully typed.

### The two-stage validation rule

Sanitisation and validation are **different jobs at different layers**:

- **Presentation sanitises** — removes hostile encoding. Concerned with safety.
- **Domain validates** — decides whether the value is meaningful. Concerned with
  correctness.

A phone number that is safe to store may still be nonsense. Only the domain
knows the difference, which is why `PhoneNumber::fromInput()` and not
`sanitize_text_field()` is the gate.

### Where exceptions surface

`InvalidValueException` propagates to the Application layer, which converts it
into a translated, user-facing message at the boundary. It is never rendered
raw — Domain messages name types and constraints, not things a customer should
read.

---

## 5. Testing strategy

**146 tests, 210 assertions, executing in 37ms with WordPress unloaded.**

### Unit tested (all of it)

Value objects are pure functions of their input, so the unit suite covers them
completely. There is no untested branch and no reason for one.

### Deliberately not integration tested

Nothing here touches the database, the network or WordPress. An integration test
would exercise the test harness rather than the code. Integration coverage
arrives with the repositories (Step 6), where real-MySQL behaviour — index usage,
charset handling, transaction semantics — genuinely cannot be verified with a
double.

### Edge cases covered, and why each earns its place

| Case | Why it matters |
|---|---|
| `0.10 + 0.20 === 0.30` | The defining reason `Money` exists. |
| 100 × `0.10` sums to exactly `10.00` | Accumulated float error is invisible until a report disagrees with the till. |
| JPY exponent 0, KWD exponent 3 | A wrong exponent charges 100× or 1000× the correct amount. |
| `25.505` in USD **throws** | Silently rounding a price is only noticed in an invoice dispute. |
| Cross-currency arithmetic throws | Adding USD to JPY yields a meaningless number. |
| `equals()` across currencies returns false rather than throwing | A predicate must answer, not explode. |
| `allocate([1,1,1])` on 10.00 → 3.34/3.33/3.33 | The remainder must land deterministically or the books do not balance. |
| Allocation of a **negative** amount | Refunds split across line items must also lose nothing. |
| 10 phone spellings → one E.164 | A missed match creates a duplicate customer and splits service history. |
| Same national number, different country codes | Must stay distinct. |
| E.164 boundaries: 8 and 15 digits | Off-by-one here rejects legitimate numbers at the counter. |
| Plate `ABC 1234` = `abc-1234` | The same car typed differently must be one vehicle. |
| Arabic-numeral plate accepted | Rejecting a valid plate blocks a real booking. |
| Plate with `<script>` rejected | Defence in depth. |
| **Adjacent ranges do not overlap** | 09:00–10:00 and 10:00–11:00 must both be bookable. Half-open semantics. |
| Non-UTC input converted, not compared | A DST shift would otherwise move every future appointment. |
| `CustomerId(7) !== VehicleId(7)` | The entire justification for typed identifiers. |
| ID `0` rejected | Unsaved entities hold `null`; `0` compares equal to a real key under loose comparison. |

### Test design

Data providers are used wherever a rule has many inputs, so a new case is one
line rather than one method. Provider keys are descriptive (`'national with
zero'`), so a failure names the scenario rather than an index.

---

## 6. Future extension points

### Designed for, no change required

| Future need | How it is already accommodated |
|---|---|
| Multi-currency branches | `Money` carries `Currency`; mismatched arithmetic already throws |
| Any world currency | `Currency::fromCode()` accepts any ISO code; unlisted codes default to exponent 2 |
| WhatsApp Cloud API | `PhoneNumber::digits()` returns exactly the `wa.me` form |
| Click-to-chat links | Same |
| Booking overlap detection | `DateRange::overlaps()` with correct half-open semantics |
| Availability grids | `DateRange::fromDuration()` |
| Loyalty point arithmetic | `Money::allocate()` distributes without loss |
| Tax and discount splitting | Same |
| New entity types | Extend `AbstractId`; three lines |

### Deliberately open

- **`Currency` exponent table** — additive. A new entry is data, not logic.
- **`PhoneNumber` validation depth** — if per-country validation is ever needed,
  `fromInput()` is the single seam. Swapping in libphonenumber would touch one
  method (see ADR-013 for why it was declined).
- **`PlateNumber` per-country formats** — if a market ever demands strict format
  validation, it becomes a strategy passed to `fromString()`.

### Deliberately closed

- **`Money` will never accept a float.** Not a limitation — the entire point.
  Any request to "just accept a float for convenience" reintroduces the bug class
  this module exists to eliminate.
- **`Money` will never format for display.** Locale-aware formatting belongs in
  Presentation. Putting it here would give Domain knowledge of locales.
- **Value objects will never be mutable.** A value that can change after
  validation can become invalid.

### Known limitation, recorded honestly

`PhoneNumber` validates **structure, not assignment**. A well-formed number in an
unallocated range is accepted here and fails at delivery, where the notification
channel reports it (ARCHITECTURE.md §13.4). This was a deliberate trade under
ADR-013 and is documented in the class itself so nobody rediscovers it as a
surprise.

---

## Next

**Step 2 — Branch Domain**: `Branch` entity, `OperatingHours`, `DayOfWeek`,
`BranchRepositoryInterface`, and the default-branch seed deferred from Phase 1.
