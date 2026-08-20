# عدّاد التسبيح — Tasbeeh Counter (Android)

تطبيق أندرويد لعدّ التسبيح والأذكار، بتصميم يحاكي عدّاد التسبيح اليدوي (شاشة LCD وزر ضغط كبير)،
مبني بلغة **Kotlin** و **Jetpack Compose**.

An Android dhikr/tasbeeh counter styled after a physical hand tally counter (LCD
display + big press button), built with **Kotlin** and **Jetpack Compose**.

## المزايا / Features

- 🔢 **عدّاد بشاشة LCD** برسم seven-segment حقيقي، والعدّ يُحفظ تلقائياً بين الجلسات.
- 📳 **اهتزاز** عند كل تسبيحة (قابل للتفعيل/الإيقاف).
- 🌙 **الوضع الليلي/النهاري** بلمسة زر.
- ⭐ **أذكار مفضّلة جاهزة**: سبحان الله، الحمد لله، الله أكبر، لا إله إلا الله، أستغفر الله — مع أهداف (33 / 99 / 100…).
- 🎯 **هدف قابل للضبط** مع تنبيه (اهتزاز + رسالة) عند اكتمال كل جولة.
- 💾 **حفظ الأذكار** (SAVE) وقائمة **"أذكاري"** (MY DHIKRS) لإعادة تحميل أي ذكر ومتابعته أو حذفه.
- 🌐 **دعم العربية والإنجليزية** مع اتجاه RTL.

## البنية / Architecture

نمط MVVM بسيط:

```
app/src/main/java/com/tasbeeh/counter/
├── MainActivity.kt              # الشاشة الرئيسية + التنقّل + الاهتزاز
├── TasbeehApp.kt                # Application (قاعدة البيانات + الإعدادات)
├── data/
│   ├── Dhikr.kt                 # Room entity
│   ├── DhikrDao.kt              # Room DAO
│   ├── AppDatabase.kt           # Room database
│   └── SettingsRepository.kt    # DataStore (الإعدادات + العدّ الحالي)
├── viewmodel/
│   └── TasbeehViewModel.kt      # المنطق والحالة
└── ui/
    ├── TasbeehScreen.kt         # شاشة العدّاد
    ├── MyDhikrsScreen.kt        # قائمة الأذكار المحفوظة
    ├── components/              # مكوّنات (الجهاز، الشاشة، الأزرار، الحوارات)
    └── theme/                   # الألوان والخطوط والثيم
```

- **التخزين**: Room للأذكار المحفوظة، DataStore للإعدادات والعدّ الحالي.
- **الحالة**: `StateFlow` من الـ ViewModel، تُجمع في Compose عبر `collectAsStateWithLifecycle`.

## البناء / Building

يتطلب Android Studio (Koala أو أحدث) أو Android SDK مع JDK 17+.

```bash
cd android
./gradlew assembleDebug      # ينتج app/build/outputs/apk/debug/app-debug.apk
```

> ملاحظة: أنشئ ملف `local.properties` يحوي مسار الـ SDK (يتم تلقائياً عند فتح المشروع في Android Studio):
> `sdk.dir=/path/to/Android/sdk`

### الإعدادات / Config

| العنصر | القيمة |
|--------|--------|
| Language | Kotlin |
| UI | Jetpack Compose (Material 3) |
| minSdk | 24 (Android 7.0) |
| targetSdk / compileSdk | 34 |
| AGP | 8.5.2 |
| Kotlin | 1.9.24 |

> ⚠️ لم يُبنَ التطبيق داخل بيئة التطوير السحابية لأن مستودع Google Maven
> (`dl.google.com`) محجوب بسياسة الشبكة هناك؛ البناء يتم على جهازك حيث تتوفر
> اعتماديات AndroidX / Compose.
