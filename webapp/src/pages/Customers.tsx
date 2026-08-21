import { useState } from "react";
import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Avatar, Loading, Modal } from "../components/ui";
import { money, type Customer } from "../types";

export default function Customers() {
  const [refresh, setRefresh] = useState(0);
  const customers = useAsync(() => api.getCustomers(), [refresh]);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [adding, setAdding] = useState(false);

  if (!customers) return <Loading />;
  const selected = customers.find((c) => c.id === selectedId) ?? customers[0];

  return (
    <div className="grid-2">
      <div className="card panel">
        <div className="phead">
          <div><h4>Customers</h4><p>{customers.length} shown</p></div>
          <button className="btn primary" onClick={() => setAdding(true)}>+ Add Customer</button>
        </div>
        {adding && (
          <AddCustomerModal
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
              <tr><th>Name</th><th>Phone</th><th>Visits</th><th>Spent</th><th>Last Visit</th></tr>
            </thead>
            <tbody>
              {customers.map((c) => (
                <tr key={c.id} style={{ cursor: "pointer" }} onClick={() => setSelectedId(c.id)}>
                  <td className="cellname"><Avatar name={c.name} /> {c.name}</td>
                  <td>{c.phone}</td>
                  <td className="num">{c.visits}</td>
                  <td><b>{money(c.spent)}</b></td>
                  <td>{c.lastVisit}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      <CustomerDetail customer={selected} />
    </div>
  );
}

function AddCustomerModal({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const [name, setName] = useState("");
  const [phone, setPhone] = useState("");
  const [notes, setNotes] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit() {
    if (!name.trim() || !phone.trim()) {
      setError("Name and phone are required.");
      return;
    }
    setSaving(true);
    setError(null);
    try {
      await api.createCustomer({ name: name.trim(), phone: phone.trim(), notes: notes.trim() || undefined });
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : "Could not save.");
      setSaving(false);
    }
  }

  return (
    <Modal title="Add Customer" onClose={onClose}>
      <div className="field"><label>Name</label><input value={name} onChange={(e) => setName(e.target.value)} placeholder="Ahmed Ben Ali" /></div>
      <div className="field"><label>Phone</label><input value={phone} onChange={(e) => setPhone(e.target.value)} placeholder="+90 5xx xxx xx" /></div>
      <div className="field"><label>Notes (optional)</label><input value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="Prefers morning appointments" /></div>
      {error && <div className="note" style={{ background: "var(--red-bg)", borderColor: "color-mix(in srgb, var(--red) 30%, transparent)" }}>⚠️ {error}</div>}
      <div className="actions">
        <button className="btn ghost" onClick={onClose} disabled={saving}>Cancel</button>
        <button className="btn primary" onClick={submit} disabled={saving}>{saving ? "Saving…" : "Save Customer"}</button>
      </div>
    </Modal>
  );
}

function CustomerDetail({ customer }: { customer: Customer }) {
  const history = useAsync(() => api.getCustomerHistory(customer.id), [customer.id]);
  const vehicles = useAsync(() => api.getVehicles());
  const owned = (vehicles ?? []).filter((v) => v.ownerId === customer.id);

  return (
    <div className="card panel">
      <div style={{ display: "flex", alignItems: "center", gap: 12, marginBottom: 14 }}>
        <span className="av-sm" style={{ width: 48, height: 48, fontSize: 16, background: "#3b74ee" }}>
          {customer.name.split(" ").map((p) => p[0]).slice(0, 2).join("")}
        </span>
        <div>
          <h4>{customer.name}</h4>
          <p style={{ color: "var(--muted)", fontSize: 12 }}>{customer.phone}</p>
        </div>
      </div>
      <div className="kv"><span className="k">Total Visits</span><span className="v num">{customer.visits}</span></div>
      <div className="kv"><span className="k">Total Spent</span><span className="v">{money(customer.spent)}</span></div>
      <div className="kv"><span className="k">Last Visit</span><span className="v">{customer.lastVisit}</span></div>

      <div style={{ margin: "14px 0 8px", fontWeight: 800, fontSize: 13 }}>Vehicles</div>
      <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
        {owned.length ? owned.map((v) => (
          <span className="chip" key={v.id}>🚗 {v.label} — {v.year}</span>
        )) : <span style={{ color: "var(--muted)", fontSize: 13 }}>No vehicles on file</span>}
      </div>

      <div style={{ margin: "16px 0 8px", fontWeight: 800, fontSize: 13 }}>Customer History</div>
      {(history ?? []).length ? (history ?? []).map((h, i) => (
        <div className="hist" key={i}>
          <span className="hd">{h.date}</span>
          <span className="hs">{h.service}</span>
          <span className="ha">{money(h.amount)}</span>
        </div>
      )) : <p style={{ color: "var(--muted)", fontSize: 13 }}>No history yet.</p>}

      {customer.notes && (
        <>
          <div style={{ margin: "16px 0 8px", fontWeight: 800, fontSize: 13 }}>Notes</div>
          <div className="note">📝 {customer.notes}</div>
        </>
      )}
    </div>
  );
}
