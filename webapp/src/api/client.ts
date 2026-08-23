import type {
  Booking,
  BookingAction,
  Coupon,
  Customer,
  DashboardSummary,
  Employee,
  InventoryItem,
  Invoice,
  LoyaltyMember,
  LoyaltyRules,
  NewBookingInput,
  NewCouponInput,
  NewCustomerInput,
  NewEmployeeInput,
  NewInventoryItemInput,
  NewServiceInput,
  NewVehicleInput,
  PaymentSummary,
  ReportData,
  RevenuePoint,
  RevenueRange,
  ScheduleItem,
  Service,
  ServiceHistoryEntry,
  Vehicle,
  WhatsAppStats,
  WhatsAppTemplate,
} from "../types";
import * as mock from "./mock";

/**
 * The single data-access contract for the whole app. Pages depend only on this
 * interface, never on where the data comes from — which is what makes the
 * frontend portable: today it is served by an in-memory mock; pointing it at
 * the WordPress REST API (or a future standalone SaaS backend) is a matter of
 * providing another implementation of `ApiClient`, with no page changes.
 */
export interface ApiClient {
  getDashboardSummary(): Promise<DashboardSummary>;
  getSchedule(): Promise<ScheduleItem[]>;
  getRevenue(range: RevenueRange): Promise<RevenuePoint[]>;
  getBookings(): Promise<Booking[]>;
  getCustomers(): Promise<Customer[]>;
  getCustomerHistory(customerId: number): Promise<ServiceHistoryEntry[]>;
  getVehicles(): Promise<Vehicle[]>;
  getServices(): Promise<Service[]>;
  getEmployees(): Promise<Employee[]>;
  getPaymentSummary(): Promise<PaymentSummary>;
  getInvoices(): Promise<Invoice[]>;
  getInventory(): Promise<InventoryItem[]>;
  getReport(): Promise<ReportData>;
  getWhatsAppTemplates(): Promise<WhatsAppTemplate[]>;
  getWhatsAppStats(): Promise<WhatsAppStats>;
  getLoyaltyMembers(): Promise<LoyaltyMember[]>;
  getLoyaltyRules(): Promise<LoyaltyRules>;
  getCoupons(): Promise<Coupon[]>;

  // Writes
  createCustomer(input: NewCustomerInput): Promise<{ id: number }>;
  registerVehicle(input: NewVehicleInput): Promise<{ id: number }>;
  transitionBooking(id: number, action: BookingAction): Promise<void>;
  createBooking(input: NewBookingInput): Promise<{ id: number }>;
  createService(input: NewServiceInput): Promise<{ id: number }>;
  createEmployee(input: NewEmployeeInput): Promise<{ id: number }>;
  addInventoryItem(input: NewInventoryItemInput): Promise<{ id: number }>;
  adjustInventory(id: number, delta: number): Promise<void>;
  createCoupon(input: NewCouponInput): Promise<{ code: string }>;
  earnLoyaltyPoints(memberId: number, points: number): Promise<void>;
  redeemLoyaltyPoints(memberId: number, points: number): Promise<void>;
  createWhatsAppTemplate(input: WhatsAppTemplate): Promise<void>;
}

const ACTION_STATUS: Record<BookingAction, Booking["status"]> = {
  start: "in_progress",
  complete: "completed",
  cancel: "cancelled",
  no_show: "no_show",
};

const delay = <T,>(value: T, ms = 180): Promise<T> =>
  new Promise((resolve) => setTimeout(() => resolve(value), ms));

/** Renders a coupon's start/end dates (YYYY-MM-DD) as a short display label. */
function couponValidityLabel(startsAt?: string, endsAt?: string): string {
  const fmt = (iso: string) => {
    const d = new Date(`${iso}T00:00:00`);
    return Number.isNaN(d.getTime())
      ? iso
      : d.toLocaleDateString("en-GB", { day: "2-digit", month: "short" });
  };
  if (startsAt && endsAt) return `${fmt(startsAt)} → ${fmt(endsAt)}`;
  if (endsAt) return `Until ${fmt(endsAt)}`;
  if (startsAt) return `From ${fmt(startsAt)}`;
  return "No expiry";
}

