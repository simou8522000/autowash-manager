import { Route, Routes } from "react-router-dom";
import Layout from "./components/Layout";
import { Stub } from "./components/ui";
import Bookings from "./pages/Bookings";
import Customers from "./pages/Customers";
import Dashboard from "./pages/Dashboard";
import Services from "./pages/Services";
import Vehicles from "./pages/Vehicles";

export default function App() {
  return (
    <Routes>
      <Route element={<Layout />}>
        <Route index element={<Dashboard />} />
        <Route path="bookings" element={<Bookings />} />
        <Route path="customers" element={<Customers />} />
        <Route path="vehicles" element={<Vehicles />} />
        <Route path="services" element={<Services />} />
        <Route path="employees" element={<Stub title="Employees" emoji="👨‍🔧" />} />
        <Route path="payments" element={<Stub title="Payments" emoji="💳" />} />
        <Route path="inventory" element={<Stub title="Inventory" emoji="📦" />} />
        <Route path="reports" element={<Stub title="Reports" emoji="📊" />} />
        <Route path="whatsapp" element={<Stub title="WhatsApp Automation" emoji="📱" />} />
        <Route path="loyalty" element={<Stub title="Loyalty" emoji="🎁" />} />
        <Route path="coupons" element={<Stub title="Coupons" emoji="🎟️" />} />
        <Route path="online" element={<Stub title="Online Booking" emoji="🌐" />} />
        <Route path="settings" element={<Stub title="Settings" emoji="⚙️" />} />
        <Route path="*" element={<Stub title="Page not found" emoji="🔍" />} />
      </Route>
    </Routes>
  );
}
