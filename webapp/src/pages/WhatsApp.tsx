import { useState } from "react";
import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading, Modal, StatCard } from "../components/ui";

export default function WhatsApp() {
  const [refresh, setRefresh] = useState(0);
  const templates = useAsync(() => api.getWhatsAppTemplates(), [refresh]);
  const stats = useAsync(() => api.getWhatsAppStats());
  const [adding, setAdding] = useState(false);
  if (!templates || !stats) return <Loading />;

  return (
    <>
      <div className="phead">
        <div>
          <div className="sect-title">WhatsApp Automation</div>
          <div className="sect-sub">Automated messages via n8n + WhatsApp</div>
        </div>
        <button className="btn primary" onClick={() => setAdding(true)}>+ New Template</button>
      </div>

      {adding && (
        <NewTemplateModal
          onClose={() => setAdding(false)}
          onSaved={() => {
            setAdding(false);
            setRefresh((n) => n + 1);
          }}
        />
      )}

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

function NewTemplateModal({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const [when, setWhen] = useState("");
  const [emoji, setEmoji] = useState("💬");
  const [message, setMessage] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit() {
    if (!when.trim() || !message.trim()) {
      setError("Trigger and message are required.");
      return;
    }
    setSaving(true);
    setError(null);
    try {
      await api.createWhatsAppTemplate({
        trigger: when.trim(),
        when: when.trim(),
        emoji: emoji.trim() || "💬",
        message: message.trim(),
      });
      onSaved();
    } catch (e) {
      setError(e instanceof Error ? e.message : "Could not save.");
      setSaving(false);
    }
  }

  return (
    <Modal title="New WhatsApp Template" onClose={onClose}>
      <div className="field"><label>Trigger / When</label><input value={when} onChange={(e) => setWhen(e.target.value)} placeholder="On booking confirmed" /></div>
      <div className="field"><label>Emoji</label><input value={emoji} onChange={(e) => setEmoji(e.target.value)} placeholder="✅" /></div>
      <div className="field"><label>Message</label><input value={message} onChange={(e) => setMessage(e.target.value)} placeholder="Hello {name}, your appointment is confirmed! 🚗" /></div>
      {error && <div className="note" style={{ background: "var(--red-bg)", borderColor: "color-mix(in srgb, var(--red) 30%, transparent)" }}>⚠️ {error}</div>}
      <div className="actions">
        <button className="btn ghost" onClick={onClose} disabled={saving}>Cancel</button>
        <button className="btn primary" onClick={submit} disabled={saving}>{saving ? "Saving…" : "Save Template"}</button>
      </div>
    </Modal>
  );
}
