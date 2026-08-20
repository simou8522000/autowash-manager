# SparkleWash — Car Wash SaaS (Web App)

واجهة إدارة حديثة لنظام إدارة المغاسل، مبنية بـ **React + Vite + TypeScript**.
هذه هي الطبقة الأمامية (frontend) التي تحوّل النموذج التصميمي إلى **تطبيق ويب حقيقي**.

A real React web application for the car‑wash management system — the front end
that turns the design prototype into a working app.

## لماذا هذه البنية؟ (WordPress الآن، SaaS لاحقاً)

الواجهة تعتمد فقط على **طبقة API مجرّدة** (`src/api/client.ts` — واجهة `ApiClient`)،
ولا تعرف من أين تأتي البيانات. هذا يجعلها **قابلة للترحيل**:

| الوضع | مصدر البيانات | الاستخدام |
|-------|----------------|-----------|
| `mock` (افتراضي) | بيانات في الذاكرة | تشغيل فوري بلا backend |
| `rest` | WordPress REST API لإضافة `autowash-manager` | التطبيق الحقيقي على ووردبريس |
| (لاحقاً) | backend مستقل multi‑tenant | التحوّل إلى SaaS دون إعادة كتابة الواجهة |

التبديل بمجرّد متغيّر بيئة واحد — **لا تتغيّر أي صفحة**:

```bash
VITE_API_MODE=rest   # بدل mock
```

## التشغيل

```bash
cd webapp
npm install
npm run dev        # خادم تطوير على http://localhost:5173  (بيانات mock)
npm run build      # فحص الأنواع + بناء إنتاجي في dist/
npm run preview    # معاينة نسخة الإنتاج
```

> افتراضياً يعمل بوضع `mock` بلا حاجة لأي خادم. انسخ `.env.example` إلى `.env`
> وبدّل إلى `rest` عند ربطه بووردبريس.

## البنية

```
webapp/src/
├── main.tsx / App.tsx        # نقطة الدخول + التوجيه (react-router)
├── index.css                 # نظام التصميم (ألوان، وضع ليلي/نهاري، مكوّنات)
├── types.ts                  # أنواع النطاق (تطابق JSON للـ REST)
├── api/
│   ├── client.ts             # واجهة ApiClient + تطبيق mock + تطبيق REST
│   ├── mock.ts               # بيانات تجريبية
│   └── useAsync.ts           # hook لتحميل البيانات
├── components/
│   ├── Layout.tsx            # الشريط الجانبي + الشريط العلوي + القائمة
│   └── ui.tsx                # StatCard، StatusBadge، Avatar…
└── pages/
    ├── Dashboard.tsx         ✅ مكتملة (KPIs + رسم بياني + جدول اليوم)
    ├── Bookings.tsx          ✅ مكتملة (قائمة + عرض تقويم)
    ├── Customers.tsx         ✅ مكتملة (قائمة + ملف العميل)
    ├── Vehicles.tsx          ✅ مكتملة
    ├── Services.tsx          ✅ مكتملة
    └── (بقية الأقسام)         🚧 مهيّأة في التوجيه، تُبنى تِباعاً
```

## الأقسام المنجزة والقادمة

- ✅ **Dashboard, Bookings, Customers, Vehicles, Services** — مبنية وتقرأ من طبقة الـ API.
- 🚧 **Employees, Payments, Inventory, Reports, WhatsApp, Loyalty, Coupons, Online Booking, Settings** — الصفحات مربوطة في التوجيه (شاشات مبدئية)، وتُبنى بالكامل في التكرارات القادمة.

## الخطوة التالية على جهة ووردبريس

أضف نقاط REST التالية إلى إضافة `autowash-manager` تحت النطاق `autowash/v1`
(انظر `docs/webapp-integration.md`)، ثم بدّل `VITE_API_MODE=rest`.
