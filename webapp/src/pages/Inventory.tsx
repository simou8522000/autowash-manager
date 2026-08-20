import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading } from "../components/ui";

export default function Inventory() {
  const items = useAsync(() => api.getInventory());
  if (!items) return <Loading />;

  return (
    <>
      <div className="phead">
        <div>
          <div className="sect-title">Inventory</div>
          <div className="sect-sub">Track consumables & get low-stock alerts</div>
        </div>
        <button className="btn primary">+ Add Item</button>
      </div>
      <div className="grid-3">
        {items.map((it) => {
          const low = it.stock <= it.minimum;
          const pct = Math.min(100, Math.round((it.stock / (it.minimum * 3)) * 100));
          return (
            <div className="card inv" key={it.id}>
              <div className="top">
                <span className="nm">{it.name}</span>
                <span className={`st ${low ? "low" : "ok"}`}>{low ? "🔴 Low Stock" : "🟢 OK"}</span>
              </div>
              <div className="track">
                <i style={{ width: `${pct}%`, background: low ? "var(--red)" : "var(--green)" }} />
              </div>
              <div style={{ display: "flex", justifyContent: "space-between", fontSize: 12, color: "var(--muted)" }}>
                <span>Stock: <b>{it.stock} {it.unit}</b></span>
                <span>Min: {it.minimum} {it.unit}</span>
              </div>
            </div>
          );
        })}
      </div>
    </>
  );
}
