# النشر والتشغيل

## السيرفر

- خذ نسخة احتياطية من ملفات التطبيق وقاعدة البيانات عند ترقية تثبيت قائم. ارفع محتويات `server-wb/` بحيث يكون `index.php` في جذر مجلد التطبيق. انقل الملفات المخفية، ومنها قواعد `.htaccess`.
- احتفظ بملف `.env` وقاعدة البيانات عند الترقية. في التثبيت الجديد، أنشئ `.env` من المثال وأدخل بيانات MySQL أو MariaDB على الخادم فقط. يمكن إجراء فحص الترحيل باستخدام `php server-wb/bin/migrate.php` من جذر المستودع. مخطط `server-wb/database/schema.sql` لإنشاء قاعدة جديدة.
- افتح اللوحة عبر HTTPS وأكمل إنشاء حساب الإدارة بالمفتاح الموجود في إعدادات الخادم. اضبط رابط المصدر الحقيقي وقالب الرسالة والوجهات من اللوحة. عنوان `prices.example.com` مثال محجوز.
- مسارات التنزيل داخل اللوحة تتوقع الملفات `HA_WhatsApp_3.3.5_Win_x64.exe` و`HA_WA_Browser_Extension_v3.3.5.zip` داخل `server-wb/downloads/`. ابنِ EXE واضغط ملفات `server-wb/extension/` بحيث يكون `manifest.json` في جذر ZIP. تُوزّع الملفات التنفيذية خارج تاريخ Git.

## عميل Windows

```powershell
dotnet publish desktop-source/HA.Desktop.csproj -c Release -p:PublishProfile=WindowsX64 -o publish
```

يلزم .NET 8 SDK للبناء وMicrosoft Edge WebView2 Runtime للتشغيل. شغّل ملف EXE على Windows x64 وأدخل رابط خادم HTTPS ومفتاح الربط. استخدم أيقونة التطبيق في شريط النظام للوصول إلى النافذة أو إعداد التشغيل مع Windows.

يُفعّل التحديث التلقائي في بناء الإنتاج فقط عندما تضبط الخاصيتين `UpdateSignerSHA256` و`ReleaseFeedUrl`. استخدم شهادة توقيع كود موثوقة، ووقّع التنفيذية ثم احسب الحجم وSHA-256 للملف الموقّع. انشر `stable.json` والملف التنفيذي في مجلد `desktop-updates/` على مضيف HTTPS واحد. يحتوي البيان الحقول `appId` و`version` و`url` و`size` و`sha256`. معرّف التطبيق هو `com.haegypt.whatsapp-price-publisher` ويجب أن يطابق اسم الملف الصيغة `HA_WhatsApp_3.3.6_Win_x64.exe` عند إصدار 3.3.6.

## إضافة Edge أو Chrome

افتح `edge://extensions` أو `chrome://extensions`، وفعّل Developer mode ثم اختر **Load unpacked** وحدد `server-wb/extension/`. أدخل رابط لوحة التحكم ومفتاح الربط، وافتح جلسة واتساب الرسمية واعتمد التبويب والوجهات. اربط عاملًا واحدًا لكل حساب تشغيل.

## الاختبار

```bash
bash server-wb/tests/run-offline.sh
dotnet run --project qa/DesktopRelease.QA.csproj
```

لاختبار ملفات التنزيل بعد تجهيزها شغّل `php server-wb/tests/deployment.php --artifacts`. تحتاج اختبارات عزل الحسابات على قاعدة بيانات فعلية إلى قاعدة اختبار منفصلة. استخدم محادثة أو قناة معتمدة لاختبار الإرسال الحي.
