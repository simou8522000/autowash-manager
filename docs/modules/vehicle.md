# Module: Vehicle

**Phase:** 2, Vertical Slice 3
**Status:** Implemented and verified
**Namespace:** `AutoWashManager\Domain\Vehicle`, application in `AutoWashManager\Application\Vehicle`, persistence in `AutoWashManager\Infrastructure\Persistence\Vehicle`
**Governed by:** [ARCHITECTURE.md](../../ARCHITECTURE.md) — ADR-008, ADR-010, ADR-014, ADR-017, ADR-018
**Introduces no new ADR** — it applies existing decisions.

Vehicle is the **third aggregate** and the **first to use the Application layer**.
It introduces application services and real transaction boundaries, the pattern
Bookings will follow. It also reaches the **rule-of-three checkpoint** for a
possible `AbstractAggregate` (evaluated separately, after this slice).

---

## 1. Overview

A **Vehicle is a customer's car** — the thing a booking is ultimately *for*. It
belongs to exactly one customer and one branch, is looked up at the counter by
its plate, and is never deleted.

What it is not: not the owner of its bookings (a booking references a vehicle);
not a fleet container; not something that moves between branches.

---

## 2. Architecture

### Aggregate boundary

Vehicle is an **aggregate root** referencing `CustomerId` and `BranchId` by id,
never by object. It carries no child entities in v1.

```
Vehicle  (aggregate root)
├── VehicleId          surrogate identity — the ONLY identity
├── PlateNumber        business lookup key (display + comparable) — reused VO
├── VehicleType        enum: car | suv | truck | van | motorcycle | other
├── VehicleStatus      enum: active | inactive   (never deleted)
├── vin?               nullable string, light normalisation, no VO yet
├── make? model? color?  nullable strings
├── modelYear?         nullable int, validated 1900–2100
└── → CustomerId, → BranchId   (by id)
```

### Layers and files

| Layer | File | Role |
|---|---|---|
| Domain | `Vehicle` | Aggregate root; behaviour, invariants, event recording |
| Domain | `VehicleId`, `PlateNumber` | **Reused** from Phase 2 Step 1 |
| Domain | `VehicleStatus`, `VehicleType` | Enums |
| Domain | `VehicleRepositoryInterface` | Persistence contract — no `delete()` |
| Domain | `Event\Vehicle{Created,Updated,Activated,Deactivated,OwnershipTransferred}` | Five events |
| Domain | `Exception\{VehicleNotFound,VehiclePersistence,DuplicateActivePlate,OwnershipTransfer}Exception` | Typed failures |
| **Application** | `VehicleService` | **First use case service**: orchestration, the plate rule, transaction boundaries |
| **Application** | `Command\RegisterVehicle` | Registration command DTO |
| Infrastructure | `WpdbVehicleRepository` | Branch-scoped `wpdb` repository |
| Infrastructure | `VehicleMapper` | Row ⇄ entity |
| Database | `Migration\Version\CreateVehicleTable` | Migration 1.3.0 |
| Core | `Transaction\TransactionInterface` | **New** contract so Application controls transactions without depending on Database |

### The Application layer (new this slice)

`VehicleService` owns three things the aggregate cannot:

1. **Cross-aggregate orchestration.** Registering needs the owner's branch;
   transferring needs the new owner's branch. The service loads those from the
   `CustomerRepositoryInterface` and hands the aggregate the data — the aggregate
   never reaches across to another root.
2. **The duplicate-active-plate rule.** A cross-entity invariant, so it lives in
   the application layer (approved), enforced with `activePlateExists()` — **not**
   a database UNIQUE constraint.
3. **Transaction boundaries.** Every write runs inside `transactional()`, so the
   entity's recorded events are buffered by the deferring dispatcher and released
   only after commit (ADR-010). This is the first real use of the Phase 1
   transaction machinery.

**Layer note:** `TransactionManager` lives in Database, and `Application → Database`
is forbidden. Resolved with `Core\Transaction\TransactionInterface` (Application
depends on the Core contract; the container supplies the Database implementation)
— the same inversion as `SchemaUpdaterInterface` (ADR-014). No new ADR.

