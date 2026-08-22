# Web App ↔ WordPress REST integration

The React frontend in [`/webapp`](../webapp) talks to the plugin through a small
REST surface under the `autowash/v1` namespace. This document lists the
endpoints the frontend expects, so they can be implemented in the plugin's
presentation layer (a new `src/Rest/` package alongside `src/Admin/`).

The frontend contract lives in `webapp/src/api/client.ts` (`ApiClient`) and the
JSON shapes in `webapp/src/types.ts`. Keep the two in sync.

**Branch ownership on writes.** Every route is capability-gated. In addition,
each write addressed by a surrogate id — `POST /bookings/{id}/transition`,
`/coupons/{id}/redeem`, `/inventory/{id}/adjust`, `/loyalty/accounts/{id}/earn`
and `/redeem` — first loads the record and rejects it with `404`
(`not_found`) unless it belongs to the request's resolved branch. The 404 is
deliberately indistinguishable from "no such id", so one branch cannot probe
another's ids. This is what makes the id-addressed writes safe for a
multi-branch (or future multi-tenant) deployment, where the reads were already
branch-scoped.

## Implementation status

The read layer is live in `src/Rest/` (`RestController`, `BranchContext`,
`Serializer`), wired by `RestProvider` and registered lazily on `rest_api_init`
(REST requests only). Implemented now:

- ✅ `GET /dashboard/summary` — combines `DashboardService` + `ReportService`
- ✅ `GET /bookings`
- ✅ `GET /customers`
- ✅ `GET /customers/{id}/history`
- ✅ `GET /vehicles`
- ✅ `GET /services`

