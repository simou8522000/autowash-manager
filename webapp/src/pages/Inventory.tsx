import { useState } from "react";
import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading, Modal } from "../components/ui";

export default function Inventory() {
  const [refresh, setRefresh] = useState(0);
  const items = useAsync(() => api.getInventory(), [refresh]);
  const [adding, setAdding] = useState(false);
  const [busy, setBusy] = useState<number | null>(null);
  if (!items) return <Loading />;

  const reload = () => setRefresh((n) => n + 1);

  async function adjust(id: number, delta: number) {
    setBusy(id);
    try {
      await api.adjustInventory(id, delta);
      reload();
    } finally {
      setBusy(null);
    }
  }

  return (
    <>
      <div className="phead">
        <div>
          <div className="sect-title">Inventory</div>
          <div className="sect-sub">Track consumables & get low-stock alerts</div>
        </div>
        <button className="btn primary" onClick={() => setAdding(true)}>+ Add Item</button>
      </div>
      {adding && (
        <AddItemModal
          onClose={() => setAdding(false)}
          onSaved={() => {
            setAdding(false);
            reload();
          }}
        />
      )}
      <div className="grid-3">
        {items.map((it) => {
          const low = it.stock <= it.minimum;
          const pct = Math.min(100, Math.round((it.stock / (it.minimum * 3 || 1)) * 100));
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
              <div style={{ display: "flex", gap: 8, marginTop: 10 }}>
                <button className="btn ghost" style={{ flex: 1 }} disabled={busy === it.id} onClick={() => adjust(it.id, -1)}>− Use 1</button>
                <button className="btn ghost" style={{ flex: 1 }} disabled={busy === it.id} onClick={() => adjust(it.id, 10)}>+ Restock 10</button>
              </div>
            </div>
          );
        })}
      </div>
    </>
  );
}

function AddItemModal({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const [name, setName] = useState("");
  const [unit, setUnit] = useState("L");
  const [stock, setStock] = useState("");
  const [minimum, setMinimum] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit() {
    if (!name.trim() || !unit.trim()) {
      setError("Name and unit are required.");
      return;
    }
    setSaving(true);
    setError(null);
    try {
      await api.addInventoryItem({
        name: name.trim(),
        unit: unit.trim(),
        stock: stock.trim() ? Number(stock) : 0,
        minimum: minimum.trim() ? Number(minimum) : 0,
      });
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : "Could not save.");
      setSaving(false);
    }
  }

  return (
    <Modal title="Add Inventory Item" onClose={onClose}>
      <div className="field"><label>Name</label><input value={name} onChange={(e) => setName(e.target.value)} placeholder="Car Shampoo" /></div>
      <div className="field"><label>Unit</label><input value={unit} onChange={(e) => setUnit(e.target.value)} placeholder="L / pcs" /></div>
      <div className="field"><label>Current stock</label><input value={stock} onChange={(e) => setStock(e.target.value)} placeholder="12" inputMode="numeric" /></div>
      <div className="field"><label>Minimum (low-stock alert)</label><input value={minimum} onChange={(e) => setMinimum(e.target.value)} placeholder="5" inputMode="numeric" /></div>
      {error && <div className="note" style={{ background: "var(--red-bg)", borderColor: "color-mix(in srgb, var(--red) 30%, transparent)" }}>⚠️ {error}</div>}
      <div className="actions">
        <button className="btn ghost" onClick={onClose} disabled={saving}>Cancel</button>
        <button className="btn primary" onClick={submit} disabled={saving}>{saving ? "Saving…" : "Save Item"}</button>
      </div>
    </Modal>
  );
}
