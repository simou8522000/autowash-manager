import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading, StatCard } from "../components/ui";

export default function WhatsApp() {
  const templates = useAsync(() => api.getWhatsAppTemplates());
  const stats = useAsync(() => api.getWhatsAppStats());
  if (!templates || !stats) return <Loading />;

  return (
    <>
      <div className="phead">
        <div>
          <div className="sect-title">WhatsApp Automation</div>
          <div className="sect-sub">Automated messages via n8n + WhatsApp</div>
        </div>
        <button className="btn primary">+ New Template</button>
      </div>

      <div className="card panel">
        {templates.map((t) => (
          <div className="wa-step" key={t.trigger}>
            <div className="dot">{t.emoji}</div>
            <div style={{ flex: 1 }}>
              <div className="wa-when">{t.when}</div>
              <div className="bubble">{t.message}</div>
            </div>
          </div>
        ))}
      </div>

      <div className="grid-4">
        <StatCard icon="📨" iconBg="var(--blue-bg)" value={stats.sent.toLocaleString()} label="Messages sent" />
        <StatCard icon="✅" iconBg="var(--green-bg)" value={`${stats.deliveryPct}%`} label="Delivery rate" />
        <StatCard icon="⭐" iconBg="var(--orange-bg)" value={`${stats.reviewPct}%`} label="Review rate" />
        <StatCard icon="🔁" iconBg="var(--purple-bg)" value={stats.reschedulesSaved} label="Reschedules saved" />
      </div>
    </>
  );
}
