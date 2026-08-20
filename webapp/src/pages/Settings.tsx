import { useState } from "react";

function Toggle({ label, initial = true }: { label: string; initial?: boolean }) {
  const [on, setOn] = useState(initial);
  return (
    <div className="toggle">
      <span>{label}</span>
      <button className={`sw${on ? "" : " off"}`} aria-pressed={on} aria-label={label} onClick={() => setOn((v) => !v)} />
    </div>
  );
}

export default function Settings() {
  return (
    <div className="settings-grid">
      <div className="card panel">
        <div className="phead"><h4>Business</h4></div>
        <div className="field"><label>Business Name</label><input defaultValue="SparkleWash Downtown" /></div>
        <div className="field"><label>Address</label><input defaultValue="123 Main St, Istanbul" /></div>
        <div className="field"><label>Phone</label><input defaultValue="+90 5xx xxx xx" /></div>
        <div className="field"><label>Opening Hours</label><input defaultValue="08:00 – 20:00 (Mon–Sat)" /></div>
      </div>

      <div className="card panel">
        <div className="phead"><h4>Booking</h4></div>
        <div className="field"><label>Minimum notice</label>
          <select defaultValue="2 hours"><option>1 hour</option><option>2 hours</option><option>24 hours</option></select>
        </div>
        <div className="field"><label>Buffer time between bookings</label>
          <select defaultValue="15 min"><option>10 min</option><option>15 min</option><option>30 min</option></select>
        </div>
        <div className="field"><label>Max bookings / hour</label><input defaultValue="4" /></div>
        <Toggle label="Allow online cancellation" />
      </div>

      <div className="card panel">
        <div className="phead"><h4>WhatsApp</h4></div>
        <div className="field"><label>WhatsApp number</label><input defaultValue="+90 5xx xxx xx" /></div>
        <Toggle label="Booking confirmation" />
        <Toggle label="24h reminder" />
        <Toggle label="2h reminder" initial={false} />
        <Toggle label="Review request" />
      </div>

      <div className="card panel">
        <div className="phead"><h4>Payments & Team</h4></div>
        <Toggle label="Cash" />
        <Toggle label="Card" />
        <Toggle label="Online payment" />
        <div className="field" style={{ marginTop: 12 }}><label>Roles & Permissions</label>
          <select defaultValue="Owner (full access)">
            <option>Owner (full access)</option><option>Manager</option><option>Front desk</option><option>Washer</option>
          </select>
        </div>
      </div>
    </div>
  );
}
