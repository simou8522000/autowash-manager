# Changelog

All notable changes to AutoWash Manager are recorded here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and
the project aims to follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
While the plugin is pre-1.0 the schema version is tracked separately (see
`awm_db_version`); it is noted per entry where it changes.

## [1.0.0] - 2026-07-25

First public release. In addition to the foundation and the Branch, Customer and
Vehicle domains recorded below, this release completes the remaining domains, the
full wp-admin presentation layer, and the operational and reporting screens.

### Added — Service Catalog, Staff and Wash Bays domains

- **Service Catalog.** `Service` aggregate priced in its branch's currency, with
  an active-only name-uniqueness rule enforced in the Application layer, display
  ordering, and a retire/reactivate lifecycle. `ServiceCatalogService`,
  `ServiceRepositoryInterface`, `WpdbServiceRepository`, migration for
  `awm_services`.
- **Staff.** `Staff` roster aggregate (name, optional phone, active toggle,
  display order), `StaffService`, repository and migration for `awm_staff`.
- **Wash Bays.** `WashBay` aggregate (label, active-only label uniqueness, display
  order), `WashBayService`, repository and migration for `awm_wash_bays`.

### Added — Bookings domain and application layer

- **Booking aggregate** with a two-table structure (`awm_bookings` +
  `awm_booking_items`), a `Scheduled → InProgress → Completed` state machine with
  `Cancelled`/`NoShow` terminals, reschedule and line-replacement (Scheduled
  only), immutable branch/customer/vehicle/notes, and money totals derived from
  line snapshots.
- **`BookingService`** enforces the past-date rule (the only clock-bearing
  service), cross-aggregate validation, and transaction boundaries; the read API
  adds `list`, `scheduledBetween`, `findByReference`, `listForCustomer`,
  `listForVehicle`, `get`. `BookingLineAssembler` builds immutable line snapshots
  from the catalogue. `BookingReference` value object and a sequential generator.

### Added — Reporting read layer

- **`Domain\Reporting`** read contract and DTOs (`RevenueTotals`, `StatusCounts`,
  `PeriodRevenue`, `ServiceRevenue`, `CustomerRevenue`, `ReportPeriod`) with
  `WpdbReportingRepository` — SQL aggregation over completed bookings only, using
  the stored `total_minor_units`, every query branch-scoped and single-currency.
- **`ReportService`** orchestrates revenue summaries, status breakdowns, day/month
  series, and top services/customers, converting branch-local periods to UTC.

### Added — wp-admin presentation layer

- **Screens for every domain** (Branch, Service Catalog, Staff, Wash Bays,
  Customers, Vehicles, Bookings) following one pattern: read-only Screen,
  writing Controller behind a nonce and capability, WordPress-free FormInput, and
  ListView/FormView. Branch switcher, pagination, search where the domain
  supports it, and empty states throughout.
- **Dashboard** — a read-only operational overview (`DashboardService` +
  `DashboardSummary`) derived from a single load of the day's bookings plus
  count reads, in the branch timezone.
- **Reports screen** — revenue, status breakdown, day/month series and top
  services/customers over a preset or custom branch-local range, behind
  `VIEW_REPORTS`.
- **Settings screen** — the two live settings (`delete_data_on_uninstall`,
  `log_level`) over the existing `Config` store, plus a read-only system panel,
  behind `MANAGE_SETTINGS`.
- **Admin menu** rooted at the Dashboard, with per-screen capabilities.

### Changed — Aggregate infrastructure extracted (ADR-020)

- **Shared aggregate infrastructure by composition.** Added
  `Domain\Shared\Aggregate\RecordsDomainEvents` and `HasTimestamps` traits and an
  `AggregateRoot` marker interface, and adopted them in Branch, Customer and
  Vehicle. The extraction covers only the byte-identical event buffer and
  created/updated timestamps; identity stays typed per aggregate and lifecycle
  stays per aggregate (see ADR-020). Pure refactoring — zero functional change,
  no public API/event/schema change, all 363 tests unchanged and green.

### Added — Phase 2: Vehicle vertical slice

The third domain, and the first to use the Application layer. See
[`docs/modules/vehicle.md`](docs/modules/vehicle.md).

- **Vehicle domain.** `Vehicle` aggregate root with `VehicleStatus`,
  `VehicleType` (car/suv/truck/van/motorcycle/other), reusing the existing
  `VehicleId` and `PlateNumber` value objects. Nullable VIN (no value object
  yet), make/model/colour strings, and a validated model year.
- **Identity & ownership rules.** `VehicleId` is the only identity; the plate is a
  lookup key. Branch is immutable; the customer changes only through
  `transferOwnership()` (which refuses a cross-branch transfer), never by direct
  id mutation. The plate changes only through `changePlate()`.
- **Application layer (new).** `VehicleService` orchestrates registration,
  re-plating, ownership transfer and lifecycle changes, enforces the
  "no two active vehicles share a plate at a branch" rule in the application
  layer (not a DB constraint), and wraps every write in a transaction so events
  are released post-commit.
- **Domain events.** `VehicleCreated`, `VehicleUpdated`, `VehicleActivated`,
  `VehicleDeactivated`, and `VehicleOwnershipTransferred` — mirrored to `awm_*`
  actions, PII-free payloads, dispatched post-commit.
- **Persistence.** `VehicleRepositoryInterface` (no `delete()`),
  `WpdbVehicleRepository` (branch-scoped), and `VehicleMapper`. Plate lookups and
  the duplicate check consider active vehicles only, which lets a deactivated
  vehicle free its plate for re-use.
- **Database.** Migration `1.3.0` creates `awm_vehicles`
  (**schema version → 1.3.0**). No UNIQUE constraint on the plate, by design.
