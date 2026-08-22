import { useState } from "react";
import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading, Modal } from "../components/ui";
import type { Customer } from "../types";

export default function Vehicles() {
  const [refresh, setRefresh] = useState(0);
  const vehicles = useAsync(() => api.getVehicles(), [refresh]);
  const customers = useAsync(() => api.getCustomers());
  const [adding, setAdding] = useState(false);
  if (!vehicles) return <Loading />;

  const ownerName = (id: number) => customers?.find((c) => c.id === id)?.name ?? `Customer #${id}`;
  const first = vehicles[0];

  return (
    <div className="grid-2">
      <div className="card panel">
        <div className="phead">
          <div><h4>Vehicles</h4><p>{vehicles.length} registered</p></div>
          <button className="btn primary" onClick={() => setAdding(true)}>+ Add Vehicle</button>
        </div>
        {adding && (
          <AddVehicleModal
            customers={customers ?? []}
            onClose={() => setAdding(false)}
            onSaved={() => {
              setAdding(false);
              setRefresh((n) => n + 1);
            }}
          />
        )}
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

      {first && (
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
      )}
    </div>
  );
}

function AddVehicleModal({
  customers,
  onClose,
  onSaved,
}: {
  customers: Customer[];
  onClose: () => void;
  onSaved: () => void;
}) {
  const [customerId, setCustomerId] = useState<number>(customers[0]?.id ?? 0);
  const [plate, setPlate] = useState("");
  const [brand, setBrand] = useState("");
  const [model, setModel] = useState("");
  const [year, setYear] = useState("");
  const [color, setColor] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit() {
    if (!customerId || !plate.trim()) {
      setError("Owner and plate are required.");
      return;
    }
    setSaving(true);
    setError(null);
    try {
      await api.registerVehicle({
        customerId,
        plate: plate.trim(),
        brand: brand.trim() || undefined,
        model: model.trim() || undefined,
        year: year.trim() ? Number(year) : undefined,
        color: color.trim() || undefined,
      });
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : "Could not save.");
      setSaving(false);
    }
  }

  return (
    <Modal title="Add Vehicle" onClose={onClose}>
      <div className="field">
        <label>Owner</label>
        <select value={customerId} onChange={(e) => setCustomerId(Number(e.target.value))}>
          {customers.map((c) => (
            <option key={c.id} value={c.id}>{c.name}</option>
          ))}
        </select>
      </div>
      <div className="field"><label>Plate</label><input value={plate} onChange={(e) => setPlate(e.target.value)} placeholder="34 ABC 123" /></div>
      <div className="field"><label>Brand</label><input value={brand} onChange={(e) => setBrand(e.target.value)} placeholder="BMW" /></div>
      <div className="field"><label>Model</label><input value={model} onChange={(e) => setModel(e.target.value)} placeholder="X5" /></div>
      <div className="field"><label>Year</label><input value={year} onChange={(e) => setYear(e.target.value)} placeholder="2021" inputMode="numeric" /></div>
      <div className="field"><label>Color</label><input value={color} onChange={(e) => setColor(e.target.value)} placeholder="White" /></div>
      {error && <div className="note" style={{ background: "var(--red-bg)", borderColor: "color-mix(in srgb, var(--red) 30%, transparent)" }}>⚠️ {error}</div>}
      <div className="actions">
        <button className="btn ghost" onClick={onClose} disabled={saving}>Cancel</button>
        <button className="btn primary" onClick={submit} disabled={saving}>{saving ? "Saving…" : "Save Vehicle"}</button>
      </div>
    </Modal>
  );
}
