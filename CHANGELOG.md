# Changelog

All notable changes to AutoWash Manager are recorded here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and
the project aims to follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
While the plugin is pre-1.0 the schema version is tracked separately (see
`awm_db_version`); it is noted per entry where it changes.

## [Unreleased]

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
- **Known technical debt:** repository integration tests run against SQLite; a
  MySQL CI service is required before release to verify MySQL-specific behaviour.

[Unreleased]: https://example.com/autowash-manager/compare/main...HEAD
