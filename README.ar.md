# HA WhatsApp Price Publisher | نظام نشر تحديثات الأسعار

[![Windows x64 build](https://github.com/AhmedFarouk/ha-whatsapp-price-publisher/actions/workflows/windows-build.yml/badge.svg)](https://github.com/AhmedFarouk/ha-whatsapp-price-publisher/actions/workflows/windows-build.yml)

**PHP Native MVC · MySQL/MariaDB · .NET 8 · WinForms · WebView2 · Browser Extension**

نظام ذاتي الاستضافة يراقب أسعار المعادن والعملات من مصدر JSON عبر HTTPS، ويحوّل تغيرات الأسعار المطابقة لسياسة النشر إلى تحديثات واتساب عبر جلسة WhatsApp Web مرتبطة ووجهات معتمدة.

**النسخة:** 3.3.7، وظائف السيرفر HF5، بروتوكول العميل 334، مخطط قاعدة البيانات 4. يظل تطبيق Windows والإضافة من بناء HF4 مع تحديث السيرفر HF5.

[English](README.md) · [النشر](docs/DEPLOYMENT.md) · [التشغيل](docs/OPERATIONS.md) · [المصدر والبطاقات](docs/SOURCE-CARDS.md) · [الأمان](SECURITY.md)

## الوظائف

- تعديل رابط مصدر JSON واختيار الحقول الرقمية دون تثبيت قيم الأسعار أو أسماء الحقول داخل قالب الرسالة.
- لوحة بطاقات ديناميكية (حتى 24 بطاقة)، مع تحديد مسار القيمة والاسم والوحدة واسم يدوي اختياري.
- تحديد القيم المراقبة وتوليد قالب الرسالة من البطاقات ومراجعته قبل الحفظ.
- التحقق من حداثة البيانات وتوافرها، وفاصل النشر وسياسة التغيير والإعدادات لكل حساب.
- إدارة وجهات معتمدة، طابور، حجز المهمة، تحقق الوجهة وإذن الخادم قبل الإرسال، وسياسة إعادة المحاولة.
- عامل Windows x64 باستخدام WebView2 أو إضافة Edge/Chrome، وتشخيص الاتصال والمصدر والسجل.
- دعم تحديث العميل عبر بيان إصدار وتوقيع موثوق للملف التنفيذي بعد التهيئة.

النظام ليس واجهة WhatsApp Business API رسمية؛ يعتمد على جلسة WhatsApp Web المصرح بها وعلى استمرار دعم واجهتها. استخدم وجهات معتمدة وجمهورًا موافقًا، والتزم بالشروط والقوانين، وتجنب الرسائل غير المرغوبة. ظهور رسالة صادرة في العامل لا يضمن وصولها إلى كل متابع.

## المكونات

| المسار | الدور |
| --- | --- |
| [server-wb](server-wb/) | لوحة PHP، واجهات العامل، المصدر والطابور وقاعدة البيانات |
| [desktop-source](desktop-source/) | عميل Windows x64 بـ .NET 8 وWinForms وWebView2 |
| [server-wb/extension](server-wb/extension/) | إضافة Manifest V3 لـ Edge وChrome |
| [server-wb/shared](server-wb/shared/) | منطق العامل المشترك |
| [qa](qa/) و[server-wb/tests](server-wb/tests/) | اختبارات بناء العميل والانحدار المحلي |

مسار العمل: مصدر JSON ← اختيار الحقول والتحقق ← سياسة تغير السعر ← إنشاء مهمة ← عامل مرتبط ← تأكيد الوجهة وإذن الخادم ← محاولة إرسال ← دليل الحالة.

عند غياب قراءة حديثة أو صالحة تتوقف المهام التلقائية حسب السياسة. النتيجة غير المؤكدة بعد محاولة الإرسال لا تُرسل مجددًا تلقائيًا؛ يمكن للتحديثات الجديدة أن تستمر.

## التثبيت والبدء

1. انشر محتويات `server-wb/` على Apache مع PHP 8.1+ وPDO MySQL وcURL وmbstring وقاعدة MySQL/MariaDB، واستخدم HTTPS.
2. انسخ `.env.example` إلى `.env` داخل بيئة خاصة وأدخل إعدادات القاعدة ومفتاح الإعداد. حافظ على بيانات التثبيت عند الترقية وشغّل مراجعة الترحيل الموثقة.
3. أنشئ المدير، أدخل رابط المصدر الفعلي، اقرأ الحقول واضبط البطاقات والقيم المراقبة وأنشئ قالبًا ثم راجعه واحفظه.
4. أضف وجهة اختبار واعتمدها واربط Windows أو الإضافة؛ عامل واحد لكل حساب.
5. اختبر الإرسال وحداثة البيانات والحالات غير المؤكدة قبل تفعيل النشر التلقائي.

بناء تطبيق Windows باستخدام .NET 8 SDK:

```powershell
dotnet publish desktop-source/HA.Desktop.csproj -c Release -p:PublishProfile=WindowsX64 -o publish
```

يلزم WebView2 Runtime للتشغيل. تُوزّع التنفيذيات خارجيًا عن تاريخ Git؛ يتطلب التحديث التلقائي تهيئة بيان التحديث والتوقيع بشهادة موثوقة. لا تعطل حماية النظام. راجع [دليل النشر](docs/DEPLOYMENT.md).

## المصدر والقوالب

يستخدم النظام JSON Pointer مثل `/metals/gold/prices/average_sell`. مثال تنسيق قالب: `{{/metals/gold/prices/average_sell|round:2}}`. يجب ربط الحقول بالمصدر الفعلي. المعاينة لا تحفظ الرابط ولا ترسل رسالة؛ يجب مراجعة القالب وحفظه. لا تنشر قيمة مفقودة أو حقلًا خاصًا.

راجع [دليل المصدر HF5](docs/SOURCE-CARDS.md) و[تشخيص الطابور](docs/OPERATIONS.md).

## الاختبارات

```sh
bash server-wb/tests/run-offline.sh
dotnet run --project qa/DesktopRelease.QA.csproj
```

يوجد Workflow لبناء Windows في Actions. نجاح البناء والاختبارات المحلية لا يثبت الإرسال الحي أو توافق جلسة واتساب أو عزل الحسابات على قاعدة فعلية. اختبر بوجهة مصرح بها وقاعدة معزولة.

## الخصوصية والترخيص

لا تنشر ملف .env أو مفاتيح الربط أو بيانات الجلسة أو الوجهات أو الرسائل أو السجلات. المستودع عام للعرض ولم يعتمد المالك ترخيصًا مفتوح المصدر.

## مشروعات HA المرتبطة

[HA Metals](https://github.com/AhmedFarouk/ha-metals) · [HA Metals Accounts](https://github.com/AhmedFarouk/ha-metals-accounts) · [HA HR](https://github.com/AhmedFarouk/hr)
