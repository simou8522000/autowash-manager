import { useState } from "react";
import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Avatar, Loading } from "../components/ui";
import { money, type Employee } from "../types";

export default function Employees() {
  const employees = useAsync(() => api.getEmployees());
  const [selectedId, setSelectedId] = useState<number | null>(null);
  if (!employees) return <Loading />;
  const selected = employees.find((e) => e.id === selectedId) ?? employees[0];

  return (
    <div className="grid-2">
      <div className="card panel">
        <div className="phead">
          <div><h4>Employees</h4><p>Team & attendance</p></div>
          <button className="btn primary">+ Add Employee</button>
        </div>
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

      <EmployeeDetail employee={selected} />
    </div>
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
