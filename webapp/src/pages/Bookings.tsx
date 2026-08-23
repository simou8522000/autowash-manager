import { useState } from "react";
import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Avatar, Loading, Modal, StatusBadge } from "../components/ui";
import { money, type BookingAction, type Customer, type Service, type Vehicle } from "../types";

export default function Bookings() {
  const [view, setView] = useState<"list" | "calendar">("list");
  const [refresh, setRefresh] = useState(0);
  const bookings = useAsync(() => api.getBookings(), [refresh]);
  const customers = useAsync(() => api.getCustomers());
  const vehicles = useAsync(() => api.getVehicles());
  const services = useAsync(() => api.getServices());
  const [adding, setAdding] = useState(false);

  async function act(id: number, action: BookingAction) {
    await api.transitionBooking(id, action);
    setRefresh((n) => n + 1);
  }

  return (
    <>
      <div className="phead">
        <div>
          <div className="sect-title">Bookings</div>
          <div className="sect-sub">Manage all appointments</div>
        </div>
        <div style={{ display: "flex", gap: 8, alignItems: "center" }}>
          <div className="seg">
            <button className={view === "list" ? "on" : ""} onClick={() => setView("list")}>List</button>
            <button className={view === "calendar" ? "on" : ""} onClick={() => setView("calendar")}>Calendar</button>
          </div>
          <button className="btn primary" onClick={() => setAdding(true)}>+ New Booking</button>
        </div>
      </div>

      {adding && (
        <NewBookingModal
          customers={customers ?? []}
          vehicles={vehicles ?? []}
          services={services ?? []}
          onClose={() => setAdding(false)}
          onSaved={() => {
            setAdding(false);
            setRefresh((n) => n + 1);
          }}
        />
      )}

      {!bookings ? (
        <Loading />
      ) : view === "list" ? (
        <div className="card panel">
          <div className="twrap">
            <table>
              <thead>
                <tr>
                  <th>Customer</th><th>Vehicle</th><th>Service</th><th>Date</th><th>Time</th><th>Status</th><th>Amount</th><th>Action</th>
                </tr>
              </thead>
              <tbody>
                {bookings.map((b) => (
                  <tr key={b.id}>
                    <td className="cellname"><Avatar name={b.customer} /> {b.customer}</td>
                    <td>{b.vehicle}</td>
                    <td>{b.service}</td>
                    <td>{b.date}</td>
                    <td>{b.time}</td>
                    <td><StatusBadge status={b.status} /></td>
                    <td><b>{money(b.amount)}</b></td>
                    <td>
                      <select
                        className="rowmenu"
                        value=""
                        onChange={(e) => {
                          const a = e.target.value as BookingAction;
                          if (a) act(b.id, a);
                        }}
                      >
                        <option value="">Change…</option>
                        <option value="start">▶ Start</option>
                        <option value="complete">✅ Complete</option>
                        <option value="cancel">❌ Cancel</option>
                        <option value="no_show">🚫 No-show</option>
                      </select>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      ) : (
        <CalendarView />
      )}
    </>
  );
}

function NewBookingModal({
  customers,
  vehicles,
  services,
  onClose,
  onSaved,
}: {
  customers: Customer[];
  vehicles: Vehicle[];
  services: Service[];
  onClose: () => void;
  onSaved: () => void;
}) {
  const [customerId, setCustomerId] = useState<number>(customers[0]?.id ?? 0);
  const [vehicleId, setVehicleId] = useState<number>(0);
  const [serviceId, setServiceId] = useState<number>(services[0]?.id ?? 0);
  const [date, setDate] = useState("");
  const [time, setTime] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const owned = vehicles.filter((v) => v.ownerId === customerId);

  async function submit() {
    if (!customerId || !vehicleId || !serviceId || !date.trim() || !time.trim()) {
      setError("Customer, vehicle, service, date and time are required.");
      return;
    }
    setSaving(true);
    setError(null);
    try {
      await api.createBooking({ customerId, vehicleId, serviceId, date: date.trim(), time: time.trim() });
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : "Could not save.");
      setSaving(false);
    }
  }

  return (
    <Modal title="New Booking" onClose={onClose}>
      <div className="field">
        <label>Customer</label>
        <select value={customerId} onChange={(e) => { setCustomerId(Number(e.target.value)); setVehicleId(0); }}>
          {customers.map((c) => (<option key={c.id} value={c.id}>{c.name}</option>))}
        </select>
      </div>
      <div className="field">
        <label>Vehicle</label>
        <select value={vehicleId} onChange={(e) => setVehicleId(Number(e.target.value))}>
          <option value={0}>— Select a vehicle —</option>
          {owned.map((v) => (<option key={v.id} value={v.id}>{v.label} ({v.plate})</option>))}
        </select>
        {owned.length === 0 && (
          <div style={{ color: "var(--muted)", fontSize: 12, marginTop: 4 }}>No vehicle registered for this customer — add one on the Vehicles page first.</div>
        )}
      </div>
      <div className="field">
        <label>Service</label>
        <select value={serviceId} onChange={(e) => setServiceId(Number(e.target.value))}>
          {services.map((s) => (<option key={s.id} value={s.id}>{s.name} — {money(s.price)}</option>))}
        </select>
      </div>
      <div className="field"><label>Date</label><input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></div>
      <div className="field"><label>Time</label><input type="time" value={time} onChange={(e) => setTime(e.target.value)} /></div>
      {error && <div className="note" style={{ background: "var(--red-bg)", borderColor: "color-mix(in srgb, var(--red) 30%, transparent)" }}>⚠️ {error}</div>}
      <div className="actions">
        <button className="btn ghost" onClick={onClose} disabled={saving}>Cancel</button>
        <button className="btn primary" onClick={submit} disabled={saving}>{saving ? "Saving…" : "Create Booking"}</button>
      </div>
    </Modal>
  );
}

const DAYS = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];
const HOURS = ["09", "10", "11", "12", "13", "14", "15", "16"];
const COLORS = ["#3b74ee", "#10b981", "#f59e0b", "#8b5cf6", "#14b8a6", "#ef4444"];
const EVENTS: Record<string, string> = {
  "09-0": "Ahmed·Premium", "10-2": "Youssef·Detail", "11-4": "Nadia·Basic", "12-1": "Karim·Interior",
  "13-3": "Omar·Wax", "14-5": "Sami·Exterior", "10-6": "Lina·Premium", "15-2": "Deniz·Basic",
};

function CalendarView() {
  return (
    <div className="card panel">
      <div className="phead">
        <div><h4>Calendar View</h4><p>Week of 18–24 August</p></div>
        <div className="seg"><button>Day</button><button className="on">Week</button><button>Month</button></div>
      </div>
      <div className="twrap">
        <div style={{ display: "grid", gridTemplateColumns: "56px repeat(7,1fr)", gap: 6, minWidth: 640 }}>
          <div />
          {DAYS.map((d) => (
            <div key={d} style={{ fontSize: 11.5, fontWeight: 700, color: "var(--muted)", textAlign: "center", padding: "6px 0" }}>{d}</div>
          ))}
          {HOURS.map((h, hi) => (
            <Row key={h} hour={h} hi={hi} />
          ))}
        </div>
      </div>
    </div>
  );
}

function Row({ hour, hi }: { hour: string; hi: number }) {
  return (
    <>
      <div style={{ fontSize: 11, color: "var(--faint)", textAlign: "right", paddingRight: 8, alignSelf: "center" }}>{hour}:00</div>
      {DAYS.map((_, di) => {
        const ev = EVENTS[`${hour}-${di}`];
        return (
          <div key={di} style={{ background: "var(--surface-2)", border: "1px solid var(--border)", borderRadius: 8, minHeight: 40, padding: 3 }}>
            {ev && (
              <div style={{ fontSize: 10.5, fontWeight: 700, borderRadius: 6, padding: "3px 5px", color: "#fff", overflow: "hidden", whiteSpace: "nowrap", background: COLORS[(hi + di) % COLORS.length] }}>
                {ev}
              </div>
            )}
          </div>
        );
      })}
    </>
  );
}