- **Core.** `Transaction\TransactionInterface`, so the Application layer controls
  transaction boundaries without depending on the Database layer.
- **Tests.** Unit coverage for the aggregate and mapper; integration coverage for
  the repository (branch scoping, active-only plate rules) and the service
  (duplicate-plate prevention, ownership transfer, post-commit events) against a
  real SQL engine. 363 tests, 662 assertions.

### Added — Phase 2: Customer vertical slice

The second complete domain, and the reference for every branch-scoped repository.
See [`docs/modules/customer.md`](docs/modules/customer.md).

- **Customer domain.** `Customer` aggregate root with `CustomerStatus`,
  `CustomerType` (individual/business), and a polymorphic name — `CustomerName`
  with `PersonName` and `BusinessName` implementations, so a company is never
  forced into a person-shaped model.
- **Customer identity.** The phone number is the business identity, unique per
  branch (`UNIQUE(branch_id, phone)`); `CustomerId` is the stable surrogate key.
  Different phone formatting can never create a duplicate.
- **Customer lifecycle.** Create, change name/phone/email/notes, set marketing
  consent and preferred language, activate and deactivate. Customers are never
  deleted (ADR-018); legal erasure will be a separate future service.
- **Domain events.** `CustomerCreated`, `CustomerUpdated`, `CustomerActivated`,
  `CustomerDeactivated` — mirrored to `awm_*` actions, dispatched post-commit,
  carrying identifiers only (no PII).
- **Persistence.** `CustomerRepositoryInterface` (no `delete()`),
  `WpdbCustomerRepository` — the first production consumer of `AbstractRepository`
  branch scoping — and `CustomerMapper`, which reassembles the polymorphic name.
- **Database.** Migration `1.2.0` creates `awm_customers` with `marketing_consent`
  and `preferred_language` columns from day one (**schema version → 1.2.0**). Tags
  are deliberately not included; they will be a many-to-many table.
- **Tests.** Unit coverage for the domain, name value objects and mapper;
  integration coverage for persistence, phone-duplicate prevention and — the
  headline — branch scoping isolating two branches' customers. 303 tests, 524
  assertions.

### Added — Phase 2: Branch vertical slice

The first complete domain, and the reference implementation for every domain that
follows. See [`docs/modules/branch.md`](docs/modules/branch.md).

- **Branch domain.** `Branch` aggregate root with `BranchStatus`, `Slug`,
  `WeeklySchedule`, `OperatingHours`, `TimeOfDay`, `DayOfWeek`, and the shared
  `Timezone` value object. Split shifts and overnight opening hours are supported
  without a schema change.
- **Branch lifecycle.** Create, rename (slug stays stable), reschedule, change
  timezone, change currency (guarded), activate and deactivate. Branches are
  never deleted (ADR-018); the default branch cannot be deactivated.
- **Currency safety.** `CurrencyChangeGuardInterface` makes a branch's currency
  immutable once financial records exist; `NoFinancialRecordsGuard` is the Phase-2
  implementation.
- **Domain events.** `BranchCreated`, `BranchUpdated`, `BranchActivated`,
  `BranchDeactivated`, each mirrored to an `awm_*` WordPress action and dispatched
  only after a successful write.
- **Persistence.** `BranchRepositoryInterface` (no `delete()`),
  `WpdbBranchRepository`, `BranchMapper`, and `WeeklyScheduleSerializer` — the
  only class that knows the schedule is stored as JSON.
- **Shared persistence.** `AbstractRepository` with query, hydration, pagination
  and opt-out branch scoping; `Pagination` and `PaginatedResult`.
- **Database.** Migration `1.1.0` creates the `awm_branches` table
  (**schema version → 1.1.0**). `DefaultBranchSeeder` creates the default branch
  on activation, wired through the new `InstallationSeederInterface`. This
  completes the default-branch seed deferred from Phase 1.
- **Tests.** Unit coverage for the domain and mapping/serialization; integration
  coverage for the repository, branch scoping and the seeder against a real SQL
  engine. 251 tests, 408 assertions.

### Changed

- **Domain events relocated** from `Core\Event` to `Domain\Shared\Event`
  (ADR-017). The Core dispatcher now depends inward on the Domain event contract.
  The layer checker enforces the new boundary with a single documented exception.

### Added — Phase 2 Step 1: Value objects

- `Money` (integer minor units), `Currency` (ISO 4217 + exponent), `PhoneNumber`
  (E.164), `EmailAddress`, `DateRange`, `PlateNumber`, and typed identifiers
  `BranchId` / `CustomerId` / `VehicleId` via `AbstractId`.

### Added — Phase 1: Foundation

- PSR-11 service container, service providers, hook-subscriber loader, event
  dispatcher with post-commit deferral, versioned migration engine, transaction
  manager, PSR-3-shaped logging with secret redaction, typed configuration,
  custom capabilities and roles, and the activation/deactivation/upgrade
  lifecycle.
- Migration `1.0.0` creates the infrastructure tables `awm_logs` and
  `awm_event_log` (**schema version → 1.0.0**).
- Executable architecture enforcement (`bin/check-layers.php`) and CI running
  lint, layer checks, PHPCS (PSR-12 + WPCS security), PHPStan level 8, and PHPUnit.

### Notes

- Distributed as a single premium plugin (ADR-011); standalone, with WooCommerce
  only ever an optional future bridge (ADR-012); no runtime Composer dependencies
  (ADR-013). Internal prefix `awm_` (ADR-016); namespace `AutoWashManager\`.
- **Integration testing:** the repository integration suite runs against both
  SQLite (locally) and a real MySQL 8.0 service (CI), so MySQL-specific behaviour
  is verified before release.

[1.0.0]: https://example.com/autowash-manager/releases/tag/v1.0.0
