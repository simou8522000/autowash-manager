import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading } from "../components/ui";
import { money } from "../types";

const STEPS = [
  { n: "1", t: "Choose Service", d: "Premium Wash · €30 · ⏱ 45 min" },
  { n: "2", t: "Choose Date", d: "Wed, 20 August 2026" },
  { n: "3", t: "Choose Time", d: "10:00 AM" },
  { n: "4", t: "Enter Information", d: "Name · Phone · Email" },
  { n: "5", t: "Choose Vehicle", d: "BMW X5 — 34 ABC 123" },
  { n: "6", t: "Payment", d: "Card / Online / Pay on site" },
  { n: "✓", t: "Confirmation", d: "Booking #1042 confirmed · WhatsApp sent" },
];

export default function Online() {
  const services = useAsync(() => api.getServices());
  if (!services) return <Loading />;
  const bookable = services.filter((s) => s.onlineBookable);

  return (
    <div className="grid-2">
      <div className="card panel">
        <div className="phead"><div><h4>Public Booking Flow</h4><p>What your customer sees</p></div></div>
        {STEPS.map((s) => (
          <div className="fstep" key={s.n}>
            <div className="n">{s.n}</div>
            <div className="fc"><div className="ft">{s.t}</div><div className="fd">{s.d}</div></div>
          </div>
        ))}
      </div>

      <div className="card panel">
        <div className="phead"><div><h4>Live Preview</h4><p>Customer-facing widget</p></div></div>
        <div style={{ border: "1px solid var(--border)", borderRadius: 14, overflow: "hidden" }}>
          <div style={{ background: "linear-gradient(120deg,#2f6bed,#1c48b6)", color: "#fff", padding: 16 }}>
            <b>SparkleWash</b>
            <div style={{ fontSize: 12, color: "#d6e3ff" }}>Book your wash online</div>
          </div>
          <div style={{ padding: 16, display: "flex", flexDirection: "column", gap: 10 }}>
            {bookable.map((s, i) => (
              <div key={s.id} className="card" style={{ padding: 12, display: "flex", justifyContent: "space-between", alignItems: "center", border: i === 0 ? "2px solid var(--brand)" : undefined }}>
                <div>
                  <b>{s.name}</b>
                  <div style={{ color: "var(--muted)", fontSize: 12 }}>⏱ {s.durationMinutes} min</div>
                </div>
                <b style={{ color: "var(--brand)" }}>{money(s.price)}</b>
              </div>
            ))}
            <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
              <span className="chip" style={{ background: "var(--brand)", color: "#fff", border: 0 }}>10:00 AM</span>
              <span className="chip">10:45</span><span className="chip">11:30</span><span className="chip">13:00</span>
            </div>
            <button className="btn primary" style={{ justifyContent: "center" }}>Confirm Booking →</button>
          </div>
        </div>
      </div>
    </div>
  );
}
