import { Route, Routes } from "react-router-dom";
import Layout from "./components/Layout";
import { Stub } from "./components/ui";
import Bookings from "./pages/Bookings";
import Coupons from "./pages/Coupons";
import Customers from "./pages/Customers";
import Dashboard from "./pages/Dashboard";
import Employees from "./pages/Employees";
import Inventory from "./pages/Inventory";
import Loyalty from "./pages/Loyalty";
import Online from "./pages/Online";
import Payments from "./pages/Payments";
import Reports from "./pages/Reports";
import Services from "./pages/Services";
import Settings from "./pages/Settings";
import Vehicles from "./pages/Vehicles";
import WhatsApp from "./pages/WhatsApp";

export default function App() {
  return (
    <Routes>
      <Route element={<Layout />}>
        <Route index element={<Dashboard />} />
        <Route path="bookings" element={<Bookings />} />
        <Route path="customers" element={<Customers />} />
        <Route path="vehicles" element={<Vehicles />} />
        <Route path="services" element={<Services />} />
        <Route path="employees" element={<Employees />} />
        <Route path="payments" element={<Payments />} />
        <Route path="inventory" element={<Inventory />} />
        <Route path="reports" element={<Reports />} />
        <Route path="whatsapp" element={<WhatsApp />} />
        <Route path="loyalty" element={<Loyalty />} />
        <Route path="coupons" element={<Coupons />} />
        <Route path="online" element={<Online />} />
        <Route path="settings" element={<Settings />} />
        <Route path="*" element={<Stub title="Page not found" emoji="🔍" />} />
      </Route>
    </Routes>
  );
}
