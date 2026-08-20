import { useState } from "react";
import { NavLink, Outlet, useLocation } from "react-router-dom";

interface NavItem {
  to: string;
  label: string;
  title: string;
  subtitle: string;
  icon: JSX.Element;
  tag?: string;
}

const I = (d: JSX.Element) => (
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2}>
    {d}
  </svg>
);

export const NAV: NavItem[] = [
  { to: "/", label: "Dashboard", title: "Dashboard", subtitle: "Overview of your car wash today", icon: I(<><rect x="3" y="3" width="7" height="9" rx="1" /><rect x="14" y="3" width="7" height="5" rx="1" /><rect x="14" y="12" width="7" height="9" rx="1" /><rect x="3" y="16" width="7" height="5" rx="1" /></>) },
  { to: "/bookings", label: "Bookings", title: "Bookings", subtitle: "Manage all appointments", icon: I(<><rect x="3" y="4" width="18" height="17" rx="2" /><path d="M3 9h18M8 2v4M16 2v4" /></>) },
  { to: "/customers", label: "Customers", title: "Customers", subtitle: "Your customer CRM", icon: I(<><circle cx="9" cy="8" r="3.2" /><path d="M3 20a6 6 0 0 1 12 0" /><path d="M16 6a3 3 0 0 1 0 6" /></>) },
  { to: "/vehicles", label: "Vehicles", title: "Vehicles", subtitle: "Vehicle profiles & service history", icon: I(<><path d="M5 13l1.5-4.5A2 2 0 0 1 8.4 7h7.2a2 2 0 0 1 1.9 1.5L19 13" /><path d="M3 13h18v4H3z" /><circle cx="7.5" cy="17.5" r="1.5" /><circle cx="16.5" cy="17.5" r="1.5" /></>) },
  { to: "/services", label: "Services", title: "Services", subtitle: "Wash packages & pricing", icon: I(<><path d="M3 21v-4l11-11 4 4L7 21z" /><path d="M13 6l4 4" /></>) },
  { to: "/employees", label: "Employees", title: "Employees", subtitle: "Team, attendance & performance", icon: I(<><circle cx="12" cy="7" r="3.5" /><path d="M5 21a7 7 0 0 1 14 0" /></>) },
  { to: "/payments", label: "Payments", title: "Payments", subtitle: "Revenue, methods & invoices", icon: I(<><rect x="2" y="5" width="20" height="14" rx="2" /><path d="M2 10h20" /></>) },
  { to: "/inventory", label: "Inventory", title: "Inventory", subtitle: "Consumables & stock alerts", icon: I(<><path d="M21 8l-9-5-9 5 9 5 9-5z" /><path d="M3 8v8l9 5 9-5V8" /></>) },
  { to: "/reports", label: "Reports", title: "Reports", subtitle: "Business insights", icon: I(<><path d="M3 3v18h18" /><path d="M7 14l4-4 3 3 5-6" /></>) },
  { to: "/whatsapp", label: "WhatsApp", title: "WhatsApp Automation", subtitle: "Automated customer messaging", tag: "AUTO", icon: I(<path d="M21 15a2 2 0 0 1-2 2H8l-5 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />) },
  { to: "/loyalty", label: "Loyalty", title: "Loyalty", subtitle: "Points & rewards", icon: I(<path d="M12 2l3 6.5 7 .6-5.3 4.6 1.6 6.9L12 17.8 5.7 20.6l1.6-6.9L2 9.1l7-.6z" />) },
  { to: "/coupons", label: "Coupons", title: "Coupons", subtitle: "Discount codes", icon: I(<><path d="M3 9a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2 2 2 0 0 0 0 4 2 2 0 0 1-2 2H5a2 2 0 0 1-2-2 2 2 0 0 0 0-4z" /><path d="M15 7v10" /></>) },
  { to: "/online", label: "Online Booking", title: "Online Booking", subtitle: "Public booking experience", icon: I(<><circle cx="12" cy="12" r="9" /><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18" /></>) },
  { to: "/settings", label: "Settings", title: "Settings", subtitle: "Configure your business", icon: I(<><circle cx="12" cy="12" r="3.2" /><path d="M19 12a7 7 0 0 0-.1-1.3l2-1.5-2-3.4-2.3 1a7 7 0 0 0-2.3-1.3L13.6 2h-3.2l-.4 2.5A7 7 0 0 0 7.7 5.8l-2.3-1-2 3.4 2 1.5A7 7 0 0 0 5.3 12c0 .4 0 .9.1 1.3l-2 1.5 2 3.4 2.3-1a7 7 0 0 0 2.3 1.3l.4 2.5h3.2l.4-2.5a7 7 0 0 0 2.3-1.3l2.3 1 2-3.4-2-1.5c.1-.4.1-.9.1-1.3z" /></>) },
];

export default function Layout() {
  const [open, setOpen] = useState(false);
  const location = useLocation();
  const current = NAV.find((n) => n.to === location.pathname) ?? NAV[0];

  return (
    <div className="app">
      <aside className={`sidebar${open ? " open" : ""}`}>
        <div className="brand">
          <div className="logo">
            <svg viewBox="0 0 24 24" width={21} fill="none" stroke="currentColor" strokeWidth={2}>
              <path d="M5 13l1.5-4.5A2 2 0 0 1 8.4 7h7.2a2 2 0 0 1 1.9 1.5L19 13" />
              <path d="M3 13h18v4a1 1 0 0 1-1 1h-1a1 1 0 0 1-1-1H6a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z" />
            </svg>
          </div>
          <div>
            <h1>SparkleWash</h1>
            <span>Car Wash SaaS</span>
          </div>
        </div>
        <nav className="nav">
          {NAV.map((n) => (
            <NavLink
              key={n.to}
              to={n.to}
              end={n.to === "/"}
              className={({ isActive }) => (isActive ? "active" : "")}
              onClick={() => setOpen(false)}
            >
              {n.icon}
              {n.label}
              {n.tag && <span className="tag">{n.tag}</span>}
            </NavLink>
          ))}
        </nav>
        <div className="side-foot">
          <div className="av">S</div>
          <div>
            <b>Sami · Owner</b>
            <small>Downtown Branch</small>
          </div>
        </div>
      </aside>

      <div className="main">
        <header className="topbar">
          <div className="menu-toggle" onClick={() => setOpen((o) => !o)}>
            <svg viewBox="0 0 24 24" width={18} fill="none" stroke="currentColor" strokeWidth={2}>
              <path d="M3 6h18M3 12h18M3 18h18" />
            </svg>
          </div>
          <div className="titles">
            <h2>{current.title}</h2>
            <p>{current.subtitle}</p>
          </div>
          <div className="search">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2}>
              <circle cx="11" cy="11" r="7" />
              <path d="M21 21l-4-4" />
            </svg>
            <input placeholder="Search…" />
          </div>
          <button className="icon-btn">
            <span className="dot" />
            <svg viewBox="0 0 24 24" width={18} fill="none" stroke="currentColor" strokeWidth={2}>
              <path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9" />
              <path d="M13.7 21a2 2 0 0 1-3.4 0" />
            </svg>
          </button>
          <div className="who">
            <span className="av">S</span>
            <svg viewBox="0 0 24 24" width={14} fill="none" stroke="currentColor" strokeWidth={2}>
              <path d="M6 9l6 6 6-6" />
            </svg>
          </div>
        </header>

        <main className="content">
          <Outlet />
        </main>
      </div>
    </div>
  );
}
