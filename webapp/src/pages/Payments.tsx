import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading } from "../components/ui";
import { money, type Invoice } from "../types";

function downloadCsv(filename: string, rows: Invoice[]) {
  const header = ["Invoice", "Customer", "Amount", "Method"];
  const body = rows.map((r) => [r.id, r.customer, String(r.amount), r.method]);
  const csv = [header, ...body]
    .map((cols) => cols.map((c) => `"${String(c).replace(/"/g, '""')}"`).join(","))
    .join("\n");
  const blob = new Blob([csv], { type: "text/csv;charset=utf-8" });
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
}

export default function Payments() {
  const summary = useAsync(() => api.getPaymentSummary());
  const invoices = useAsync(() => api.getInvoices());
  if (!summary) return <Loading />;

  const rows = invoices ?? [];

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
          <button className="btn ghost" disabled={!rows.length} onClick={() => downloadCsv("invoices.csv", rows)}>⤓ Export</button>
        </div>
        <div className="twrap">
          <table>
            <thead>
              <tr><th>#</th><th>Customer</th><th>Amount</th><th>Method</th><th></th></tr>
            </thead>
            <tbody>
              {rows.map((inv) => (
                <tr key={inv.id}>
                  <td>{inv.id}</td>
                  <td>{inv.customer}</td>
                  <td><b>{money(inv.amount)}</b></td>
                  <td>{inv.method}</td>
                  <td>
                    <button
                      className="pos"
                      style={{ background: "none", border: 0, cursor: "pointer", padding: 0, font: "inherit" }}
                      onClick={() => downloadCsv(`invoice-${inv.id.replace(/[^\w]/g, "")}.csv`, [inv])}
                    >
                      CSV
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}
