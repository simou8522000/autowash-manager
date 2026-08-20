import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading } from "../components/ui";
import { money } from "../types";

export default function Coupons() {
  const coupons = useAsync(() => api.getCoupons());
  if (!coupons) return <Loading />;

  return (
    <>
      <div className="phead">
        <div>
          <div className="sect-title">Coupons</div>
          <div className="sect-sub">Discount codes & their performance</div>
        </div>
        <button className="btn primary">+ Create Coupon</button>
      </div>
      <div className="grid-3">
        {coupons.map((c) => (
          <div className="coupon" key={c.code}>
            <div className="code">{c.code}</div>
            <div className="off">{c.discount}</div>
            <div style={{ color: "var(--muted)", fontSize: 12 }}>{c.validity}</div>
            <div style={{ display: "flex", justifyContent: "space-between", marginTop: 6, fontSize: 12 }}>
              <span>Used <b>{c.uses}×</b></span>
              <span className="pos">{money(c.revenue)} rev.</span>
            </div>
          </div>
        ))}
      </div>
    </>
  );
}
