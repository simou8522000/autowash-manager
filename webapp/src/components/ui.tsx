import type { ReactNode } from "react";
import type { BookingStatus } from "../types";

export function StatCard({
  icon,
  iconBg,
  value,
  label,
  delta,
}: {
  icon: ReactNode;
  iconBg: string;
  value: ReactNode;
  label: string;
  delta?: string;
}) {
  return (
    <div className="card kpi">
      <div className="top">
        <div className="ic" style={{ background: iconBg }}>
          {icon}
        </div>
        {delta && <span className="badge up">▲ {delta}</span>}
      </div>
      <div className="v">{value}</div>
      <div className="l">{label}</div>
    </div>
  );
}

const STATUS_LABEL: Record<BookingStatus, string> = {
  pending: "Pending",
  confirmed: "Confirmed",
  in_progress: "In Progress",
  completed: "Completed",
  cancelled: "Cancelled",
  no_show: "No Show",
};

export function StatusBadge({ status }: { status: BookingStatus }) {
  return <span className={`st ${status}`}>{STATUS_LABEL[status]}</span>;
}

const AVATAR_COLORS = ["#3b74ee", "#10b981", "#f59e0b", "#8b5cf6", "#14b8a6", "#ef4444"];

export function Avatar({ name, seed = 0 }: { name: string; seed?: number }) {
  const initials = name
    .split(" ")
    .map((p) => p[0])
    .slice(0, 2)
    .join("")
    .toUpperCase();
  const color = AVATAR_COLORS[(name.length + seed) % AVATAR_COLORS.length];
  return (
    <span className="av-sm" style={{ background: color }}>
      {initials}
    </span>
  );
}

export function Loading() {
  return <div className="loading">Loading…</div>;
}

export function Modal({
  title,
  onClose,
  children,
}: {
  title: string;
  onClose: () => void;
  children: ReactNode;
}) {
  return (
    <div className="modal-backdrop" onClick={onClose}>
      <div className="modal card" onClick={(e) => e.stopPropagation()}>
        <div className="modal-head">
          <h4>{title}</h4>
          <button className="modal-x" onClick={onClose} aria-label="Close">
            ✕
          </button>
        </div>
        {children}
      </div>
    </div>
  );
}

export function Stub({ title, emoji }: { title: string; emoji: string }) {
  return (
    <div className="card stub">
      <div className="big">{emoji}</div>
      <h3>{title}</h3>
      <p style={{ marginTop: 6 }}>
        This module is part of the roadmap — wired to the same API layer, ready to build next.
      </p>
    </div>
  );
}
