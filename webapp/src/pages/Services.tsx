import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading } from "../components/ui";
import { money } from "../types";

function duration(min: number): string {
  if (min < 60) return `${min} min`;
  const h = Math.floor(min / 60);
  const m = min % 60;
  return m ? `${h}h ${m}m` : `${h}h`;
}

export default function Services() {
  const services = useAsync(() => api.getServices());
  if (!services) return <Loading />;

  return (
    <>
      <div className="phead">
        <div>
          <div className="sect-title">Services</div>
          <div className="sect-sub">Create and manage your wash packages</div>
        </div>
        <button className="btn primary">+ New Service</button>
      </div>
      <div className="grid-3">
        {services.map((s) => (
          <div className="card svc-card" key={s.id}>
            <div className="sh">
              <div>
                <h4>{s.name}</h4>
                <div className="meta">
                  <span className="chip">⏱ {duration(s.durationMinutes)}</span>
                  {s.onlineBookable && <span className="chip">Online ✓</span>}
                </div>
              </div>
              <div className="price">{money(s.price)}</div>
            </div>
            <ul>
              {s.features.map((f) => (
                <li key={f}>{f}</li>
              ))}
            </ul>
          </div>
        ))}
      </div>
    </>
  );
}
