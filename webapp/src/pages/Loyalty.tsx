import { useState } from "react";
import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Avatar, Loading, Modal } from "../components/ui";
import type { LoyaltyMember } from "../types";

export default function Loyalty() {
  const [refresh, setRefresh] = useState(0);
  const members = useAsync(() => api.getLoyaltyMembers(), [refresh]);
  const rules = useAsync(() => api.getLoyaltyRules());
  const [active, setActive] = useState<{ member: LoyaltyMember; mode: "earn" | "redeem" } | null>(null);
  if (!members || !rules) return <Loading />;

  return (
    <div className="grid-2">
      <div className="card panel">
        <div className="phead"><div><h4>Loyalty Members</h4><p>Points balance</p></div></div>
        {members.map((m) => (
          <div className="loyal" key={m.id}>
            <Avatar name={m.name} />
            <div style={{ flex: 1 }}>
              <b>{m.name}</b>
              <div style={{ color: "var(--muted)", fontSize: 12 }}>{m.visits} visits</div>
            </div>
            <span className="pts num" style={{ marginRight: 8 }}>{m.points} pts</span>
            <div style={{ display: "flex", gap: 6 }}>
              <button className="btn ghost" style={{ padding: "4px 10px" }} onClick={() => setActive({ member: m, mode: "earn" })}>+ Earn</button>
              <button className="btn ghost" style={{ padding: "4px 10px" }} onClick={() => setActive({ member: m, mode: "redeem" })}>− Redeem</button>
            </div>
          </div>
        ))}
      </div>
      <div className="card panel">
        <div className="phead"><div><h4>Loyalty Rules</h4><p>How points are earned & redeemed</p></div></div>
        <div className="kv"><span className="k">Earn rate</span><span className="v">{rules.earnRate}</span></div>
        <div className="kv"><span className="k">Redemption</span><span className="v">{rules.redemption}</span></div>
        <div className="kv"><span className="k">Punch card</span><span className="v">{rules.punchCard}</span></div>
        <div className="kv"><span className="k">Points expiry</span><span className="v">{rules.expiry}</span></div>
        <div className="note" style={{ marginTop: 14, background: "var(--purple-bg)", borderColor: "color-mix(in srgb, var(--purple) 30%, transparent)" }}>
          🎁 Loyalty increases repeat visits — enabled on Pro plan.
        </div>
      </div>

      {active && (
        <PointsModal
          member={active.member}
          mode={active.mode}
          onClose={() => setActive(null)}
          onSaved={() => {
            setActive(null);
            setRefresh((n) => n + 1);
          }}
        />
      )}
    </div>
  );
}

function PointsModal({
  member,
  mode,
  onClose,
  onSaved,
}: {
  member: LoyaltyMember;
  mode: "earn" | "redeem";
  onClose: () => void;
  onSaved: () => void;
}) {
  const [points, setPoints] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit() {
    const n = Number(points);
    if (!points.trim() || n <= 0) {
      setError("Enter a positive amount of points.");
      return;
    }
    if (mode === "redeem" && n > member.points) {
      setError(`Cannot redeem more than the balance (${member.points} pts).`);
      return;
    }
    setSaving(true);
    setError(null);
    try {
      if (mode === "earn") await api.earnLoyaltyPoints(member.id, n);
      else await api.redeemLoyaltyPoints(member.id, n);
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : "Could not save.");
      setSaving(false);
    }
  }

  return (
    <Modal title={`${mode === "earn" ? "Earn" : "Redeem"} points — ${member.name}`} onClose={onClose}>
      <div style={{ color: "var(--muted)", fontSize: 13, marginBottom: 10 }}>Current balance: <b>{member.points} pts</b></div>
      <div className="field"><label>Points to {mode}</label><input value={points} onChange={(e) => setPoints(e.target.value)} placeholder="100" inputMode="numeric" /></div>
      {error && <div className="note" style={{ background: "var(--red-bg)", borderColor: "color-mix(in srgb, var(--red) 30%, transparent)" }}>⚠️ {error}</div>}
      <div className="actions">
        <button className="btn ghost" onClick={onClose} disabled={saving}>Cancel</button>
        <button className="btn primary" onClick={submit} disabled={saving}>{saving ? "Saving…" : mode === "earn" ? "Add Points" : "Redeem Points"}</button>
      </div>
    </Modal>
  );
}