/** Mock implementation — runs the app with no backend. */
export const mockClient: ApiClient = {
  getDashboardSummary: () => delay(mock.dashboardSummary),
  getSchedule: () => delay(mock.schedule),
  getRevenue: (range) => delay(mock.revenue[range]),
  getBookings: () => delay(mock.bookings),
  getCustomers: () => delay(mock.customers),
  getCustomerHistory: (id) => delay(mock.customerHistory[id] ?? []),
  getVehicles: () => delay(mock.vehicles),
  getServices: () => delay(mock.services),
  getEmployees: () => delay(mock.employees),
  getPaymentSummary: () => delay(mock.paymentSummary),
  getInvoices: () => delay(mock.invoices),
  getInventory: () => delay(mock.inventory),
  getReport: () => delay(mock.reportData),
  getWhatsAppTemplates: () => delay(mock.whatsappTemplates),
  getWhatsAppStats: () => delay(mock.whatsappStats),
  getLoyaltyMembers: () => delay(mock.loyaltyMembers),
  getLoyaltyRules: () => delay(mock.loyaltyRules),
  getCoupons: () => delay(mock.coupons),

  createCustomer: (input) => {
    const id = Math.max(0, ...mock.customers.map((c) => c.id)) + 1;
    mock.customers.unshift({
      id,
      name: input.name,
      phone: input.phone,
      visits: 0,
      spent: 0,
      lastVisit: "—",
      notes: input.notes,
    });
    return delay({ id });
  },
  registerVehicle: (input) => {
    const id = Math.max(0, ...mock.vehicles.map((v) => v.id)) + 1;
    const label = [input.brand, input.model].filter(Boolean).join(" ") || input.plate;
    mock.vehicles.unshift({
      id,
      label,
      brand: input.brand ?? "",
      model: input.model ?? "",
      year: input.year ?? 0,
      color: input.color ?? "",
      plate: input.plate,
      ownerId: input.customerId,
    });
    return delay({ id });
  },
  transitionBooking: (id, action) => {
    const booking = mock.bookings.find((b) => b.id === id);
    if (booking) booking.status = ACTION_STATUS[action];
    return delay(undefined);
  },
  createBooking: (input) => {
    const id = Math.max(1041, ...mock.bookings.map((b) => b.id)) + 1;
    const customer = mock.customers.find((c) => c.id === input.customerId);
    const vehicle = mock.vehicles.find((v) => v.id === input.vehicleId);
    const service = mock.services.find((s) => s.id === input.serviceId);
    // The form sends an ISO date (YYYY-MM-DD); show it the way the list does.
    const parsed = new Date(`${input.date}T00:00:00`);
    const date = Number.isNaN(parsed.getTime())
      ? input.date
      : parsed.toLocaleDateString("en-GB", { day: "2-digit", month: "short" });
    mock.bookings.unshift({
      id,
      customer: customer?.name ?? `Customer #${input.customerId}`,
      vehicle: vehicle?.label ?? `Vehicle #${input.vehicleId}`,
      service: service?.name ?? `Service #${input.serviceId}`,
      date,
      time: input.time,
      status: "confirmed",
      amount: service?.price ?? 0,
    });
    return delay({ id });
  },
  createService: (input) => {
    const id = Math.max(0, ...mock.services.map((s) => s.id)) + 1;
    mock.services.push({
      id,
      name: input.name,
      price: input.price,
      durationMinutes: input.durationMinutes,
      features: input.features ?? [],
      onlineBookable: input.onlineBookable,
    });
    return delay({ id });
  },
  createEmployee: (input) => {
    const id = Math.max(0, ...mock.employees.map((e) => e.id)) + 1;
    mock.employees.push({
      id,
      name: input.name,
      role: input.role,
      carsToday: 0,
      status: "working",
      carsTotal: 0,
      revenueGenerated: 0,
      avgServiceMinutes: 0,
      commissionPct: input.commissionPct ?? 0,
      rating: 5.0,
    });
    return delay({ id });
  },
  addInventoryItem: (input) => {
    const id = Math.max(0, ...mock.inventory.map((i) => i.id)) + 1;
    mock.inventory.push({
      id,
      name: input.name,
      unit: input.unit,
      stock: input.stock,
      minimum: input.minimum,
    });
    return delay({ id });
  },
  adjustInventory: (id, delta) => {
    const item = mock.inventory.find((i) => i.id === id);
    if (item) item.stock = Math.max(0, item.stock + delta);
    return delay(undefined);
  },
  createCoupon: (input) => {
    const discount =
      input.discountType === "percent" ? `${input.value}% OFF` : `€${input.value} OFF`;
    mock.coupons.unshift({
      code: input.code,
      discount,
      validity: couponValidityLabel(input.startsAt, input.endsAt),
      uses: 0,
      revenue: 0,
    });
    return delay({ code: input.code });
  },
  earnLoyaltyPoints: (memberId, points) => {
    const member = mock.loyaltyMembers.find((m) => m.id === memberId);
    if (member) member.points += points;
    return delay(undefined);
  },
  redeemLoyaltyPoints: (memberId, points) => {
    const member = mock.loyaltyMembers.find((m) => m.id === memberId);
    if (member) member.points = Math.max(0, member.points - points);
    return delay(undefined);
  },
  createWhatsAppTemplate: (input) => {
    mock.whatsappTemplates.unshift(input);
    return delay(undefined);
  },
};

