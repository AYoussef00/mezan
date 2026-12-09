#!/usr/bin/env node
/**
 * Builds a print-ready Arabic HTML guide, then (optionally) prints PDF via Chrome.
 * Usage: node build-pdf.mjs
 */
import { readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';
import { marked } from 'marked';

const __dirname = dirname(fileURLToPath(import.meta.url));
const mdPath = join(__dirname, 'دليل-المحاسب-ميزان.md');
const htmlPath = join(__dirname, 'دليل-المحاسب-ميزان.html');
const pdfPath = join(__dirname, 'دليل-المحاسب-ميزان.pdf');

let md = readFileSync(mdPath, 'utf8');

// Drop the top H1 — cover page carries the title.
md = md.replace(/^#\s+.+\n+/, '');

marked.setOptions({ gfm: true, breaks: false });

const body = marked.parse(md);

const html = `<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<title>دليل المحاسب — ميزان</title>
<style>
@font-face {
  font-family: 'IBM Plex Sans Arabic';
  font-style: normal;
  font-weight: 400;
  src: url('assets/fonts/ibm-plex-sans-arabic-arabic-400-normal.woff2') format('woff2'),
       url('assets/fonts/ibm-plex-sans-arabic-latin-400-normal.woff2') format('woff2');
}
@font-face {
  font-family: 'IBM Plex Sans Arabic';
  font-style: normal;
  font-weight: 500;
  src: url('assets/fonts/ibm-plex-sans-arabic-arabic-500-normal.woff2') format('woff2');
}
@font-face {
  font-family: 'IBM Plex Sans Arabic';
  font-style: normal;
  font-weight: 600;
  src: url('assets/fonts/ibm-plex-sans-arabic-arabic-600-normal.woff2') format('woff2');
}
@font-face {
  font-family: 'IBM Plex Sans Arabic';
  font-style: normal;
  font-weight: 700;
  src: url('assets/fonts/ibm-plex-sans-arabic-arabic-700-normal.woff2') format('woff2'),
       url('assets/fonts/ibm-plex-sans-arabic-latin-700-normal.woff2') format('woff2');
}

:root {
  --ink: #14213d;
  --muted: #4a5568;
  --line: #d9e2ec;
  --paper: #ffffff;
  --soft: #f4f7fb;
  --accent: #0f766e;
  --accent-soft: #e6f4f2;
  --warn: #9a3412;
  --warn-soft: #fff4ed;
  --gold: #b45309;
}

* { box-sizing: border-box; }

@page {
  size: A4;
  margin: 16mm 14mm 18mm 14mm;
}

html, body {
  margin: 0;
  padding: 0;
  background: white;
  color: var(--ink);
  font-family: 'IBM Plex Sans Arabic', 'Geeza Pro', 'Arial', sans-serif;
  font-size: 10.5pt;
  line-height: 1.75;
  -webkit-print-color-adjust: exact;
  print-color-adjust: exact;
}

/* —— Cover —— */
.cover {
  page-break-after: always;
  min-height: 250mm;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  padding: 18mm 8mm 12mm;
  background:
    linear-gradient(160deg, #0b3d4a 0%, #0f766e 48%, #134e4a 100%);
  color: #fff;
  border-radius: 0;
  margin: -16mm -14mm 0;
  padding: 28mm 22mm 20mm;
}

.cover-brand {
  font-size: 13pt;
  letter-spacing: 0.18em;
  font-weight: 600;
  opacity: 0.9;
}

.cover h1 {
  margin: 28mm 0 8mm;
  font-size: 34pt;
  line-height: 1.25;
  font-weight: 700;
  border: 0;
  color: #fff;
  padding: 0;
}

.cover .subtitle {
  font-size: 13pt;
  max-width: 140mm;
  line-height: 1.7;
  opacity: 0.92;
  font-weight: 400;
}

.cover-meta {
  display: flex;
  gap: 18px;
  flex-wrap: wrap;
  margin-top: 22mm;
}

.cover-chip {
  background: rgba(255,255,255,0.14);
  border: 1px solid rgba(255,255,255,0.28);
  padding: 8px 14px;
  border-radius: 999px;
  font-size: 9.5pt;
}

.cover-foot {
  display: flex;
  justify-content: space-between;
  align-items: end;
  opacity: 0.85;
  font-size: 9.5pt;
  border-top: 1px solid rgba(255,255,255,0.25);
  padding-top: 14px;
  margin-top: 30mm;
}

/* —— Content —— */
.wrap { max-width: 180mm; margin: 0 auto; }

h1, h2, h3, h4 {
  color: var(--ink);
  line-height: 1.35;
  page-break-after: avoid;
}

h1 {
  font-size: 20pt;
  margin: 0 0 10px;
  padding-bottom: 8px;
  border-bottom: 3px solid var(--accent);
}

h2 {
  font-size: 15pt;
  margin: 22px 0 10px;
  padding: 10px 14px;
  background: var(--soft);
  border-right: 5px solid var(--accent);
  border-radius: 0 8px 8px 0;
  page-break-before: auto;
}

h3 {
  font-size: 12pt;
  margin: 16px 0 6px;
  color: #0f3d48;
  font-weight: 700;
}

h4 {
  font-size: 11pt;
  margin: 12px 0 4px;
  color: var(--accent);
}

p { margin: 0 0 10px; }

strong { font-weight: 700; }

a { color: var(--accent); text-decoration: none; }

hr {
  border: 0;
  border-top: 1px solid var(--line);
  margin: 18px 0;
}

blockquote {
  margin: 12px 0;
  padding: 10px 14px;
  background: var(--warn-soft);
  border-right: 4px solid var(--gold);
  border-radius: 0 8px 8px 0;
  color: #7c2d12;
  font-size: 10pt;
}

blockquote strong { color: #9a3412; }

ul, ol {
  margin: 6px 0 12px;
  padding-right: 22px;
  padding-left: 0;
}

li { margin: 3px 0; }

li::marker { color: var(--accent); }

/* Tables */
table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  margin: 10px 0 16px;
  font-size: 9.6pt;
  page-break-inside: auto;
  border: 1px solid var(--line);
  border-radius: 10px;
  overflow: hidden;
}

thead { display: table-header-group; }

th {
  background: #0f766e;
  color: #fff;
  text-align: right;
  padding: 9px 11px;
  font-weight: 600;
}

td {
  padding: 8px 11px;
  border-top: 1px solid var(--line);
  vertical-align: top;
}

tr:nth-child(even) td { background: var(--soft); }

code, pre {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 9pt;
  direction: ltr;
  text-align: left;
  unicode-bidi: embed;
}

pre {
  background: #0b2430;
  color: #e7f6f3;
  padding: 12px 14px;
  border-radius: 10px;
  overflow-x: auto;
  white-space: pre-wrap;
  line-height: 1.55;
  margin: 10px 0 14px;
}

code {
  background: var(--accent-soft);
  color: #115e59;
  padding: 1px 6px;
  border-radius: 5px;
}

pre code {
  background: transparent;
  color: inherit;
  padding: 0;
}

/* Flow cards for journeys */
.note-strip {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
  margin: 14px 0 18px;
}

.note-card {
  background: var(--soft);
  border: 1px solid var(--line);
  border-radius: 12px;
  padding: 12px 14px;
}

.note-card .kicker {
  color: var(--accent);
  font-size: 8.5pt;
  font-weight: 700;
  margin-bottom: 4px;
}

.footer-hint {
  margin-top: 24px;
  padding-top: 10px;
  border-top: 1px solid var(--line);
  color: var(--muted);
  font-size: 8.5pt;
  text-align: center;
}

@media print {
  .cover { margin: 0; border-radius: 0; }
  h2 { break-after: avoid; }
  table, pre, blockquote { break-inside: avoid; }
}
</style>
</head>
<body>

<section class="cover">
  <div>
    <div class="cover-brand">MEZAN · ميزان</div>
    <h1>دليل المحاسب</h1>
    <p class="subtitle">
      شرح عملي شامل للمحاسبة في النظام — من إعداد المؤسسة وعلاقات المستندات حتى البيع
      والشراء والبنوك والضريبة والتقارير وإقفال الشهر — بخطوات يفهمها أي محاسب جديد.
      (بدون وحدة الموارد البشرية والرواتب.)
    </p>
    <div class="cover-meta">
      <div class="cover-chip">بيع · شراء · بنوك · قيود</div>
      <div class="cover-chip">تقارير · ضريبة · إقفال</div>
      <div class="cover-chip">ZATCA للسعودية</div>
    </div>
  </div>
  <div class="cover-foot">
    <div>مرجع داخلي للمستخدمين</div>
    <div>ديسمبر 2026</div>
  </div>
</section>

<main class="wrap">
${body}
  <div class="footer-hint">ميزان · دليل المحاسب · للاستخدام الداخلي مع النظام</div>
</main>

</body>
</html>`;

writeFileSync(htmlPath, html, 'utf8');
console.log('Wrote', htmlPath);

const chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const result = spawnSync(chrome, [
  '--headless=new',
  '--disable-gpu',
  '--no-pdf-header-footer',
  `--print-to-pdf=${pdfPath}`,
  '--print-to-pdf-no-header',
  `file://${htmlPath}`,
], { encoding: 'utf8' });

if (result.status !== 0) {
  console.error(result.stderr || result.stdout || 'Chrome failed');
  process.exit(result.status || 1);
}

console.log('Wrote', pdfPath);