---

## 3. Business rules

| Rule | How it is enforced |
|---|---|
| `VehicleId` is the only identity | Plate is a lookup key; the surrogate PK never changes, so bookings survive plate/owner changes |
| Belongs to one branch, immutable | `branchId` is `readonly`; no mutator exists |
| Belongs to one customer | `customerId` is private; changed **only** via `transferOwnership()` |
| Plate changes only via `changePlate()` | The only mutator for the plate |
| Ownership changes only via `transferOwnership()` | Takes the new owner's branch and **asserts it matches** — cross-branch is refused |
| Never deleted | No `delete()` on the repository; no `Deleted` status (ADR-018) |
| Events released only after commit | `transactional()` + deferring dispatcher (ADR-010) |
| No two **active** vehicles share a plate at a branch | Application check (`activePlateExists`), **not** a DB constraint |

The plate rule is scoped to **active** vehicles, which is what enables legitimate
plate re-use: a deactivated old record (a sold car) neither answers a plate
lookup nor blocks re-registering the plate on a new car.

---

## 4. Database

Migration **1.3.0** creates `awm_vehicles`.

```
id               BIGINT PK
branch_id        BIGINT NOT NULL     -- denormalised for scoping (= owner's branch)
customer_id      BIGINT NOT NULL
plate_display    VARCHAR(20)         -- what the operator typed
plate_comparable VARCHAR(20)         -- normalised, indexed, matched on
type             VARCHAR(20)         -- enum value
vin              VARCHAR(17) NULL    -- no VO yet
make             VARCHAR(60) NULL
model            VARCHAR(60) NULL
model_year       SMALLINT   NULL
color            VARCHAR(40) NULL
status           VARCHAR(20)
notes            TEXT       NULL
created_at, updated_at  DATETIME     -- UTC

KEY idx_branch_plate  (branch_id, plate_comparable)   -- lookup, NOT unique
KEY idx_customer      (customer_id)
KEY idx_branch_status (branch_id, status)
KEY idx_branch_vin    (branch_id, vin)
```

**No UNIQUE on the plate** (approved). A hard constraint would collide with
legitimate plate re-use over time, and MySQL has no partial unique index to scope
uniqueness to active rows. `plate_comparable` is indexed for fast lookup only.

No booking data lives here; bookings will reference this table's id.

---

## 5. Repository behavior

Branch-scoped, following the Customer rule exactly.

| Method | Scoping | Notes |
|---|---|---|
| `find(id)`, `get(id)` | **unscoped** | Surrogate id is globally unique |
| `findByPlate(branch, plate)` | scoped | **Active only** — the counter lookup |
| `activePlateExists(branch, plate, ?excluding)` | scoped | Active only — powers the plate rule |
| `findForCustomer(branch, customer, page)` | scoped | Branch **and** customer filtered |
| `findAll` / `findActive` / `search` | scoped | Collections |
| `search(branch, term, page)` | scoped | Matches plate, make, model — **not colour** |
| `count*` | scoped | |

No `delete()`.

---

## 6. Events

All PII-minimal (identifiers only; the plate is personal data and is excluded),
mirrored to `awm_*` WordPress actions, dispatched post-commit.

| Event | Emitted by | Payload |
|---|---|---|
| `VehicleCreated` | `Vehicle::register()` → save | `vehicle_id, branch_id, customer_id, type` |
| `VehicleUpdated` | `changePlate`, `changeType`, `changeVin`, `changeSpecification`, `changeNotes` | `vehicle_id, branch_id, changed_fields` |
| `VehicleActivated` | `activate()` | `vehicle_id, branch_id` |
| `VehicleDeactivated` | `deactivate()` | `vehicle_id, branch_id` |
| `VehicleOwnershipTransferred` | `transferOwnership()` | `vehicle_id, branch_id, previous_customer_id, new_customer_id` |

Ownership transfer is a **distinct event**, never coalesced into `VehicleUpdated`
— a change of owner is a business fact with its own downstream consequences.

