import type {
  Booking,
  Customer,
  DashboardSummary,
  RevenuePoint,
  RevenueRange,
  ScheduleItem,
  Service,
  ServiceHistoryEntry,
  Vehicle,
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
}

const delay = <T,>(value: T, ms = 180): Promise<T> =>
  new Promise((resolve) => setTimeout(() => resolve(value), ms));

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
};

/**
 * REST implementation against the AutoWash Manager WordPress plugin.
 * Enabled by setting VITE_API_MODE=rest; endpoints live under
 * `/wp-json/autowash/v1/*` and are added on the plugin side.
 */
function restClient(base: string): ApiClient {
  const get = async <T,>(path: string): Promise<T> => {
    const res = await fetch(`${base}${path}`, {
      headers: { "Content-Type": "application/json" },
      credentials: "include",
    });
    if (!res.ok) throw new Error(`API ${res.status} on ${path}`);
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
  };
}

const mode = import.meta.env.VITE_API_MODE ?? "mock";
const base = import.meta.env.VITE_API_BASE ?? "/wp-json/autowash/v1";

export const api: ApiClient = mode === "rest" ? restClient(base) : mockClient;
