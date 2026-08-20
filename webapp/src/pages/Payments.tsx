import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading } from "../components/ui";
import { money } from "../types";

export default function Payments() {
  const summary = useAsync(() => api.getPaymentSummary());
  const invoices = useAsync(() => api.getInvoices());
  if (!summary) return <Loading />;

  return (
    <div className="grid-2">
      <div className="card panel">
        <div className="phead">
          <div><h4>Today's Revenue</h4><p>By payment method</p></div>
          <div style={{ fontSize: 26, fontWeight: 800, color: "var(--green)" }}>{money(summary.total)}</div>
        </div>
        {summary.methods.map((m) => (
          <div className="hist" key={m.method}>
            <span style={{ width: 26 }}>{m.icon}</span>
            <span className="hs">{m.method}</span>
            <span className="ha">{money(m.amount)}</span>
          </div>
        ))}
      </div>

      <div className="card panel">
        <div className="phead">
          <div><h4>Invoices</h4><p>Recent transactions</p></div>
          <button className="btn ghost">⤓ Export</button>
        </div>
        <div className="twrap">
          <table>
            <thead>
              <tr><th>#</th><th>Customer</th><th>Amount</th><th>Method</th><th></th></tr>
            </thead>
            <tbody>
              {(invoices ?? []).map((inv) => (
                <tr key={inv.id}>
                  <td>{inv.id}</td>
                  <td>{inv.customer}</td>
                  <td><b>{money(inv.amount)}</b></td>
                  <td>{inv.method}</td>
                  <td><a className="pos" href="#">PDF</a></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}
