import { useState } from "react";
import { api } from "../api/client";
import { useAsync } from "../api/useAsync";
import { Loading, StatCard } from "../components/ui";
import { money, type RevenueRange } from "../types";

const RANGES: RevenueRange[] = ["today", "week", "month", "year"];
const MARK: Record<string, string> = {
  completed: "✅",
  in_progress: "⏳",
  cancelled: "❌",
  confirmed: "✅",
  pending: "⏳",
  no_show: "❌",
};

export default function Dashboard() {
  const [range, setRange] = useState<RevenueRange>("today");
  const summary = useAsync(() => api.getDashboardSummary());
  const schedule = useAsync(() => api.getSchedule());
  const revenue = useAsync(() => api.getRevenue(range), [range]);

  if (!summary) return <Loading />;

  return (
    <>
      <div className="kpis">
        <StatCard icon="💰" iconBg="var(--green-bg)" value={money(summary.todayRevenue)} label="Today's Revenue" delta="18%" />
        <StatCard icon="🚗" iconBg="var(--blue-bg)" value={summary.carsToday} label="Cars Today" delta="9%" />
        <StatCard icon="📅" iconBg="var(--sky-bg)" value={summary.bookingsToday} label="Bookings Today" delta="6%" />
        <StatCard icon="⏳" iconBg="var(--orange-bg)" value={summary.pendingBookings} label="Pending Bookings" />
      </div>
      <div className="grid-4">
        <StatCard icon="👥" iconBg="var(--purple-bg)" value={summary.newCustomers} label="New Customers" />
        <StatCard icon="⭐" iconBg="var(--orange-bg)" value={summary.averageRating} label="Average Rating" />
        <StatCard icon="💳" iconBg="var(--teal-bg)" value={money(summary.averageTicket)} label="Average Ticket" />
        <StatCard icon="🔁" iconBg="var(--pink-bg)" value={`${summary.returningRate}%`} label="Returning Rate" />
      </div>

      <div className="grid-2">
        <div className="card panel">
          <div className="phead">
            <div>
              <h4>Revenue Chart</h4>
              <p>Performance over time</p>
            </div>
            <div className="seg">
              {RANGES.map((r) => (
                <button key={r} className={r === range ? "on" : ""} onClick={() => setRange(r)}>
                  {r[0].toUpperCase() + r.slice(1)}
                </button>
              ))}
            </div>
          </div>
          <div className="chart">
            {(revenue ?? []).map((p) => (
              <div className="bar" key={p.label}>
                <div className="col" style={{ height: `${p.value}%` }} />
                <div className="bl">{p.label}</div>
              </div>
            ))}
          </div>
        </div>

        <div className="card panel">
          <div className="phead">
            <div>
              <h4>Today's Schedule</h4>
              <p>{schedule?.length ?? 0} appointments</p>
            </div>
          </div>
          {(schedule ?? []).map((s) => (
            <div className="sch" key={s.time}>
              <span className="time">{s.time}</span>
              <div>
                <div className="who2">{s.customer}</div>
                <div className="svc">{s.service}</div>
              </div>
              <span className="mk">{MARK[s.status] ?? "•"}</span>
            </div>
          ))}
        </div>
      </div>
    </>
  );
}
