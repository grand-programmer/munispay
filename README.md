# StatMunis

Laravel 13 va PHP 8.3 asosidagi Munis SOAP 1.1 billing xizmati. `1212-Марказий банк.pdf` hujjatining 3.2–3.4 bo‘limlari `1212` yetkazib beruvchi va `01` to‘lov turi uchun qo‘llanadi. SOAP amallari va XML turlari `GTK.wsdl` namunasidan olingan. `ГТК_ ОПИСАНИЕ (2).pdf` hujjati `1203` billingiga tegishli.

## Endpoint

- `GET /munis/munis?wsdl` WSDL’ni beradi. SOAP manzili `MUNIS_ENDPOINT_URL` orqali sozlanadi. [WSDL fayli](resources/wsdl/munis.wsdl)
- `POST /munis/munis` SOAP 1.1 `document/literal` so‘rovini qabul qiladi. Namespace `http://munis.ws.uz/`, `SOAPAction` qiymati bo‘sh.
- `getSubject` amali `APP_NUM` orqali arizani topadi, berilgan bo‘lsa `PINFL_INN`ni solishtiradi va ariza rekvizitlari bilan qoldiqni qaytaradi.
- `receivePayment` amali to‘lovni va ariza qoldig‘ini bir tranzaksiyada yozadi. Qisman to‘lov qabul qilinadi. Bir xil bank tranzaksiyasi takrorlanganda `11` kodi qaytadi. Ariza, summa va saqlangan rekvizitlar bir xil bo‘lsa, dastlabki `statement.id` ham qaytariladi.

## IBM Db2 sozlash

IBM i’dagi Db2’ga ulanish uchun PHP 8.3’da `pdo_odbc` kengaytmasini yoqing va PHP bilan bir xil bitlikdagi `IBM i Access ODBC Driver` drayverini o‘rnating.

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
```

`.env` faylida IBM Db2 ulanishini ko‘rsating.

```dotenv
DB_CONNECTION=db2
DB2_DSN="{IBM i Access ODBC Driver}"
DB2_SSL=true
DB_HOST=db2.example.internal
DB_DATABASE=
DB_SCHEMA=STATMUNIS
DB_USERNAME=
DB_PASSWORD=
```

`DB_SCHEMA`ga IBM i kutubxonasi nomini kiriting. Alohida RDB kerak bo‘lsa, uning nomini `DB_DATABASE`da ko‘rsating. IBM i Access host server portini drayver belgilaydi. `DB2_SSL=true` bilan odatda `9471`, `DB2_SSL=false` bilan `8471` ishlatiladi. `DB2_SSL=false` rejimida drayver parolni shifrlaydi. `DB_PORT` to‘g‘ridan-to‘g‘ri IBM CLI ulanishiga tegishli. `CMT=1` (read committed) ostida to‘lov jadvallari journaling bilan ishlashi kerak. [IBM i ODBC parametrlari](https://www.ibm.com/docs/en/i/7.6.0?topic=details-connection-string-keywords) · [IBM i host portlari](https://www.ibm.com/support/pages/tcpip-ports-required-ibm-i-access-and-related-functions)

Db2 SQL klientida `DB_SCHEMA`ga mos sxemani tanlang va [munis-db2.sql](database/schema/munis-db2.sql) faylini bajaring. Skript `STATPDF.APPLICATIONS.ID`ga bog‘langan `MUNIS_PAYMENTS` jadvalini yaratadi. Ilova hisobi `STATPDF.APPLICATIONS`, `STATPDF.APPLICATION_PRICE` va `STATPDF.APPLICATION_STATUS` jadvallarini o‘qiy olishi, `MUNIS_PAYMENTS` jadvalida `SELECT` va `INSERT` ruxsatiga ega bo‘lishi kerak.

```powershell
php artisan config:clear
php artisan munis:db-check
```

## Mahalliy ishga tushirish

OSPanel konfiguratsiyasi `statmunis.loc` domenini `public` katalogiga yo‘naltiradi. Mahalliy domen uchun WSDL manzili `http://statmunis.loc/munis/munis?wsdl`. Artisan serveridan foydalanish uchun `MUNIS_ENDPOINT_URL=http://127.0.0.1:8000/munis/munis` qilib, `php artisan serve` buyrug‘ini ishga tushiring.

Arizalar `STATPDF.APPLICATIONS.APPNUM` orqali topiladi. `PINFL_INN` berilsa, `PIN` yoki `TIN` bilan solishtiriladi. Raqam bir nechta arizaga tegishli bo‘lsa, so‘rovni aniq arizaga bog‘lash uchun identifikator kerak. Summa `STATPDF.APPLICATION_PRICE`dagi faol tariflardan hisoblanadi. To‘lov uchun `STATPDF.APPLICATION_STATUS`dagi faol `4` holati talab qilinadi. `PAYMENT_ID` to‘ldirilgan ariza to‘langan deb olinadi. Munis orqali qabul qilingan summalar `MUNIS_PAYMENTS`dan hisoblanadi.

Avtomatik testlar `pdo_sqlite` orqali vaqtinchalik SQLite bazasida ishlaydi.

```powershell
php artisan test
```

## Munis bilan ulash

1. `MUNIS_ENDPOINT_URL`ga Munis tarmog‘idan ochiladigan to‘liq HTTPS SOAP manzilini va `MUNIS_PAYEE_*`ga oluvchining MFO, hisob raqami, nomi va STIRini kiriting.
2. Munis bilan `amount.value` birligini tasdiqlang. `MUNIS_AMOUNT_UNIT=minor` butun tiyinni, `major` esa so‘mdagi summani qabul qiladi. `MUNIS_CURRENCY`ning boshlang‘ich qiymati `860`. To‘lovni takroriy yozishdan himoya uchun `sysinfo.bid` va `sysinfo.tid` juftligi ishlatiladi. Ushbu juftlik, qisman to‘lov qoidasi va takroriy so‘rovga `11` bilan javob qaytarish Munis sinovida tekshirilishi kerak.
3. Shlyuz Munis klientini kelishilgan usulda autentifikatsiya qilgach, PHP so‘roviga `MUNIS_CLIENT_VERIFIED=1` server parametrini qo‘ysin. `receivePayment` uchun shlyuz aynan Laravelga uzatilayotgan SOAP xabarining `dsign` imzosini tekshirib, so‘rovga `MUNIS_SIGNATURE_VERIFIED=1` parametrini ham qo‘ysin. Parametrlarni har bir so‘rovga tekshiruv natijasidan kelib chiqib qo‘yish va PHP backendga kirishni shlyuz orqali cheklash kerak. HTTP sarlavhalari bu parametrlar o‘rnida ishlatilmaydi. Taqdim etilgan materiallarda `dsign` algoritmi, imzolanadigan maydonlar va kalitlar berilmagan.
4. Munis sinov muhitida StatPDF arizasini qidirish, to‘lov va takroriy yetkazishni tekshiring.
