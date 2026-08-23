// Domain types shared across the app. These mirror the JSON shape the
// WordPress REST API returns, so swapping the mock client for the live one
// requires no changes in the pages.

export type BookingStatus =
  | "pending"
  | "confirmed"
  | "in_progress"
  | "completed"
  | "cancelled"
  | "no_show";

export interface DashboardSummary {
  todayRevenue: number;
  carsToday: number;
  bookingsToday: number;
  pendingBookings: number;
  newCustomers: number;
  averageRating: number;
  averageTicket: number;
  returningRate: number;
}

export interface ScheduleItem {
  time: string;
  customer: string;
  service: string;
  status: BookingStatus;
}

export type RevenueRange = "today" | "week" | "month" | "year";
export interface RevenuePoint {
  label: string;
  value: number; // 0..100 (relative height) for the chart
}

export interface Booking {
  id: number;
  customer: string;
  vehicle: string;
  service: string;
  date: string;
  time: string;
  status: BookingStatus;
  amount: number;
}

export interface Vehicle {
  id: number;
  label: string;
  brand: string;
  model: string;
  year: number;
  color: string;
  plate: string;
  ownerId: number;
}

export interface Customer {
  id: number;
  name: string;
  phone: string;
  visits: number;
  spent: number;
  lastVisit: string;
  notes?: string;
}

export interface ServiceHistoryEntry {
  date: string;
  service: string;
  amount: number;
}

export interface Service {
  id: number;
  name: string;
  price: number;
  durationMinutes: number;
  features: string[];
  onlineBookable: boolean;
}

export interface Employee {
  id: number;
  name: string;
  role: string;
  carsToday: number;
  status: "working" | "off";
  carsTotal: number;
  revenueGenerated: number;
  avgServiceMinutes: number;
  commissionPct: number;
  rating: number;
}

export interface PaymentSummary {
  total: number;
  methods: { method: string; icon: string; amount: number }[];
}
export interface Invoice {
  id: string;
  customer: string;
  amount: number;
  method: string;
}

export interface InventoryItem {
  id: number;
  name: string;
  unit: string;
  stock: number;
  minimum: number;
}

export interface ReportData {
  revenue: { today: number; week: number; month: number };
  topServices: { name: string; count: number }[];
  customers: { newCustomers: number; returning: number; retentionPct: number; mostValuable: string };
  employees: { name: string; cars: number; revenue: number; avgMinutes: number }[];
}

export interface WhatsAppTemplate {
  trigger: string;
  when: string;
  emoji: string;
  message: string;
}
export interface WhatsAppStats {
  sent: number;
  deliveryPct: number;
  reviewPct: number;
  reschedulesSaved: number;
}

export interface LoyaltyMember {
  id: number;
  name: string;
  visits: number;
  points: number;
}
export interface LoyaltyRules {
  earnRate: string;
  redemption: string;
  punchCard: string;
  expiry: string;
}

export interface Coupon {
  code: string;
  discount: string;
  validity: string;
  uses: number;
  revenue: number;
}

export interface NewCustomerInput {
  name: string;
  phone: string;
  email?: string;
  notes?: string;
}

export interface NewVehicleInput {
  customerId: number;
  plate: string;
  type?: string;
  brand?: string;
  model?: string;
  year?: number;
  color?: string;
}

export interface NewServiceInput {
  name: string;
  price: number;
  durationMinutes: number;
  features?: string[];
  onlineBookable: boolean;
}

export interface NewEmployeeInput {
  name: string;
  role: string;
  commissionPct?: number;
}

export interface NewInventoryItemInput {
  name: string;
  unit: string;
  stock: number;
  minimum: number;
}

export type DiscountType = "percent" | "fixed";

export interface NewCouponInput {
  code: string;
  discountType: DiscountType;
  value: number;
  startsAt?: string; // YYYY-MM-DD
  endsAt?: string; // YYYY-MM-DD (inclusive — valid through the end of this day)
}

export interface NewBookingInput {
  customerId: number;
  vehicleId: number;
  serviceId: number;
  date: string;
  time: string;
}

export type BookingAction = "start" | "complete" | "cancel" | "no_show";

/**
 * The ISO currency code the amounts are in. When the app is embedded in
 * wp-admin, the AppScreen localizes the branch's real currency onto `awmApp`;
 * standalone (mock) mode falls back to EUR, matching the sample data. Read once
 * at module load — a single build serves one branch at a time.
 */
const CURRENCY_CODE =
  (globalThis as { awmApp?: { currency?: string } }).awmApp?.currency ?? "EUR";

function makeFormatter(code: string): Intl.NumberFormat {
  try {
    return new Intl.NumberFormat(undefined, {
      style: "currency",
      currency: code,
      minimumFractionDigits: 0,
      maximumFractionDigits: 2,
    });
  } catch {
    // An unrecognised code would throw; fall back rather than crash the app.
    return new Intl.NumberFormat(undefined, {
      style: "currency",
      currency: "EUR",
      minimumFractionDigits: 0,
      maximumFractionDigits: 2,
    });
  }
}

const currencyFormatter = makeFormatter(CURRENCY_CODE);

/** Formats a major-unit amount in the branch's currency (e.g. €35, $1,240). */
export function money(amount: number): string {
  return currencyFormatter.format(amount);
}