/**
 * A failed REST call, carrying the HTTP status so `withFallback` can tell an
 * unimplemented endpoint (404/501 — fall back to mock) apart from a genuine
 * failure (400/403/422/5xx — must surface, never be masked with fake data).
 * A status of 0 marks a network/transport failure, which also surfaces.
 */
class ApiError extends Error {
  constructor(
    public readonly status: number,
    path: string,
  ) {
    super(`API ${status} on ${path}`);
    this.name = "ApiError";
  }
}

/** Whether an endpoint is simply not implemented server-side yet. */
function isNotImplemented(err: unknown): boolean {
  return err instanceof ApiError && (err.status === 404 || err.status === 501);
}

/**
 * REST implementation against the AutoWash Manager WordPress plugin.
 * Enabled by setting VITE_API_MODE=rest; endpoints live under
 * `/wp-json/autowash/v1/*` and are added on the plugin side.
 */
function restClient(base: string): ApiClient {
  const headers: Record<string, string> = { "Content-Type": "application/json" };
  if (embed?.nonce) headers["X-WP-Nonce"] = embed.nonce;

  const get = async <T,>(path: string): Promise<T> => {
    let res: Response;
    try {
      res = await fetch(`${base}${path}`, { headers, credentials: "include" });
    } catch {
      throw new ApiError(0, path); // network/transport failure
    }
    if (!res.ok) throw new ApiError(res.status, path);
    return (await res.json()) as T;
  };
  const post = async <T,>(path: string, body: unknown): Promise<T> => {
    let res: Response;
    try {
      res = await fetch(`${base}${path}`, {
        method: "POST",
        headers,
        credentials: "include",
        body: JSON.stringify(body),
      });
    } catch {
      throw new ApiError(0, path); // network/transport failure
    }
    if (!res.ok) throw new ApiError(res.status, path);
    return (await res.json()) as T;
  };
  return {
    getDashboardSummary: () => get("/dashboard/summary"),
    getSchedule: () => get("/dashboard/schedule"),
    getRevenue: (range) => get(`/dashboard/revenue?range=${range}`),
    getBookings: () => get("/bookings"),
    getCustomers: () => get("/customers"),
    getCustomerHistory: (id) => get(`/customers/${id}/history`),
    getVehicles: () => get("/vehicles"),
    getServices: () => get("/services"),
    getEmployees: () => get("/employees"),
    getPaymentSummary: () => get("/payments/summary"),
    getInvoices: () => get("/payments/invoices"),
    getInventory: () => get("/inventory"),
    getReport: () => get("/reports"),
    getWhatsAppTemplates: () => get("/whatsapp/templates"),
    getWhatsAppStats: () => get("/whatsapp/stats"),
    getLoyaltyMembers: () => get("/loyalty/members"),
    getLoyaltyRules: () => get("/loyalty/rules"),
    getCoupons: () => get("/coupons"),

    createCustomer: (input) => post("/customers", input),
    registerVehicle: (input) => post("/vehicles", input),
    transitionBooking: async (id, action) => {
      await post(`/bookings/${id}/transition`, { action });
    },
    createBooking: (input) => post("/bookings", input),
    createService: (input) =>
      post("/services", {
        name: input.name,
        price: input.price,
        durationMinutes: input.durationMinutes,
        description: (input.features ?? []).join(", "),
        onlineBookable: input.onlineBookable,
      }),
    createEmployee: (input) => post("/employees", input),
    addInventoryItem: (input) => post("/inventory", input),
    adjustInventory: async (id, delta) => {
      await post(`/inventory/${id}/adjust`, { delta });
    },
    createCoupon: async (input) => {
      await post("/coupons", {
        code: input.code,
        discountType: input.discountType === "percent" ? "percentage" : "fixed",
        discountValue: input.value,
        startsAt: input.startsAt,
        endsAt: input.endsAt,
      });
      return { code: input.code };
    },
    earnLoyaltyPoints: async (memberId, points) => {
      await post(`/loyalty/accounts/${memberId}/earn`, { points });
    },
    redeemLoyaltyPoints: async (memberId, points) => {
      await post(`/loyalty/accounts/${memberId}/redeem`, { points });
    },
    // No REST endpoint yet — the 501 routes this to the mock via withFallback.
    createWhatsAppTemplate: () => Promise.reject(new ApiError(501, "/whatsapp/templates")),
  };
}