Write endpoints (live, reusing the services' command side):

- ✅ `POST /customers` — `{name, phone, email?, notes?}` → `{id}` (201)
- ✅ `POST /vehicles` — `{customerId, plate, type?, brand?, model?, year?, color?, vin?}` → `{id}` (201)
- ✅ `POST /bookings` — `{customerId, vehicleId, serviceId, date: "Y-m-d", time: "H:i", notes?}` → `{id}` (201)
- ✅ `POST /bookings/{id}/transition` — `{action: start|complete|cancel|no_show}` → `{ok:true}`
- ✅ `POST /services` — `{name, price, durationMinutes, description?, onlineBookable?}` → `{id}` (201)
- ✅ `POST /employees` — `{name, phone?, role?, commissionPct?}` → `{id}` (201)
- ✅ `POST /payments` — `{amount, method, bookingId?, couponId?, reference?, notes?}` → `{id}` (201)
- ✅ `POST /inventory` — `{name, unit, stock?, minimum?}` → `{id}` (201)
- ✅ `POST /inventory/{id}/adjust` — `{delta}` (signed) → `{ok:true}`
- ✅ `POST /loyalty/accounts` — `{customerId}` → `{id}` (201)
- ✅ `POST /loyalty/accounts/{id}/earn` — `{points}` → `{ok:true}`
- ✅ `POST /loyalty/accounts/{id}/redeem` — `{points}` → `{ok:true}`
- ✅ `POST /coupons` — `{code, discountType, discountValue, startsAt?, endsAt?}` → `{id}` (201)
- ✅ `POST /coupons/{id}/redeem` — → `{ok:true}`
- ✅ `POST /reviews` — `{customerId, rating (1..5), bookingId?, comment?}` → `{id}` (201)

Validation failures return `400` (`invalid_input`); domain rule violations
return `422` (`rule_violation`). `POST /bookings` resolves the chosen service
into a priced `BookingLine` snapshot via `BookingLineAssembler`, then registers
the booking (the branch is derived from the customer, and the start time may not
be in the past). `date` + `time` are read in the branch timezone.

**Employees** map to the `Staff` aggregate. It now carries `role` (free text,
capped) and `commission_pct` (0..100) alongside the name, phone and active flag
(migration 1.15.0), so `GET`/`POST /employees` persist and report both. The
remaining performance figures on the employee screen — cars, revenue, average
service time and rating — are still neutral defaults: they need booking→staff
assignment, which the roster does not model yet.

**Payments** is now a real DDD domain (`src/Domain/Payment`, aggregate + events
+ mapper + `awm_payments` migration 1.9.0 + `PaymentService`):
`GET /payments/summary` (today's takings by tender) and `GET /payments/invoices`
are served from it. Money is stored as integer minor units + currency code.

**Inventory** is a real DDD domain too (`src/Domain/Inventory`, aggregate +
events + mapper + `awm_inventory` migration 1.10.0 + `InventoryService`):
`GET /inventory` is served from it; stock moves only through signed
`adjustStock`, and "low stock" (stock ≤ minimum) is derived, never stored.
Quantities are whole integer counts in each item's unit — not money.

**Loyalty** is a real DDD domain (`src/Domain/Loyalty`, LoyaltyAccount aggregate
+ open/earn/redeem events + mapper + `awm_loyalty_accounts` migration 1.11.0 +
`LoyaltyService`): `GET /loyalty/members` is served from it. Points are whole
integer balances that move only through earn/redeem (no overdraft); one account
per customer is enforced in the application layer. `GET /loyalty/rules` stays a
static/config value for now.

**Coupons** is a real DDD domain (`src/Domain/Coupon`, Coupon aggregate +
Discount value object + create/redeem/activate/deactivate events + mapper +
`awm_coupons` migration 1.12.0 + `CouponService`): `GET /coupons` is served from
it. Discount is a type + integer value (percentage or minor units); validity is
a window (expiry is derived, not stored); code uniqueness among active coupons
is enforced in the application layer. Coupon `revenue` is now attributed: a
payment records the `coupon_id` it was taken against (migration 1.14.0), and
`PaymentRepositoryInterface::revenueByCoupon` sums each code's lifetime takings,
which `GET /coupons` reports per row.

Still mocked server-side: dashboard schedule/revenue, reports, whatsapp,
loyalty rules. The frontend REST client **falls back to mock data only when an
endpoint is not implemented yet** (HTTP 404/501) via `withFallback` in
`client.ts`, so the whole app keeps working while backend coverage grows —
live endpoints show real data, the still-missing ones show sample data. Every
other failure (400/403/422/5xx or a network error) is surfaced, never masked
with fabricated data: a rejected write must not look like a save.

**Derived metrics:** customer **visits / total spent / last visit** are now
projected in SQL by the reporting layer
(`ReportingRepositoryInterface::customerLifetimeStats` →
`CustomerLifetimeStats`) and returned live on `GET /customers`. The dashboard's
**new-customers** figure (`CustomerRepositoryInterface::countCreatedBetween`,
customers registered in the branch-local day) and **returning-rate**
(`ReportingRepositoryInterface::returningCustomerRate`, the lifetime share of
customers with more than one completed wash) are now projected live too. The
dashboard **average rating** is now live as well, from the Review domain
(`ReviewRepositoryInterface::branchAverageRating`, the mean of a branch's star
ratings), and **coupon revenue** is attributed from payments
(`PaymentRepositoryInterface::revenueByCoupon`). Every dashboard and coupon
figure that once read `0` is now a real projection.

**Reviews** is a real DDD domain (`src/Domain/Review`, Review aggregate +
Rating value object + `awm_reviews` migration 1.13.0 + `ReviewService`): a
customer's 1..5 star rating with an optional comment and optional link to the
booking it followed. A review is immutable once submitted (ADR-018). The 1..5
rule lives in the Rating value object; the branch-active and
customer-belongs-to-branch rules live in the service.

## Endpoints

All are branch-scoped (the current branch is resolved server-side from the
user's context or a `?branch=` query, mirroring the admin screens) and require
the same capabilities the matching admin screen already checks.

| Method | Path | Returns | Capability |
|--------|------|---------|------------|
| GET | `/dashboard/summary` | `DashboardSummary` | `manage_bookings` |
| GET | `/dashboard/schedule` | `ScheduleItem[]` | `manage_bookings` |
| GET | `/dashboard/revenue?range=today\|week\|month\|year` | `RevenuePoint[]` | `view_reports` |
| GET | `/bookings` | `Booking[]` | `manage_bookings` |
| GET | `/customers` | `Customer[]` | `manage_customers` |
| GET | `/customers/{id}/history` | `ServiceHistoryEntry[]` | `manage_customers` |
| GET | `/vehicles` | `Vehicle[]` | `manage_vehicles` |
| GET | `/services` | `Service[]` | `manage_catalog` |
| GET | `/employees` | `Employee[]` | `manage_branches` |
| GET | `/payments/summary` | `PaymentSummary` | `view_reports` |
| GET | `/payments/invoices` | `Invoice[]` | `view_reports` |
| GET | `/inventory` | `InventoryItem[]` | `manage_branches` |
| GET | `/reports` | `ReportData` | `view_reports` |
| GET | `/whatsapp/templates` | `WhatsAppTemplate[]` | `manage_settings` |
| GET | `/whatsapp/stats` | `WhatsAppStats` | `view_reports` |
| GET | `/loyalty/members` | `LoyaltyMember[]` | `manage_customers` |
| GET | `/loyalty/rules` | `LoyaltyRules` | `manage_settings` |
| GET | `/coupons` | `Coupon[]` | `manage_catalog` |
| GET | `/reviews` | `Review[]` | `view_reports` |

> Payments, Inventory, Loyalty, Coupons and WhatsApp are new domains (not yet in
> the v1.0.0 plugin). They can be added as new bounded contexts following the
> same DDD structure as the existing modules, or backed by a lightweight store
> initially. The frontend already renders them from the contract above.

Writes (create/update booking, register customer/vehicle, etc.) will be added
as `POST`/`PUT`/`DELETE` on the same resources in the next iteration; the
application services that back them already exist (`BookingService`,
`CustomerService`, `VehicleService`, `ServiceCatalogService`, `ReportService`).

## JSON shapes

See `webapp/src/types.ts` for the authoritative definitions. Summary:

```jsonc
// GET /dashboard/summary
{
  "todayRevenue": 1240, "carsToday": 37, "bookingsToday": 42,
  "pendingBookings": 8, "newCustomers": 5, "averageRating": 4.8,
  "averageTicket": 33.5, "returningRate": 68
}

// GET /bookings  → Booking[]
{
  "id": 1042, "customer": "Ahmed", "vehicle": "BMW X5", "service": "Premium",
  "date": "20 Aug", "time": "10:00", "status": "confirmed", "amount": 35
}
```

`status` is one of: `pending`, `confirmed`, `in_progress`, `completed`,
`cancelled`, `no_show` (matches `Domain\Booking\BookingStatus`).

## Registering routes (sketch)

A `RestController implements SubscriberInterface` subscribed to `rest_api_init`:

```php
register_rest_route('autowash/v1', '/dashboard/summary', [
    'methods'             => 'GET',
    'callback'            => [$this->dashboard, 'summary'],
    'permission_callback' => fn () => current_user_can(Capabilities::MANAGE_BOOKINGS),
]);
```

The callback delegates to the existing application services and returns the
DTOs as arrays via `rest_ensure_response(...)`.

## Auth & embedding (implemented)

The app mounts inside wp-admin under **AutoWash → Web App**
(`src/Admin/App/AppScreen.php`, capability `MANAGE_BOOKINGS`). Authentication is
WordPress's own session: the page is only reachable by a logged-in user with
the capability, and every REST route re-checks its own capability server-side.

`AppScreen` reads Vite's `webapp/dist/.vite/manifest.json`, enqueues the hashed
entry script (as an ES module) and its CSS from `webapp/dist/`, and localizes an
`awmApp` global with the REST base and a `wp_rest` nonce. The frontend detects
`awmApp` at runtime and automatically switches to live REST + `X-WP-Nonce` — so
one build serves both the standalone demo (mock data) and the embedded plugin
(real data). No separate login screen is needed for the wp-admin path.

> **Build/deploy note:** `webapp/dist/` is git-ignored, so build the app before
> shipping (`cd webapp && npm ci && npm run build`) — via a release step or by
> committing `dist/` in your deploy artifact. Until it is built, the Web App
> screen shows a "not built yet" notice instead of an empty page.

For a **separately hosted** frontend (not embedded), use Application Passwords
or JWT and set `VITE_API_MODE=rest` + `VITE_API_BASE` to the absolute WordPress
URL.

## Switching the frontend to live data

```bash
cd webapp
cp .env.example .env
# set VITE_API_MODE=rest  and  VITE_WP_URL / VITE_API_BASE
npm run dev
```
