import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Avatar, Loading } from "../components/ui";

export default function Loyalty() {
  const members = useAsync(() => api.getLoyaltyMembers());
  const rules = useAsync(() => api.getLoyaltyRules());
  if (!members || !rules) return <Loading />;

  return (
    <div className="grid-2">
      <div className="card panel">
        <div className="phead"><div><h4>Loyalty Members</h4><p>Points balance</p></div></div>
        {members.map((m) => (
          <div className="loyal" key={m.id}>
            <Avatar name={m.name} />
            <div>
              <b>{m.name}</b>
              <div style={{ color: "var(--muted)", fontSize: 12 }}>{m.visits} visits</div>
            </div>
            <span className="pts num">{m.points} pts</span>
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
    </div>
  );
}