/**
 * Wraps a client so that a method whose endpoint is not implemented server-side
 * yet (HTTP 404/501) transparently falls back to the mock — that is what lets
 * the REST backend grow incrementally, with the still-mocked endpoints
 * (dashboard schedule/revenue, reports, whatsapp, loyalty rules) returning
 * sample data with no page-level branching.
 *
 * EVERY OTHER FAILURE SURFACES. A 400/403/422/5xx or a network error is a real
 * failure and is re-thrown, never masked with fabricated mock data — a rejected
 * write must not look like a save, and a forbidden read must not render made-up
 * figures as if they were real.
 */
function withFallback(primary: ApiClient, fallback: ApiClient): ApiClient {
  const proxy = {} as ApiClient;
  (Object.keys(fallback) as (keyof ApiClient)[]).forEach((key) => {
    (proxy[key] as unknown) = async (...args: unknown[]) => {
      try {
        return await (primary[key] as (...a: unknown[]) => Promise<unknown>)(...args);
      } catch (err) {
        if (isNotImplemented(err)) {
          return (fallback[key] as (...a: unknown[]) => Promise<unknown>)(...args);
        }
        throw err;
      }
    };
  });
  return proxy;
}

/**
 * When the app is mounted inside wp-admin, the AppScreen localizes an `awmApp`
 * global carrying the REST base and a nonce. Its presence flips the app to live
 * data automatically, so a single build serves both the standalone demo (mock)
 * and the embedded plugin (REST).
 */
const embed = (globalThis as { awmApp?: { restBase?: string; nonce?: string; currency?: string } }).awmApp;

const mode = embed?.restBase ? "rest" : import.meta.env.VITE_API_MODE ?? "mock";
const base = embed?.restBase
  ? embed.restBase.replace(/\/$/, "")
  : import.meta.env.VITE_API_BASE ?? "/wp-json/autowash/v1";

export const api: ApiClient =
  mode === "rest" ? withFallback(restClient(base), mockClient) : mockClient;
