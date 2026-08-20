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

export const CURRENCY = "€";

export function money(amount: number): string {
  return `${CURRENCY}${amount.toLocaleString()}`;
}