---

## 7. Testing

**363 tests, 662 assertions, `composer qa` exit 0.**

### Unit (WordPress unloaded)

- **`VehicleTest`** — active on creation; PII-free created event; **branch
  immutable** (asserts no `changeBranch`/`setBranchId`); **customer changes only
  via `transferOwnership`** (asserts no `setCustomerId`); lifecycle idempotence;
  plate change and same-plate no-op; **transfer within branch, transfer to a
  different branch rejected, transfer to same owner no-op**; ownership event
  **not** coalesced with updates; specification coalescing; model-year range;
  VIN normalisation; UTC.
- **`VehicleMapperTest`** — all-string hydration; both plate forms stored; round
  trip; format/column count match; unknown type → Other; unknown status →
  Inactive; null optionals.

### Integration (real SQLite via the shared `IntegrationTestCase` harness)

- **`WpdbVehicleRepositoryIntegrationTest`** — persistence and round trip; UTC;
  `findByPlate` active-only; `activePlateExists` frees a plate on deactivation;
  **branch scoping** (same plate at two branches = two vehicles; `findByPlate`
  and `findForCustomer` scoped); search matches plate/make/model but **not
  colour**; events post-commit.
- **`VehicleServiceIntegrationTest`** — the application layer with real
  collaborators (repositories, `TransactionManager`, `DeferringEventDispatcher`):
  registration inherits the owner's branch; **created event dispatched only after
  commit**; **duplicate active plate rejected, and no row created**; same plate
  allowed at a different branch; **deactivated vehicle frees its plate for
  re-registration**; plate-change duplicate rejected; **ownership transfer within
  branch dispatches the event**; cross-branch transfer rejected; missing customer
  rejected.

### The honest gap

Integration runs on **SQLite, not MySQL** (none available). Verifies logic, SQL
portability, scoping and the transaction/event flow; MySQL-specific behaviour
needs a MySQL CI service — the project-wide debt.

No skipped or ignored tests. No TODOs in production code.

---

## 8. Future extensions

### Designed for, no change required

| Future need | Seam |
|---|---|
| Bookings | Reference `VehicleId`; plate/owner changes never orphan history |
| Full VIN validation | Introduce a `Vin` value object; `changeVin()` is the single seam |
| Make/model normalisation | A catalogue of makes/models; `make`/`model` become references |
| Vehicle photos | New column or a referencing table |
| Ownership history / provenance | A `vehicle_ownership_history` table listening to `VehicleOwnershipTransferred` |
| Fleet grouping/labels | A grouping table referencing vehicles |
| Size-based pricing | `VehicleType` is already the queryable dimension |

### Deliberately deferred (technical debt)

1. **MySQL integration coverage** — SQLite-backed; needs a MySQL CI service.
   *Priority: before release.* Shared across all slices.
2. **Duplicate-plate race.** The rule is an application check with no DB
   constraint (by design), so a narrow check-then-write race exists between two
   concurrent registrations. Accepted; a future mitigation could be an advisory
   lock keyed on `(branch_id, plate_comparable)` during the transaction.
3. **Plate search matches the stored comparable form** (uppercased,
   punctuation-stripped). A search term is normalised the same way by the VO, but
   partial-token search across formats is limited. Same family as Customer's
   phone-search debt.
4. **`search()` uses `LIKE '%term%'`** — un-indexable at very large scale. Fine at
   expected volumes.
5. **VIN has no value object** (approved) — no checksum validation yet.

### Deliberately closed

- No `delete()`. Deactivate only.
- Branch is immutable; no cross-branch move (re-register instead).
- `customer_id` is never mutated directly — only `transferOwnership()`.
- Vehicle never sees WordPress, wpdb or JSON.

---

## Next

The **`AbstractAggregate` rule-of-three evaluation**: Branch, Customer and Vehicle
now share a lifecycle shape (recorded events, `releaseEvents()`, `assignId()`
backfill, activate/deactivate, update coalescing, UTC timestamps). Whether that
common behaviour justifies a shared base is the next decision — separate from this
slice, and awaiting review.
