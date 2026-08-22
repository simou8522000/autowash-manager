import { useState } from "react";
import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading, Modal } from "../components/ui";
import { money, type DiscountType } from "../types";

export default function Coupons() {
  const [refresh, setRefresh] = useState(0);
  const coupons = useAsync(() => api.getCoupons(), [refresh]);
  const [adding, setAdding] = useState(false);
  if (!coupons) return <Loading />;

  return (
    <>
      <div className="phead">
        <div>
          <div className="sect-title">Coupons</div>
          <div className="sect-sub">Discount codes & their performance</div>
        </div>
        <button className="btn primary" onClick={() => setAdding(true)}>+ Create Coupon</button>
      </div>
      {adding && (
        <CreateCouponModal
          onClose={() => setAdding(false)}
          onSaved={() => {
            setAdding(false);
            setRefresh((n) => n + 1);
          }}
        />
      )}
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

function CreateCouponModal({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const [code, setCode] = useState("");
  const [discountType, setDiscountType] = useState<DiscountType>("percent");
  const [value, setValue] = useState("");
  const [startsAt, setStartsAt] = useState("");
  const [endsAt, setEndsAt] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit() {
    if (!code.trim() || !value.trim()) {
      setError("Code and value are required.");
      return;
    }
    if (startsAt && endsAt && endsAt < startsAt) {
      setError("The end date must not be before the start date.");
      return;
    }
    setSaving(true);
    setError(null);
    try {
      await api.createCoupon({
        code: code.trim().toUpperCase(),
        discountType,
        value: Number(value),
        startsAt: startsAt || undefined,
        endsAt: endsAt || undefined,
      });
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : "Could not save.");
      setSaving(false);
    }
  }

  return (
    <Modal title="Create Coupon" onClose={onClose}>
      <div className="field"><label>Code</label><input value={code} onChange={(e) => setCode(e.target.value)} placeholder="SUMMER20" /></div>
      <div className="field">
        <label>Discount type</label>
        <select value={discountType} onChange={(e) => setDiscountType(e.target.value as DiscountType)}>
          <option value="percent">Percentage (%)</option>
          <option value="fixed">Fixed amount (€)</option>
        </select>
      </div>
      <div className="field">
        <label>{discountType === "percent" ? "Percentage off" : "Amount off (€)"}</label>
        <input value={value} onChange={(e) => setValue(e.target.value)} placeholder={discountType === "percent" ? "20" : "10"} inputMode="numeric" />
      </div>
      <div className="field"><label>Starts (optional)</label><input type="date" value={startsAt} onChange={(e) => setStartsAt(e.target.value)} /></div>
      <div className="field"><label>Ends (optional)</label><input type="date" value={endsAt} onChange={(e) => setEndsAt(e.target.value)} /></div>
      {error && <div className="note" style={{ background: "var(--red-bg)", borderColor: "color-mix(in srgb, var(--red) 30%, transparent)" }}>⚠️ {error}</div>}
      <div className="actions">
        <button className="btn ghost" onClick={onClose} disabled={saving}>Cancel</button>
        <button className="btn primary" onClick={submit} disabled={saving}>{saving ? "Saving…" : "Create Coupon"}</button>
      </div>
    </Modal>
  );
}
