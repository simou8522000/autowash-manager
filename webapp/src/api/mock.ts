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

export const dashboardSummary: DashboardSummary = {
  todayRevenue: 1240,
  carsToday: 37,
  bookingsToday: 42,
  pendingBookings: 8,
  newCustomers: 5,
  averageRating: 4.8,
  averageTicket: 33.5,
  returningRate: 68,
};

export const schedule: ScheduleItem[] = [
  { time: "09:00", customer: "Ahmed", service: "Premium Wash", status: "completed" },
  { time: "10:30", customer: "Mohammed", service: "Interior", status: "in_progress" },
  { time: "12:00", customer: "Youssef", service: "Full Detail", status: "completed" },
  { time: "14:00", customer: "Karim", service: "Exterior Wash", status: "cancelled" },
];

export const revenue: Record<RevenueRange, RevenuePoint[]> = {
  today: [
    { label: "8a", value: 20 }, { label: "10a", value: 45 }, { label: "12p", value: 70 },
    { label: "2p", value: 55 }, { label: "4p", value: 80 }, { label: "6p", value: 60 }, { label: "8p", value: 35 },
  ],
  week: [
    { label: "Mon", value: 60 }, { label: "Tue", value: 72 }, { label: "Wed", value: 48 },
    { label: "Thu", value: 85 }, { label: "Fri", value: 95 }, { label: "Sat", value: 100 }, { label: "Sun", value: 40 },
  ],
  month: [
    { label: "W1", value: 55 }, { label: "W2", value: 70 }, { label: "W3", value: 62 }, { label: "W4", value: 88 },
  ],
  year: [
    { label: "Q1", value: 60 }, { label: "Q2", value: 78 }, { label: "Q3", value: 92 }, { label: "Q4", value: 70 },
  ],
};

export const bookings: Booking[] = [
  { id: 1042, customer: "Ahmed", vehicle: "BMW X5", service: "Premium", date: "20 Aug", time: "10:00", status: "confirmed", amount: 35 },
  { id: 1043, customer: "Karim", vehicle: "Golf 7", service: "Interior", date: "20 Aug", time: "11:30", status: "pending", amount: 25 },
  { id: 1044, customer: "Youssef", vehicle: "Mercedes C200", service: "Full Detail", date: "20 Aug", time: "12:00", status: "in_progress", amount: 80 },
  { id: 1045, customer: "Mohammed", vehicle: "Audi A4", service: "Basic Wash", date: "20 Aug", time: "13:15", status: "completed", amount: 15 },
  { id: 1046, customer: "Sami", vehicle: "Range Rover", service: "Exterior", date: "20 Aug", time: "14:00", status: "cancelled", amount: 20 },
  { id: 1047, customer: "Nadia", vehicle: "Peugeot 208", service: "Premium", date: "20 Aug", time: "15:30", status: "no_show", amount: 30 },
];

export const customers: Customer[] = [
  { id: 1, name: "Ahmed Ben Ali", phone: "+90 5xx xxx", visits: 14, spent: 520, lastVisit: "12 Aug", notes: "Prefers a morning appointment. Sensitive paint — hand wash only." },
  { id: 2, name: "Fatima Nazari", phone: "+90 5xx xxx", visits: 7, spent: 245, lastVisit: "08 Aug" },
  { id: 3, name: "Youssef Karim", phone: "+90 5xx xxx", visits: 22, spent: 910, lastVisit: "19 Aug" },
  { id: 4, name: "Nadia Rahimi", phone: "+90 5xx xxx", visits: 3, spent: 75, lastVisit: "02 Aug" },
];

export const customerHistory: Record<number, ServiceHistoryEntry[]> = {
  1: [
    { date: "12 Aug", service: "Premium Wash", amount: 35 },
    { date: "25 Jul", service: "Interior Cleaning", amount: 25 },
    { date: "10 Jul", service: "Full Detail", amount: 80 },
  ],
};

export const vehicles: Vehicle[] = [
  { id: 1, label: "BMW X5", brand: "BMW", model: "X5", year: 2021, color: "White", plate: "34 ABC 123", ownerId: 1 },
  { id: 2, label: "Golf 7", brand: "Volkswagen", model: "Golf 7", year: 2018, color: "Grey", plate: "06 KRM 45", ownerId: 2 },
  { id: 3, label: "Mercedes C200", brand: "Mercedes", model: "C200", year: 2019, color: "Black", plate: "35 YSF 77", ownerId: 3 },
  { id: 4, label: "Audi A4", brand: "Audi", model: "A4", year: 2020, color: "Blue", plate: "34 MHD 09", ownerId: 4 },
];

export const services: Service[] = [
  { id: 1, name: "Basic Wash", price: 15, durationMinutes: 20, features: ["Exterior cleaning", "Drying"], onlineBookable: true },
  { id: 2, name: "Premium Wash", price: 30, durationMinutes: 45, features: ["Exterior", "Interior", "Wax"], onlineBookable: true },
  { id: 3, name: "Full Detail", price: 80, durationMinutes: 150, features: ["Interior deep cleaning", "Exterior polish", "Wax", "Engine cleaning"], onlineBookable: false },
];
