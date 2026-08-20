import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading } from "../components/ui";

export default function Vehicles() {
  const vehicles = useAsync(() => api.getVehicles());
  const customers = useAsync(() => api.getCustomers());
  if (!vehicles) return <Loading />;

  const ownerName = (id: number) => customers?.find((c) => c.id === id)?.name ?? `Customer #${id}`;
  const first = vehicles[0];

  return (
    <div className="grid-2">
      <div className="card panel">
        <div className="phead">
          <div><h4>Vehicles</h4><p>{vehicles.length} registered</p></div>
          <button className="btn primary">+ Add Vehicle</button>
        </div>
        <div className="twrap">
          <table>
            <thead>
              <tr><th>Vehicle</th><th>Plate</th><th>Year</th><th>Owner</th></tr>
            </thead>
            <tbody>
              {vehicles.map((v) => (
                <tr key={v.id}>
                  <td className="cellname">🚗 {v.label}</td>
                  <td>{v.plate}</td>
                  <td>{v.year}</td>
                  <td>{ownerName(v.ownerId)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      <div className="card panel">
        <div style={{ display: "flex", alignItems: "center", gap: 12, marginBottom: 14 }}>
          <span className="av-sm" style={{ width: 48, height: 48, fontSize: 20, background: "var(--surface-2)", color: "var(--text)" }}>🚙</span>
          <div>
            <h4>{first.label}</h4>
            <p style={{ color: "var(--muted)", fontSize: 12 }}>{first.plate} · {first.color}</p>
          </div>
        </div>
        <div className="kv"><span className="k">Brand / Model</span><span className="v">{first.brand} · {first.model}</span></div>
        <div className="kv"><span className="k">Year</span><span className="v">{first.year}</span></div>
        <div className="kv"><span className="k">Color</span><span className="v">{first.color}</span></div>
        <div className="kv"><span className="k">Owner</span><span className="v">{ownerName(first.ownerId)}</span></div>
        <div style={{ margin: "16px 0 8px", fontWeight: 800, fontSize: 13 }}>Service History</div>
        <div className="hist"><span className="hd">12 Aug</span><span className="hs">Premium Wash</span><span className="ha">€35</span></div>
        <div className="hist"><span className="hd">25 Jul</span><span className="hs">Interior Cleaning</span><span className="ha">€25</span></div>
        <div className="hist"><span className="hd">10 Jul</span><span className="hs">Full Detail</span><span className="ha">€80</span></div>
      </div>
    </div>
  );
}
