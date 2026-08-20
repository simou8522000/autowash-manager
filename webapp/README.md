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
    └── *.tsx                 ✅ كل الأقسام الـ14 مبنية وتقرأ من طبقة الـ API
```

## الأقسام (كلها منجزة ✅)

Dashboard · Bookings (قائمة + تقويم) · Customers (+ملف) · Vehicles (+ملف) ·
Services · Employees (+أداء) · Payments (+فواتير) · Inventory (تنبيه نقص) ·
Reports · WhatsApp Automation · Loyalty · Coupons · Online Booking · Settings.

جميعها تقرأ عبر `ApiClient` (mock الآن، REST لاحقاً). الخطوة التالية: **عمليات
الكتابة** (إنشاء/تعديل) ونقاط REST على جهة ووردبريس.

## الخطوة التالية على جهة ووردبريس

أضف نقاط REST التالية إلى إضافة `autowash-manager` تحت النطاق `autowash/v1`
(انظر `docs/webapp-integration.md`)، ثم بدّل `VITE_API_MODE=rest`.
