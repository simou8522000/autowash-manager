import { useState } from "react";
import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Avatar, Loading, Modal } from "../components/ui";
import { money, type Employee } from "../types";

export default function Employees() {
  const [refresh, setRefresh] = useState(0);
  const employees = useAsync(() => api.getEmployees(), [refresh]);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [adding, setAdding] = useState(false);
  if (!employees) return <Loading />;
  const selected = employees.find((e) => e.id === selectedId) ?? employees[0];

  return (
    <div className="grid-2">
      <div className="card panel">
        <div className="phead">
          <div><h4>Employees</h4><p>Team & attendance</p></div>
          <button className="btn primary" onClick={() => setAdding(true)}>+ Add Employee</button>
        </div>
        {adding && (
          <AddEmployeeModal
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
              <tr><th>Employee</th><th>Role</th><th>Today</th><th>Status</th></tr>
            </thead>
            <tbody>
              {employees.map((e) => (
                <tr key={e.id} style={{ cursor: "pointer" }} onClick={() => setSelectedId(e.id)}>
                  <td className="cellname"><Avatar name={e.name} /> {e.name}</td>
                  <td>{e.role}</td>
                  <td>{e.carsToday ? `${e.carsToday} cars` : "—"}</td>
                  <td><span className={`st ${e.status === "working" ? "confirmed" : "no_show"}`}>{e.status === "working" ? "Working" : "Off"}</span></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      {selected && <EmployeeDetail employee={selected} />}
    </div>
  );
}

function AddEmployeeModal({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const [name, setName] = useState("");
  const [role, setRole] = useState("Washer");
  const [commission, setCommission] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit() {
    if (!name.trim() || !role.trim()) {
      setError("Name and role are required.");
      return;
    }
    setSaving(true);
    setError(null);
    try {
      await api.createEmployee({
        name: name.trim(),
        role: role.trim(),
        commissionPct: commission.trim() ? Number(commission) : undefined,
      });
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : "Could not save.");
      setSaving(false);
    }
  }

  return (
    <Modal title="Add Employee" onClose={onClose}>
      <div className="field"><label>Name</label><input value={name} onChange={(e) => setName(e.target.value)} placeholder="Omar" /></div>
      <div className="field">
        <label>Role</label>
        <select value={role} onChange={(e) => setRole(e.target.value)}>
          <option>Washer</option>
          <option>Detailer</option>
          <option>Manager</option>
          <option>Receptionist</option>
        </select>
      </div>
      <div className="field"><label>Commission (%)</label><input value={commission} onChange={(e) => setCommission(e.target.value)} placeholder="10" inputMode="numeric" /></div>
      {error && <div className="note" style={{ background: "var(--red-bg)", borderColor: "color-mix(in srgb, var(--red) 30%, transparent)" }}>⚠️ {error}</div>}
      <div className="actions">
        <button className="btn ghost" onClick={onClose} disabled={saving}>Cancel</button>
        <button className="btn primary" onClick={submit} disabled={saving}>{saving ? "Saving…" : "Save Employee"}</button>
      </div>
    </Modal>
  );
}

function EmployeeDetail({ employee: e }: { employee: Employee }) {
  return (
    <div className="card panel">
      <div style={{ display: "flex", alignItems: "center", gap: 12, marginBottom: 14 }}>
        <Avatar name={e.name} />
        <div>
          <h4>{e.name}</h4>
          <p style={{ color: "var(--muted)", fontSize: 12 }}>{e.role}</p>
        </div>
      </div>
      <div className="kv"><span className="k">Cars completed (total)</span><span className="v num">{e.carsTotal}</span></div>
      <div className="kv"><span className="k">Revenue generated</span><span className="v">{money(e.revenueGenerated)}</span></div>
      <div className="kv"><span className="k">Avg. service time</span><span className="v">{e.avgServiceMinutes} min</span></div>
      <div className="kv"><span className="k">Commission ({e.commissionPct}%)</span><span className="v">{money(Math.round(e.revenueGenerated * e.commissionPct / 100))}</span></div>
      <div className="kv"><span className="k">Rating</span><span className="v">⭐ {e.rating}</span></div>
    </div>
  );
}
