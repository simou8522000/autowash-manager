import { useState } from "react";
import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading, Modal } from "../components/ui";
import { money } from "../types";

function duration(min: number): string {
  if (min < 60) return `${min} min`;
  const h = Math.floor(min / 60);
  const m = min % 60;
  return m ? `${h}h ${m}m` : `${h}h`;
}

export default function Services() {
  const [refresh, setRefresh] = useState(0);
  const services = useAsync(() => api.getServices(), [refresh]);
  const [adding, setAdding] = useState(false);
  if (!services) return <Loading />;

  return (
    <>
      <div className="phead">
        <div>
          <div className="sect-title">Services</div>
          <div className="sect-sub">Create and manage your wash packages</div>
        </div>
        <button className="btn primary" onClick={() => setAdding(true)}>+ New Service</button>
      </div>
      {adding && (
        <NewServiceModal
          onClose={() => setAdding(false)}
          onSaved={() => {
            setAdding(false);
            setRefresh((n) => n + 1);
          }}
        />
      )}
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

function NewServiceModal({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const [name, setName] = useState("");
  const [price, setPrice] = useState("");
  const [minutes, setMinutes] = useState("");
  const [features, setFeatures] = useState("");
  const [online, setOnline] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit() {
    if (!name.trim() || !price.trim() || !minutes.trim()) {
      setError("Name, price and duration are required.");
      return;
    }
    setSaving(true);
    setError(null);
    try {
      await api.createService({
        name: name.trim(),
        price: Number(price),
        durationMinutes: Number(minutes),
        features: features
          .split(",")
          .map((f) => f.trim())
          .filter(Boolean),
        onlineBookable: online,
      });
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : "Could not save.");
      setSaving(false);
    }
  }

  return (
    <Modal title="New Service" onClose={onClose}>
      <div className="field"><label>Name</label><input value={name} onChange={(e) => setName(e.target.value)} placeholder="Premium Wash" /></div>
      <div className="field"><label>Price (€)</label><input value={price} onChange={(e) => setPrice(e.target.value)} placeholder="30" inputMode="numeric" /></div>
      <div className="field"><label>Duration (minutes)</label><input value={minutes} onChange={(e) => setMinutes(e.target.value)} placeholder="45" inputMode="numeric" /></div>
      <div className="field"><label>Features (comma-separated)</label><input value={features} onChange={(e) => setFeatures(e.target.value)} placeholder="Exterior, Interior, Wax" /></div>
      <div className="field" style={{ flexDirection: "row", alignItems: "center", gap: 8 }}>
        <input id="svc-online" type="checkbox" checked={online} onChange={(e) => setOnline(e.target.checked)} style={{ width: "auto" }} />
        <label htmlFor="svc-online" style={{ margin: 0 }}>Available for online booking</label>
      </div>
      {error && <div className="note" style={{ background: "var(--red-bg)", borderColor: "color-mix(in srgb, var(--red) 30%, transparent)" }}>⚠️ {error}</div>}
      <div className="actions">
        <button className="btn ghost" onClick={onClose} disabled={saving}>Cancel</button>
        <button className="btn primary" onClick={submit} disabled={saving}>{saving ? "Saving…" : "Save Service"}</button>
      </div>
    </Modal>
  );
}
