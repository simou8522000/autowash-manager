import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading } from "../components/ui";
import { money } from "../types";

export default function Reports() {
  const r = useAsync(() => api.getReport());
  if (!r) return <Loading />;

  return (
    <>
      <div className="grid-3">
        <div className="card panel">
          <div className="phead"><h4>Revenue</h4></div>
          <div className="kv"><span className="k">Today</span><span className="v">{money(r.revenue.today)}</span></div>
          <div className="kv"><span className="k">This Week</span><span className="v">{money(r.revenue.week)}</span></div>
          <div className="kv"><span className="k">This Month</span><span className="v">{money(r.revenue.month)}</span></div>
        </div>
        <div className="card panel">
          <div className="phead"><h4>Top Services</h4></div>
          {r.topServices.map((s) => (
            <div className="kv" key={s.name}><span className="k">{s.name}</span><span className="v num">{s.count}</span></div>
          ))}
        </div>
        <div className="card panel">
          <div className="phead"><h4>Customers</h4></div>
          <div className="kv"><span className="k">New Customers</span><span className="v num">{r.customers.newCustomers}</span></div>
          <div className="kv"><span className="k">Returning</span><span className="v num">{r.customers.returning}</span></div>
          <div className="kv"><span className="k">Retention</span><span className="v num">{r.customers.retentionPct}%</span></div>
          <div className="kv"><span className="k">Most valuable</span><span className="v">{r.customers.mostValuable}</span></div>
        </div>
      </div>
      <div className="card panel">
        <div className="phead"><div><h4>Employees Performance</h4><p>This month</p></div></div>
        <div className="twrap">
          <table>
            <thead>
              <tr><th>Employee</th><th>Cars completed</th><th>Revenue</th><th>Avg. service time</th></tr>
            </thead>
            <tbody>
              {r.employees.map((e) => (
                <tr key={e.name}>
                  <td>{e.name}</td>
                  <td className="num">{e.cars}</td>
                  <td><b>{money(e.revenue)}</b></td>
                  <td>{e.avgMinutes} min</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </>
  );
}
