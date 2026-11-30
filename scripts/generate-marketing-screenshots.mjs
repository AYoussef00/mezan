/**
 * Generates polished demo UI screenshots for the marketing landing showcase.
 * Demo data only — not connected to live tenant data.
 */
import { chromium } from 'playwright';
import { mkdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const outDir = path.resolve(__dirname, '../public/marketing/screenshots');
const htmlPath = path.join(outDir, '_render.html');

const screens = [
  { id: 'dashboard', label: 'لوحة التحكم', file: 'dashboard.png' },
  { id: 'journal', label: 'دفتر اليومية', file: 'journal.png' },
  { id: 'invoices', label: 'الفواتير', file: 'invoices.png' },
  { id: 'reports', label: 'التقارير المالية', file: 'reports.png' },
  { id: 'customers', label: 'العملاء', file: 'customers.png' },
  { id: 'purchases', label: 'المشتريات', file: 'purchases.png' },
];

const html = `<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<style>
  @font-face {
    font-family: 'IBM Plex Sans Arabic';
    src: local('IBM Plex Sans Arabic'), local('Tahoma');
  }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body {
    font-family: 'IBM Plex Sans Arabic', Tahoma, sans-serif;
    background: #e8eef2;
    color: #1a2b3c;
  }
  .screen {
    width: 1280px;
    height: 800px;
    display: none;
    background: #f4f7f8;
    overflow: hidden;
  }
  .screen.active { display: flex; }
  .sidebar {
    width: 220px;
    background: #1e2f42;
    color: #e8eef2;
    padding: 20px 14px;
    display: flex;
    flex-direction: column;
    gap: 6px;
    flex-shrink: 0;
  }
  .brand {
    display: flex; align-items: center; gap: 10px;
    margin-bottom: 22px; padding: 0 8px;
  }
  .brand-mark {
    width: 36px; height: 36px; border-radius: 10px;
    background: #2a9d8f; color: #fff;
    display: grid; place-items: center;
    font-weight: 800; font-size: 16px;
  }
  .brand strong { display: block; font-size: 15px; }
  .brand span { font-size: 11px; opacity: .55; }
  .nav-item {
    display: flex; align-items: center; gap: 10px;
    padding: 10px 12px; border-radius: 10px;
    font-size: 13px; color: rgba(255,255,255,.62);
  }
  .nav-item.active {
    background: rgba(255,255,255,.1);
    color: #e9c46a; font-weight: 700;
  }
  .dot {
    width: 8px; height: 8px; border-radius: 2px;
    background: currentColor; opacity: .7;
  }
  .main { flex: 1; min-width: 0; display: flex; flex-direction: column; }
  .topbar {
    height: 64px; border-bottom: 1px solid #e2e8ed;
    background: #fff; display: flex; align-items: center;
    justify-content: space-between; padding: 0 28px;
  }
  .topbar h1 { font-size: 18px; font-weight: 800; color: #1e2f42; }
  .topbar p { font-size: 12px; color: #6b7c8c; margin-top: 2px; }
  .top-actions { display: flex; align-items: center; gap: 10px; }
  .search {
    border: 1px solid #e2e8ed; border-radius: 10px;
    padding: 8px 14px; font-size: 12px; color: #6b7c8c;
    background: #f8fafb; min-width: 220px;
  }
  .avatar {
    width: 34px; height: 34px; border-radius: 999px;
    background: #e9c46a33; color: #1e2f42;
    display: grid; place-items: center; font-weight: 800; font-size: 13px;
  }
  .content { padding: 22px 28px; flex: 1; overflow: hidden; }
  .kpis { display: grid; grid-template-columns: repeat(4, 1fr); gap: 14px; margin-bottom: 16px; }
  .kpi {
    background: #fff; border: 1px solid #e2e8ed; border-radius: 14px;
    padding: 16px 18px;
  }
  .kpi .l { font-size: 12px; color: #6b7c8c; }
  .kpi .v { font-size: 22px; font-weight: 800; margin-top: 8px; color: #1e2f42; }
  .kpi .d { font-size: 12px; margin-top: 6px; font-weight: 700; }
  .up { color: #2a9d8f; } .down { color: #c9a227; }
  .grid-2 { display: grid; grid-template-columns: 1.4fr 1fr; gap: 14px; }
  .card {
    background: #fff; border: 1px solid #e2e8ed; border-radius: 14px;
    padding: 16px 18px; overflow: hidden;
  }
  .card-h {
    display: flex; justify-content: space-between; align-items: center;
    margin-bottom: 12px;
  }
  .card-h h2 { font-size: 14px; font-weight: 800; }
  .card-h span { font-size: 11px; color: #6b7c8c; }
  table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
  th {
    text-align: right; font-size: 11px; color: #6b7c8c;
    font-weight: 700; padding: 0 0 10px; border-bottom: 1px solid #eef2f5;
  }
  td {
    padding: 11px 0; border-bottom: 1px solid #f1f4f7;
    vertical-align: middle;
  }
  tr:last-child td { border-bottom: 0; }
  .muted { color: #6b7c8c; }
  .mono { direction: ltr; unicode-bidi: plaintext; font-variant-numeric: tabular-nums; }
  .pill {
    display: inline-flex; align-items: center; justify-content: center;
    padding: 3px 10px; border-radius: 999px; font-size: 11px; font-weight: 700;
  }
  .pill.paid { background: #e6f6f3; color: #1f7a6e; }
  .pill.due { background: #fff4d6; color: #8a6a10; }
  .pill.late { background: #fde8e8; color: #b42318; }
  .pill.draft { background: #eef2f5; color: #526273; }
  .pill.open { background: #e8f0fe; color: #1d4f91; }
  .bars {
    display: flex; align-items: flex-end; gap: 10px;
    height: 160px; padding-top: 10px;
  }
  .bar-col { flex: 1; display: flex; flex-direction: column; align-items: center; gap: 6px; height: 100%; justify-content: flex-end; }
  .bar-stack { width: 100%; display: flex; flex-direction: column; justify-content: flex-end; gap: 3px; height: 140px; }
  .bar-in { background: #2a9d8f; border-radius: 6px 6px 2px 2px; }
  .bar-out { background: #e9c46a; border-radius: 6px 6px 2px 2px; opacity: .85; }
  .bar-col label { font-size: 10px; color: #6b7c8c; }
  .legend { display: flex; gap: 14px; font-size: 11px; color: #6b7c8c; }
  .legend i { display: inline-block; width: 8px; height: 8px; border-radius: 2px; margin-left: 5px; }
  .line {
    display: flex; justify-content: space-between; align-items: center;
    padding: 10px 0; border-bottom: 1px solid #f1f4f7; font-size: 13px;
  }
  .line:last-child { border-bottom: 0; }
  .line.bold { font-weight: 800; border-top: 1px solid #e2e8ed; margin-top: 4px; padding-top: 12px; }
  .meter { height: 6px; background: #eef2f5; border-radius: 99px; margin-top: 7px; overflow: hidden; }
  .meter > span { display: block; height: 100%; border-radius: 99px; background: #2a9d8f; }
  .meter.gold > span { background: #e9c46a; }
  .donut-wrap { display: grid; place-items: center; height: 100%; text-align: center; }
  .donut {
    width: 170px; height: 170px; border-radius: 50%;
    background: conic-gradient(#2a9d8f 0 42%, #e9c46a 42% 80%, #d7e0e7 80% 100%);
    display: grid; place-items: center;
  }
  .donut::before {
    content: ''; width: 105px; height: 105px; border-radius: 50%; background: #fff;
  }
  .donut-label { margin-top: -115px; position: relative; z-index: 1; }
  .donut-label strong { display: block; font-size: 28px; color: #1e2f42; }
  .donut-label span { font-size: 12px; color: #6b7c8c; }
  .toolbar {
    display: flex; justify-content: space-between; align-items: center;
    margin-bottom: 14px; gap: 12px;
  }
  .btn {
    background: #2a9d8f; color: #fff; border: 0; border-radius: 10px;
    padding: 9px 14px; font-size: 12px; font-weight: 700;
  }
  .btn.ghost {
    background: #fff; color: #1e2f42; border: 1px solid #e2e8ed;
  }
  .filters { display: flex; gap: 8px; }
  .chip {
    border: 1px solid #e2e8ed; background: #fff; border-radius: 999px;
    padding: 7px 12px; font-size: 12px; color: #526273;
  }
  .chip.on { border-color: #2a9d8f55; background: #e6f6f3; color: #1f7a6e; font-weight: 700; }
  .total-row {
    background: #e6f6f3; color: #1f7a6e; font-weight: 800;
  }
  .total-row td { padding: 12px 0; }
  .amt { font-weight: 700; white-space: nowrap; }
</style>
</head>
<body>

<!-- DASHBOARD -->
<section class="screen active" id="dashboard">
  <aside class="sidebar">
    <div class="brand"><div class="brand-mark">م</div><div><strong>ميزان</strong><span>شركة الأفق التجارية</span></div></div>
    <div class="nav-item active"><span class="dot"></span>لوحة التحكم</div>
    <div class="nav-item"><span class="dot"></span>دفتر اليومية</div>
    <div class="nav-item"><span class="dot"></span>الفواتير</div>
    <div class="nav-item"><span class="dot"></span>المبيعات</div>
    <div class="nav-item"><span class="dot"></span>المشتريات</div>
    <div class="nav-item"><span class="dot"></span>التقارير</div>
    <div class="nav-item"><span class="dot"></span>الإعدادات</div>
  </aside>
  <div class="main">
    <div class="topbar">
      <div><h1>لوحة التحكم</h1><p>نظرة سريعة على أداء المنشأة · أغسطس 2026</p></div>
      <div class="top-actions"><div class="search">ابحث عن فاتورة أو قيد…</div><div class="avatar">ع</div></div>
    </div>
    <div class="content">
      <div class="kpis">
        <div class="kpi"><div class="l">إجمالي الإيرادات</div><div class="v">1,284,500 ر.س</div><div class="d up">+12.4% عن الشهر السابق</div></div>
        <div class="kpi"><div class="l">المصروفات</div><div class="v">742,180 ر.س</div><div class="d down">+4.1% عن الشهر السابق</div></div>
        <div class="kpi"><div class="l">صافي الربح</div><div class="v">542,320 ر.س</div><div class="d up">+18.2% عن الشهر السابق</div></div>
        <div class="kpi"><div class="l">مستحقات قائمة</div><div class="v">109,400 ر.س</div><div class="d down">12 فاتورة مفتوحة</div></div>
      </div>
      <div class="grid-2">
        <div class="card">
          <div class="card-h"><h2>التدفقات النقدية</h2><div class="legend"><span><i style="background:#2a9d8f"></i>داخل</span><span><i style="background:#e9c46a"></i>خارج</span></div></div>
          <div class="bars">
            ${[['يناير',70,40],['فبراير',55,35],['مارس',80,48],['أبريل',62,42],['مايو',90,50],['يونيو',75,45],['يوليو',85,52],['أغسطس',95,55]].map(([m,a,b]) => `
              <div class="bar-col"><div class="bar-stack"><div class="bar-out" style="height:${b}%"></div><div class="bar-in" style="height:${a}%"></div></div><label>${m}</label></div>`).join('')}
          </div>
        </div>
        <div class="card">
          <div class="card-h"><h2>آخر العمليات</h2><span>اليوم</span></div>
          <table>
            <tbody>
              <tr><td>تحويل من مؤسسة الأفق</td><td class="amt up mono">+18,450</td></tr>
              <tr><td>إيجار المستودع</td><td class="amt down mono">−9,500</td></tr>
              <tr><td>دفعة من رواسي للمقاولات</td><td class="amt up mono">+21,000</td></tr>
              <tr><td>رواتب شهر أغسطس</td><td class="amt down mono">−64,200</td></tr>
              <tr><td>تحصيل INV-2041</td><td class="amt up mono">+12,800</td></tr>
            </tbody>
          </table>
        </div>
      </div>
      <div class="card" style="margin-top:14px">
        <div class="card-h"><h2>فواتير تحتاج متابعة</h2><span>إجمالي المستحق: <strong>55,250 ر.س</strong></span></div>
        <table>
          <thead><tr><th>الرقم</th><th>العميل</th><th>الاستحقاق</th><th>المبلغ</th><th>الحالة</th></tr></thead>
          <tbody>
            <tr><td class="mono muted">INV-2048</td><td>مؤسسة الأفق التجارية</td><td>12 أغسطس</td><td class="amt">18,450 ر.س</td><td><span class="pill paid">مدفوعة</span></td></tr>
            <tr><td class="mono muted">INV-2047</td><td>شركة رواسي للمقاولات</td><td>18 أغسطس</td><td class="amt">42,300 ر.س</td><td><span class="pill due">مستحقة</span></td></tr>
            <tr><td class="mono muted">INV-2045</td><td>متاجر الواحة</td><td>02 أغسطس</td><td class="amt">12,950 ر.س</td><td><span class="pill late">متأخرة</span></td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</section>

<!-- JOURNAL -->
<section class="screen" id="journal">
  <aside class="sidebar">
    <div class="brand"><div class="brand-mark">م</div><div><strong>ميزان</strong><span>شركة الأفق التجارية</span></div></div>
    <div class="nav-item"><span class="dot"></span>لوحة التحكم</div>
    <div class="nav-item active"><span class="dot"></span>دفتر اليومية</div>
    <div class="nav-item"><span class="dot"></span>الفواتير</div>
    <div class="nav-item"><span class="dot"></span>المبيعات</div>
    <div class="nav-item"><span class="dot"></span>المشتريات</div>
    <div class="nav-item"><span class="dot"></span>التقارير</div>
    <div class="nav-item"><span class="dot"></span>الإعدادات</div>
  </aside>
  <div class="main">
    <div class="topbar">
      <div><h1>دفتر اليومية العامة</h1><p>قيود أغسطس 2026 · مرتبة حسب التاريخ</p></div>
      <div class="top-actions"><button class="btn">+ قيد جديد</button><div class="avatar">ع</div></div>
    </div>
    <div class="content">
      <div class="toolbar">
        <div class="filters">
          <span class="chip on">كل القيود</span>
          <span class="chip">مبيعات</span>
          <span class="chip">مشتريات</span>
          <span class="chip">مصروفات</span>
        </div>
        <button class="btn ghost">تصدير Excel</button>
      </div>
      <div class="card" style="padding:0">
        <table style="font-size:13px">
          <thead>
            <tr style="background:#f8fafb">
              <th style="padding:14px 18px">التاريخ</th>
              <th>رقم القيد</th>
              <th>الحساب</th>
              <th>البيان</th>
              <th>مدين</th>
              <th>دائن</th>
            </tr>
          </thead>
          <tbody>
            <tr><td style="padding-right:18px" class="muted">12/08</td><td class="mono muted">JE-1082</td><td>النقدية في البنك</td><td class="muted">تحصيل فاتورة INV-2041</td><td class="amt mono">18,450</td><td class="muted">—</td></tr>
            <tr><td style="padding-right:18px" class="muted">12/08</td><td class="mono muted">JE-1082</td><td>العملاء – مؤسسة الأفق</td><td class="muted">تحصيل فاتورة INV-2041</td><td class="muted">—</td><td class="amt mono">18,450</td></tr>
            <tr><td style="padding-right:18px" class="muted">11/08</td><td class="mono muted">JE-1081</td><td>مصروف الإيجار</td><td class="muted">إيجار المستودع – أغسطس</td><td class="amt mono">9,500</td><td class="muted">—</td></tr>
            <tr><td style="padding-right:18px" class="muted">11/08</td><td class="mono muted">JE-1081</td><td>النقدية في البنك</td><td class="muted">إيجار المستودع – أغسطس</td><td class="muted">—</td><td class="amt mono">9,500</td></tr>
            <tr><td style="padding-right:18px" class="muted">10/08</td><td class="mono muted">JE-1080</td><td>المشتريات</td><td class="muted">توريد مواد – شركة البناء</td><td class="amt mono">26,800</td><td class="muted">—</td></tr>
            <tr><td style="padding-right:18px" class="muted">10/08</td><td class="mono muted">JE-1080</td><td>ضريبة القيمة المضافة – مدخلات</td><td class="muted">توريد مواد – شركة البناء</td><td class="amt mono">4,020</td><td class="muted">—</td></tr>
            <tr><td style="padding-right:18px" class="muted">10/08</td><td class="mono muted">JE-1080</td><td>الموردون</td><td class="muted">توريد مواد – شركة البناء</td><td class="muted">—</td><td class="amt mono">30,820</td></tr>
            <tr><td style="padding-right:18px" class="muted">09/08</td><td class="mono muted">JE-1079</td><td>العملاء – رواسي</td><td class="muted">فاتورة مبيعات INV-2047</td><td class="amt mono">42,300</td><td class="muted">—</td></tr>
            <tr><td style="padding-right:18px" class="muted">09/08</td><td class="mono muted">JE-1079</td><td>إيرادات المبيعات</td><td class="muted">فاتورة مبيعات INV-2047</td><td class="muted">—</td><td class="amt mono">36,783</td></tr>
            <tr><td style="padding-right:18px" class="muted">09/08</td><td class="mono muted">JE-1079</td><td>ضريبة القيمة المضافة – مخرجات</td><td class="muted">فاتورة مبيعات INV-2047</td><td class="muted">—</td><td class="amt mono">5,517</td></tr>
            <tr class="total-row"><td style="padding-right:18px" colspan="4">الإجمالي · القيود متوازنة ✓</td><td class="amt mono">101,070</td><td class="amt mono">101,070</td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</section>

<!-- INVOICES -->
<section class="screen" id="invoices">
  <aside class="sidebar">
    <div class="brand"><div class="brand-mark">م</div><div><strong>ميزان</strong><span>شركة الأفق التجارية</span></div></div>
    <div class="nav-item"><span class="dot"></span>لوحة التحكم</div>
    <div class="nav-item"><span class="dot"></span>دفتر اليومية</div>
    <div class="nav-item active"><span class="dot"></span>الفواتير</div>
    <div class="nav-item"><span class="dot"></span>المبيعات</div>
    <div class="nav-item"><span class="dot"></span>المشتريات</div>
    <div class="nav-item"><span class="dot"></span>التقارير</div>
    <div class="nav-item"><span class="dot"></span>الإعدادات</div>
  </aside>
  <div class="main">
    <div class="topbar">
      <div><h1>فواتير المبيعات</h1><p>تابع المدفوع والمستحق والمتأخر من مكان واحد</p></div>
      <div class="top-actions"><button class="btn">+ فاتورة جديدة</button><div class="avatar">ع</div></div>
    </div>
    <div class="content">
      <div class="kpis" style="grid-template-columns:repeat(3,1fr)">
        <div class="kpi"><div class="l">مدفوعة</div><div class="v">284,300 ر.س</div><div class="d up">18 فاتورة</div></div>
        <div class="kpi"><div class="l">مستحقة</div><div class="v">96,450 ر.س</div><div class="d down">7 فواتير</div></div>
        <div class="kpi"><div class="l">متأخرة</div><div class="v">12,950 ر.س</div><div class="d down">فاتورة واحدة</div></div>
      </div>
      <div class="toolbar">
        <div class="filters">
          <span class="chip on">الكل</span>
          <span class="chip">مدفوعة</span>
          <span class="chip">مستحقة</span>
          <span class="chip">متأخرة</span>
          <span class="chip">مسودة</span>
        </div>
        <div class="search">بحث برقم الفاتورة أو العميل…</div>
      </div>
      <div class="card" style="padding:0">
        <table style="font-size:13px">
          <thead>
            <tr style="background:#f8fafb">
              <th style="padding:14px 18px">الرقم</th>
              <th>العميل</th>
              <th>تاريخ الإصدار</th>
              <th>الاستحقاق</th>
              <th>المبلغ</th>
              <th>الحالة</th>
            </tr>
          </thead>
          <tbody>
            <tr><td style="padding-right:18px" class="mono muted">INV-2048</td><td>مؤسسة الأفق التجارية</td><td class="muted">01 أغسطس</td><td class="muted">12 أغسطس</td><td class="amt">18,450 ر.س</td><td><span class="pill paid">مدفوعة</span></td></tr>
            <tr><td style="padding-right:18px" class="mono muted">INV-2047</td><td>شركة رواسي للمقاولات</td><td class="muted">03 أغسطس</td><td class="muted">18 أغسطس</td><td class="amt">42,300 ر.س</td><td><span class="pill due">مستحقة</span></td></tr>
            <tr><td style="padding-right:18px" class="mono muted">INV-2046</td><td>مكتب نخبة الخبراء</td><td class="muted">05 أغسطس</td><td class="muted">20 أغسطس</td><td class="amt">7,800 ر.س</td><td><span class="pill paid">مدفوعة</span></td></tr>
            <tr><td style="padding-right:18px" class="mono muted">INV-2045</td><td>متاجر الواحة</td><td class="muted">28 يوليو</td><td class="muted">02 أغسطس</td><td class="amt">12,950 ر.س</td><td><span class="pill late">متأخرة</span></td></tr>
            <tr><td style="padding-right:18px" class="mono muted">INV-2044</td><td>مجموعة النخيل</td><td class="muted">22 يوليو</td><td class="muted">05 أغسطس</td><td class="amt">31,200 ر.س</td><td><span class="pill paid">مدفوعة</span></td></tr>
            <tr><td style="padding-right:18px" class="mono muted">INV-2043</td><td>مؤسسة سماء التقنية</td><td class="muted">20 يوليو</td><td class="muted">10 أغسطس</td><td class="amt">9,750 ر.س</td><td><span class="pill due">مستحقة</span></td></tr>
            <tr><td style="padding-right:18px" class="mono muted">INV-2042</td><td>شركة البناء الحديث</td><td class="muted">18 يوليو</td><td class="muted">01 أغسطس</td><td class="amt">54,600 ر.س</td><td><span class="pill paid">مدفوعة</span></td></tr>
            <tr><td style="padding-right:18px" class="mono muted">INV-2041</td><td>مكتب الرؤية للاستشارات</td><td class="muted">15 يوليو</td><td class="muted">30 يوليو</td><td class="amt">6,400 ر.س</td><td><span class="pill draft">مسودة</span></td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</section>

<!-- REPORTS -->
<section class="screen" id="reports">
  <aside class="sidebar">
    <div class="brand"><div class="brand-mark">م</div><div><strong>ميزان</strong><span>شركة الأفق التجارية</span></div></div>
    <div class="nav-item"><span class="dot"></span>لوحة التحكم</div>
    <div class="nav-item"><span class="dot"></span>دفتر اليومية</div>
    <div class="nav-item"><span class="dot"></span>الفواتير</div>
    <div class="nav-item"><span class="dot"></span>المبيعات</div>
    <div class="nav-item"><span class="dot"></span>المشتريات</div>
    <div class="nav-item active"><span class="dot"></span>التقارير</div>
    <div class="nav-item"><span class="dot"></span>الإعدادات</div>
  </aside>
  <div class="main">
    <div class="topbar">
      <div><h1>قائمة الدخل</h1><p>الربع الثالث 2026 · مقارنة بالفترة السابقة</p></div>
      <div class="top-actions"><button class="btn ghost">تصدير PDF</button><div class="avatar">ع</div></div>
    </div>
    <div class="content">
      <div class="grid-2">
        <div class="card">
          <div class="card-h"><h2>ملخص قائمة الدخل</h2><span>يوليو – سبتمبر 2026</span></div>
          <div class="line"><span>الإيرادات التشغيلية</span><span class="amt mono">1,284,500</span></div>
          <div class="meter"><span style="width:100%"></span></div>
          <div class="line"><span class="muted">تكلفة المبيعات</span><span class="amt down mono">−486,200</span></div>
          <div class="meter gold"><span style="width:38%"></span></div>
          <div class="line bold"><span>مجمل الربح</span><span class="amt mono">798,300</span></div>
          <div class="meter"><span style="width:62%"></span></div>
          <div class="line"><span class="muted">المصروفات الإدارية</span><span class="amt down mono">−255,980</span></div>
          <div class="meter gold"><span style="width:20%"></span></div>
          <div class="line bold" style="color:#1f7a6e"><span>صافي الربح</span><span class="amt mono">542,320</span></div>
          <div class="meter"><span style="width:42%"></span></div>
        </div>
        <div class="card">
          <div class="card-h"><h2>توزيع النتائج</h2><span>هامش صافي 42%</span></div>
          <div class="donut-wrap">
            <div class="donut"></div>
            <div class="donut-label"><strong>42%</strong><span>هامش الربح الصافي</span></div>
          </div>
          <div style="display:flex;justify-content:center;gap:18px;margin-top:18px;font-size:12px;color:#6b7c8c">
            <span><i style="display:inline-block;width:8px;height:8px;border-radius:2px;background:#2a9d8f;margin-left:5px"></i>صافي الربح</span>
            <span><i style="display:inline-block;width:8px;height:8px;border-radius:2px;background:#e9c46a;margin-left:5px"></i>تكلفة ومصروف</span>
            <span><i style="display:inline-block;width:8px;height:8px;border-radius:2px;background:#d7e0e7;margin-left:5px"></i>أخرى</span>
          </div>
        </div>
      </div>
      <div class="card" style="margin-top:14px;padding:0">
        <table style="font-size:13px">
          <thead>
            <tr style="background:#f8fafb">
              <th style="padding:14px 18px">البند</th>
              <th>الربع الحالي</th>
              <th>الربع السابق</th>
              <th>التغيّر</th>
            </tr>
          </thead>
          <tbody>
            <tr><td style="padding-right:18px">الإيرادات</td><td class="amt mono">1,284,500</td><td class="muted mono">1,142,800</td><td class="up amt">+12.4%</td></tr>
            <tr><td style="padding-right:18px">تكلفة المبيعات</td><td class="amt mono">486,200</td><td class="muted mono">451,100</td><td class="down amt">+7.8%</td></tr>
            <tr><td style="padding-right:18px">المصروفات التشغيلية</td><td class="amt mono">255,980</td><td class="muted mono">246,300</td><td class="down amt">+3.9%</td></tr>
            <tr><td style="padding-right:18px">صافي الربح</td><td class="amt mono">542,320</td><td class="muted mono">458,900</td><td class="up amt">+18.2%</td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</section>

<!-- CUSTOMERS -->
<section class="screen" id="customers">
  <aside class="sidebar">
    <div class="brand"><div class="brand-mark">م</div><div><strong>ميزان</strong><span>شركة الأفق التجارية</span></div></div>
    <div class="nav-item"><span class="dot"></span>لوحة التحكم</div>
    <div class="nav-item"><span class="dot"></span>دفتر اليومية</div>
    <div class="nav-item"><span class="dot"></span>الفواتير</div>
    <div class="nav-item active"><span class="dot"></span>المبيعات</div>
    <div class="nav-item"><span class="dot"></span>المشتريات</div>
    <div class="nav-item"><span class="dot"></span>التقارير</div>
    <div class="nav-item"><span class="dot"></span>الإعدادات</div>
  </aside>
  <div class="main">
    <div class="topbar">
      <div><h1>العملاء</h1><p>أرصدة العملاء وأعمار الديون · بيانات عرض تجريبية</p></div>
      <div class="top-actions"><button class="btn">+ عميل جديد</button><div class="avatar">ع</div></div>
    </div>
    <div class="content">
      <div class="kpis">
        <div class="kpi"><div class="l">عدد العملاء</div><div class="v">48</div><div class="d up">+3 هذا الشهر</div></div>
        <div class="kpi"><div class="l">إجمالي المستحق</div><div class="v">109,400 ر.س</div><div class="d down">12 فاتورة مفتوحة</div></div>
        <div class="kpi"><div class="l">محصّل هذا الشهر</div><div class="v">186,750 ر.س</div><div class="d up">+9.5%</div></div>
        <div class="kpi"><div class="l">متأخر أكثر من 30 يوم</div><div class="v">12,950 ر.س</div><div class="d down">عميل واحد</div></div>
      </div>
      <div class="card" style="padding:0">
        <table style="font-size:13px">
          <thead>
            <tr style="background:#f8fafb">
              <th style="padding:14px 18px">العميل</th>
              <th>الرقم الضريبي</th>
              <th>الرصيد</th>
              <th>آخر فاتورة</th>
              <th>الحالة</th>
            </tr>
          </thead>
          <tbody>
            <tr><td style="padding-right:18px"><strong>مؤسسة الأفق التجارية</strong><div class="muted" style="font-size:11px;margin-top:2px">الرياض</div></td><td class="mono muted">300012345600003</td><td class="amt">18,450 ر.س</td><td class="muted mono">INV-2048</td><td><span class="pill open">نشط</span></td></tr>
            <tr><td style="padding-right:18px"><strong>شركة رواسي للمقاولات</strong><div class="muted" style="font-size:11px;margin-top:2px">جدة</div></td><td class="mono muted">300098765400003</td><td class="amt">42,300 ر.س</td><td class="muted mono">INV-2047</td><td><span class="pill due">مستحق</span></td></tr>
            <tr><td style="padding-right:18px"><strong>مكتب نخبة الخبراء</strong><div class="muted" style="font-size:11px;margin-top:2px">الدمام</div></td><td class="mono muted">300055512300003</td><td class="amt">0 ر.س</td><td class="muted mono">INV-2046</td><td><span class="pill paid">مسدد</span></td></tr>
            <tr><td style="padding-right:18px"><strong>متاجر الواحة</strong><div class="muted" style="font-size:11px;margin-top:2px">الخبر</div></td><td class="mono muted">300044433300003</td><td class="amt">12,950 ر.س</td><td class="muted mono">INV-2045</td><td><span class="pill late">متأخر</span></td></tr>
            <tr><td style="padding-right:18px"><strong>مجموعة النخيل</strong><div class="muted" style="font-size:11px;margin-top:2px">الرياض</div></td><td class="mono muted">300077788800003</td><td class="amt">0 ر.س</td><td class="muted mono">INV-2044</td><td><span class="pill paid">مسدد</span></td></tr>
            <tr><td style="padding-right:18px"><strong>مؤسسة سماء التقنية</strong><div class="muted" style="font-size:11px;margin-top:2px">الرياض</div></td><td class="mono muted">300011122200003</td><td class="amt">9,750 ر.س</td><td class="muted mono">INV-2043</td><td><span class="pill due">مستحق</span></td></tr>
            <tr><td style="padding-right:18px"><strong>شركة البناء الحديث</strong><div class="muted" style="font-size:11px;margin-top:2px">مكة</div></td><td class="mono muted">300033344400003</td><td class="amt">0 ر.س</td><td class="muted mono">INV-2042</td><td><span class="pill paid">مسدد</span></td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</section>

<!-- PURCHASES -->
<section class="screen" id="purchases">
  <aside class="sidebar">
    <div class="brand"><div class="brand-mark">م</div><div><strong>ميزان</strong><span>شركة الأفق التجارية</span></div></div>
    <div class="nav-item"><span class="dot"></span>لوحة التحكم</div>
    <div class="nav-item"><span class="dot"></span>دفتر اليومية</div>
    <div class="nav-item"><span class="dot"></span>الفواتير</div>
    <div class="nav-item"><span class="dot"></span>المبيعات</div>
    <div class="nav-item active"><span class="dot"></span>المشتريات</div>
    <div class="nav-item"><span class="dot"></span>التقارير</div>
    <div class="nav-item"><span class="dot"></span>الإعدادات</div>
  </aside>
  <div class="main">
    <div class="topbar">
      <div><h1>فواتير المشتريات</h1><p>أوامر الشراء ومستحقات الموردين · بيانات عرض تجريبية</p></div>
      <div class="top-actions"><button class="btn">+ فاتورة شراء</button><div class="avatar">ع</div></div>
    </div>
    <div class="content">
      <div class="kpis" style="grid-template-columns:repeat(3,1fr)">
        <div class="kpi"><div class="l">أوامر شراء مفتوحة</div><div class="v">6</div><div class="d muted">قيد التوريد</div></div>
        <div class="kpi"><div class="l">مستحقات للموردين</div><div class="v">96,200 ر.س</div><div class="d down">4 فواتير</div></div>
        <div class="kpi"><div class="l">مدفوع هذا الشهر</div><div class="v">148,900 ر.س</div><div class="d up">12 دفعة</div></div>
      </div>
      <div class="card" style="padding:0">
        <table style="font-size:13px">
          <thead>
            <tr style="background:#f8fafb">
              <th style="padding:14px 18px">الرقم</th>
              <th>المورد</th>
              <th>التاريخ</th>
              <th>الاستحقاق</th>
              <th>المبلغ</th>
              <th>ضريبة المدخلات</th>
              <th>الحالة</th>
            </tr>
          </thead>
          <tbody>
            <tr><td style="padding-right:18px" class="mono muted">BILL-912</td><td>شركة البناء الحديث</td><td class="muted">10 أغسطس</td><td class="muted">25 أغسطس</td><td class="amt">30,820 ر.س</td><td class="muted mono">4,020</td><td><span class="pill due">مستحقة</span></td></tr>
            <tr><td style="padding-right:18px" class="mono muted">BILL-911</td><td>مؤسسة الإمداد اللوجستي</td><td class="muted">08 أغسطس</td><td class="muted">22 أغسطس</td><td class="amt">14,500 ر.س</td><td class="muted mono">1,891</td><td><span class="pill due">مستحقة</span></td></tr>
            <tr><td style="padding-right:18px" class="mono muted">BILL-910</td><td>مكتب الخدمات المكتبية</td><td class="muted">05 أغسطس</td><td class="muted">15 أغسطس</td><td class="amt">3,680 ر.س</td><td class="muted mono">480</td><td><span class="pill paid">مدفوعة</span></td></tr>
            <tr><td style="padding-right:18px" class="mono muted">BILL-909</td><td>شركة الطاقة والتشغيل</td><td class="muted">01 أغسطس</td><td class="muted">10 أغسطس</td><td class="amt">9,500 ر.س</td><td class="muted mono">1,239</td><td><span class="pill paid">مدفوعة</span></td></tr>
            <tr><td style="padding-right:18px" class="mono muted">BILL-908</td><td>توريد مواد التعبئة</td><td class="muted">28 يوليو</td><td class="muted">05 أغسطس</td><td class="amt">21,400 ر.س</td><td class="muted mono">2,791</td><td><span class="pill late">متأخرة</span></td></tr>
            <tr><td style="padding-right:18px" class="mono muted">BILL-907</td><td>شركة النظم التقنية</td><td class="muted">25 يوليو</td><td class="muted">01 أغسطس</td><td class="amt">16,000 ر.س</td><td class="muted mono">2,087</td><td><span class="pill paid">مدفوعة</span></td></tr>
            <tr><td style="padding-right:18px" class="mono muted">PO-441</td><td>مصنع الأغلفة المتقدمة</td><td class="muted">20 يوليو</td><td class="muted">—</td><td class="amt">45,000 ر.س</td><td class="muted">—</td><td><span class="pill open">أمر مفتوح</span></td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</section>

</body></html>`;

await mkdir(outDir, { recursive: true });
await writeFile(htmlPath, html, 'utf8');

const browser = await chromium.launch({
  executablePath: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  headless: true,
});
const page = await browser.newPage({
  viewport: { width: 1280, height: 800 },
  deviceScaleFactor: 2,
});
await page.goto(`file://${htmlPath}`, { waitUntil: 'networkidle' });

for (const screen of screens) {
  await page.evaluate((id) => {
    document.querySelectorAll('.screen').forEach((el) => el.classList.remove('active'));
    document.getElementById(id)?.classList.add('active');
  }, screen.id);
  await page.waitForTimeout(80);
  await page.locator(`#${screen.id}`).screenshot({
    path: path.join(outDir, screen.file),
    type: 'png',
  });
  console.log('wrote', screen.file);
}

await browser.close();
console.log('done', outDir);
