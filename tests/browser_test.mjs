/**
 * Headless browser टेस्ट (Playwright)
 *
 *   npm i -D playwright && npx playwright install chromium     (एक बार)
 *   node tests/browser_test.mjs <base-url> --admin=admin:पासवर्ड --customer=demo_sharma:Demo@1234 [--new-pass=NewPass@123]
 *
 * जांचता है: लॉगिन (पहली लॉगिन पर पासवर्ड बदलना), हर पेज, कोई JS/CSP error नहीं, AJAX पार्सल लिस्ट + सर्च हाइलाइट,
 * "/" quick search, लाइव वेट कैलकुलेशन, पार्सल बनाना/हटाना, पेमेंट (लाइव बैलेंस, कारण के साथ एडिट, डिलीट),
 * import रिपोर्ट, मोबाइल लेआउट (hamburger, टेबल कार्ड)। screenshots: tests/output/
 * Env: CHROME_PATH (Chromium का path), PLAYWRIGHT_MODULE (playwright मॉड्यूल का path)
 */
import { createRequire } from 'module';
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';

const require = createRequire(import.meta.url);
function loadPlaywright() {
  const tries = [process.env.PLAYWRIGHT_MODULE, 'playwright', 'playwright-core'].filter(Boolean);
  for (const t of tries) {
    try { return require(t); } catch (e) { /* next */ }
  }
  console.error('playwright नहीं मिला। चलाएं: npm i -D playwright && npx playwright install chromium');
  process.exit(2);
}
const pw = loadPlaywright();
const browserName = (process.env.BROWSER || 'chromium').toLowerCase();
const browserType = pw[browserName];
if (!browserType || !['chromium', 'firefox', 'webkit'].includes(browserName)) {
  console.error('BROWSER chromium, firefox या webkit होना चाहिए');
  process.exit(2);
}

const args = process.argv.slice(2);
const base = (args.find(a => /^https?:\/\//.test(a)) || '').replace(/\/+$/, '');
const opt = k => { const a = args.find(x => x.startsWith(`--${k}=`)); return a ? a.slice(k.length + 3) : null; };
if (!base || !opt('admin')) {
  console.error('इस्तेमाल: node tests/browser_test.mjs <base-url> --admin=user:pass --customer=user:pass [--new-pass=...]');
  process.exit(2);
}
const [adminUser, ...ap] = opt('admin').split(':');
let adminPass = ap.join(':');
const newPass = opt('new-pass') || 'Admin@' + Math.floor(100000 + Math.random() * 899999);
const custArg = opt('customer') || 'demo_sharma:Demo@1234';
const [custUser, ...cp] = custArg.split(':');
const custPass = cp.join(':');
const outDir = path.join(path.dirname(fileURLToPath(import.meta.url)), 'output');
fs.mkdirSync(outDir, { recursive: true });

let pass = 0, fail = 0;
const failed = [];
function ok(cond, label, detail = '') {
  if (cond) { pass++; console.log(`  ✔ पास: ${label}`); } else { fail++; failed.push(label); console.log(`  ✘ फेल: ${label}${detail ? '\n      विवरण: ' + String(detail).slice(0, 500) : ''}`); }
}
const section = t => console.log(`\n=== ${t} ===`);

const browser = await browserType.launch({
  headless: true,
  executablePath: browserName === 'chromium' ? (process.env.CHROME_PATH || undefined) : undefined,
});
console.log(`ब्राउज़र: ${browserName} ${browser.version()}`);
const shot = name => path.join(outDir, `${browserName}_${name}.png`);
/** screenshot लेते समय Playwright खुद एक <style> डालता है; WebKit में CSP उसे रोककर console में लिखता है।
 *  सिर्फ screenshot के दौरान आए वही मैसेज हटाएं, बाकी हर CSP violation टेस्ट को फेल करेगा। */
async function snap(pg, name, opts = {}) {
  const before = jsErrors.length;
  await pg.screenshot({ path: shot(name), ...opts });
  await pg.waitForTimeout(100);
  const added = jsErrors.splice(before);
  added.filter(x => !x.includes('Refused to apply a stylesheet')).forEach(x => jsErrors.push(x));
}
const jsErrors = [];
function watch(page, tag) {
  page.on('pageerror', e => jsErrors.push(`[${tag}] ${page.url()} pageerror: ${e.message}`));
  page.on('console', m => {
    if (m.type() === 'error') {
      const loc = m.location();
      jsErrors.push(`[${tag}] ${page.url()} console: ${m.text()} @ ${loc.url || '-'}:${loc.lineNumber ?? ''}`);
    }
  });
  page.on('dialog', d => d.accept());
}
const uniq = 'BRW' + Date.now().toString(36).toUpperCase();

try {
  // ==================================================================
  section('1. एडमिन लॉगिन (डेस्कटॉप)');
  // ==================================================================
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 860 }, locale: 'hi-IN' });
  const page = await ctx.newPage();
  watch(page, 'admin');
  await page.goto(base + '/login.php');
  ok(await page.locator('h1').innerText() === 'लॉगिन करें', 'लॉगिन पेज हिंदी में');
  await page.fill('#login', adminUser);
  await page.fill('#password', 'गलत-पासवर्ड1');
  await page.click('button[type=submit]');
  ok((await page.locator('.alert-error').innerText()).includes('गलत'), 'गलत पासवर्ड पर हिंदी एरर');
  await page.fill('#login', adminUser);
  await page.fill('#password', adminPass);
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  if (page.url().includes('change_password.php')) {
    ok(true, 'पहली लॉगिन पर पासवर्ड बदलने का पेज आया');
    await page.goto(base + '/admin/parcels.php');
    ok(page.url().includes('change_password.php'), 'पासवर्ड बदले बिना दूसरा पेज नहीं खुलता');
    await page.fill('#current_password', adminPass);
    await page.fill('#new_password', 'short');
    await page.fill('#confirm_password', 'short');
    await page.evaluate(() => document.querySelectorAll('input[minlength]').forEach(i => i.removeAttribute('minlength')));
    await Promise.all([page.waitForNavigation(), page.click('main form button[type=submit]')]);
    ok((await page.content()).includes('कम से कम 8'), 'कमजोर पासवर्ड पर नियम वाला एरर');
    await page.fill('#current_password', adminPass);
    await page.fill('#new_password', newPass);
    await page.fill('#confirm_password', newPass);
    await Promise.all([page.waitForNavigation(), page.click('main form button[type=submit]')]);
    adminPass = newPass;
    console.log(`      (नया एडमिन पासवर्ड: ${newPass})`);
  }
  ok(page.url().includes('admin/index.php'), 'एडमिन डैशबोर्ड खुला', page.url());

  // ==================================================================
  section('2. डैशबोर्ड और हर एडमिन पेज');
  // ==================================================================
  const cards = await page.locator('.stat-card .stat-value').allInnerTexts();
  ok(cards.length >= 6 && cards.every(t => t.includes('₹')), 'समरी कार्ड ₹ फॉर्मेट में (' + cards.slice(0, 4).join(', ') + ')');
  ok(await page.locator('.formula').first().innerText().then(t => t.includes('नेट = COD')), 'फॉर्मूला संख्याओं के साथ दिखा');
  ok(await page.locator('.status-strip a').count() === 5, 'स्टेटस गिनती की पट्टी');
  const recentDates = await page.locator('.card', { hasText: 'हाल के पार्सल' }).locator('tbody tr td:first-child').allInnerTexts();
  const iso = recentDates.map(d => d.split('-').reverse().join('-'));
  ok(iso.length > 1 && iso.every((d, i) => i === 0 || iso[i - 1] >= d), 'हाल के पार्सल बुकिंग तारीख से (नए पहले)', recentDates.join(','));
  await snap(page, 'admin_dashboard', { fullPage: true });
  const pages = ['admin/customers.php', 'admin/customer_form.php', 'admin/parcels.php', 'admin/parcel_form.php', 'admin/import.php', 'admin/payments.php',
    'admin/ledger.php', 'admin/api_keys.php', 'admin/settings.php', 'admin/audit.php', 'change_password.php'];
  for (const p of pages) {
    const res = await page.goto(base + '/' + p);
    const h1 = await page.locator('h1.page-title').innerText().catch(() => '');
    ok(res.status() === 200 && h1.length > 0, `${p} खुला (${h1})`);
  }

  // ==================================================================
  section('3. पार्सल लिस्ट: AJAX, सर्च, हाइलाइट, फिल्टर, पेज');
  // ==================================================================
  await page.goto(base + '/admin/parcels.php');
  await page.waitForFunction(() => !document.querySelector('#parcelRows').textContent.includes('लोड हो रहा'));
  const first = await page.locator('#parcelRows tr').count();
  ok(first > 10, `पार्सल लिस्ट AJAX से लोड (${first} रो)`);
  ok(await page.locator('#quickSearch').count() === 0, 'पार्सल पेज पर टॉप quick search नहीं (अपना सर्च है)');
  await page.fill('#f_q', 'jaipur');
  await page.waitForFunction(() => location.search.includes('q=jaipur'));
  await page.waitForFunction(() => document.querySelectorAll('#parcelRows mark').length > 0, null, { timeout: 5000 }).catch(() => {});
  const marks = await page.locator('#parcelRows mark').allInnerTexts();
  ok(marks.length > 0 && marks.every(m => m.toLowerCase() === 'jaipur'), `सर्च debounce + हाइलाइट (${marks.length} mark)`);
  ok((await page.getAttribute('#exportXlsx', 'href')).includes('q=jaipur'), 'Export लिंक में वही फिल्टर');
  await page.selectOption('#f_status', 'Delivered');
  await page.waitForFunction(() => location.search.includes('status=Delivered'));
  await page.waitForTimeout(400);
  const badges = await page.locator('#parcelRows .badge').allInnerTexts();
  ok(badges.length > 0 && badges.every(b => b === 'Delivered'), 'स्टेटस फिल्टर बदलते ही लिस्ट बदली');
  ok((await page.locator('#parcelTotals').innerText()).includes('डिलीवर COD'), 'फिल्टर के हिसाब से कुल दिखा');
  await page.reload();
  await page.waitForFunction(() => !document.querySelector('#parcelRows').textContent.includes('लोड हो रहा'));
  ok(await page.inputValue('#f_q') === 'jaipur' && await page.inputValue('#f_status') === 'Delivered', 'URL में फिल्टर सेव (reload पर वही)');
  await page.click('#f_reset');
  await page.waitForTimeout(500);
  await page.selectOption('#f_per', '25');
  await page.waitForTimeout(500);
  const pager = page.locator('#parcelPager button', { hasText: 'अगला' });
  if (await pager.count()) {
    const firstAwb = await page.locator('#parcelRows tr td:nth-child(2)').first().innerText();
    await pager.click();
    await page.waitForFunction(() => location.search.includes('page=2'));
    await page.waitForTimeout(400);
    const secondAwb = await page.locator('#parcelRows tr td:nth-child(2)').first().innerText();
    ok(firstAwb !== secondAwb, 'पेज बदलने की सुविधा (page=2)');
  } else {
    ok(false, 'पेज बदलने का बटन मिला');
  }
  const xss = await page.evaluate(() => document.querySelectorAll('#parcelRows img, #parcelRows script').length);
  ok(xss === 0, 'लिस्ट में कोई HTML/script नहीं बना');

  // ==================================================================
  section('4. "/" quick search');
  // ==================================================================
  await page.goto(base + '/admin/index.php');
  await page.keyboard.press('/');
  ok(await page.evaluate(() => document.activeElement && document.activeElement.id === 'quickSearch'), '"/" दबाने पर quick search पर focus');
  await page.keyboard.type('Pune');
  await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
  ok(page.url().includes('admin/parcels.php') && page.url().includes('q=Pune'), 'Enter पर फिल्टर के साथ पार्सल लिस्ट खुली', page.url());

  // ==================================================================
  section('5. पार्सल फॉर्म: लाइव वेट, सेव, इतिहास, डिलीट');
  // ==================================================================
  await page.goto(base + '/admin/parcel_form.php');
  await page.selectOption('#customer_code', { index: 1 });
  await page.fill('#awb', uniq + 'P1');
  await page.fill('#courier', 'Delhivery');
  await page.fill('#receiver_name', 'ब्राउज़र टेस्ट');
  await page.fill('#actual_weight', '500g');
  await page.fill('#length_cm', '30');
  await page.fill('#width_cm', '30');
  await page.fill('#height_cm', '30');
  let calc = await page.locator('#weightCalc').innerText();
  ok(calc.includes('Volumetric: 5.4 kg') && calc.includes('Volumetric Weight लगा'), 'लाइव कैलकुलेशन: 30×30×30/5000 = 5.4 kg, Volumetric Weight लगा', calc);
  await page.fill('#actual_weight', '8');
  calc = await page.locator('#weightCalc').innerText();
  ok(calc.includes('Charged: 8 kg') && calc.includes('Actual Weight लगा'), 'वेट बदलते ही: Actual Weight लगा', calc);
  await page.fill('#vol_divisor', '2000');
  calc = await page.locator('#weightCalc').innerText();
  ok(calc.includes('13.5 kg') && calc.includes('Volumetric Weight लगा'), 'custom डिवाइजर 2000 पर 13.5 kg', calc);
  ok(await page.locator('#codWrap').isHidden(), 'Prepaid पर COD फील्ड छिपी');
  await page.selectOption('#payment_type', 'COD');
  ok(await page.locator('#codWrap').isVisible(), 'COD चुनते ही COD रकम फील्ड दिखी');
  await page.fill('#cod_amount', '1,250');
  await page.fill('#delivery_charge', '70');
  await Promise.all([page.waitForNavigation(), page.click('button[name=after][value=view]')]);
  ok((await page.locator('.alert-success').innerText().catch(() => '')).includes('सेव'), 'नया पार्सल सेव हुआ');
  ok(await page.locator('table.audit-table').count() === 1 && (await page.locator('table.audit-table').innerText()).includes('नया बनाया'), 'एडिट पेज पर पार्सल का इतिहास');
  await page.selectOption('#status', 'Delivered');
  ok(await page.locator('#statusDateWrap').isVisible(), 'Delivered चुनने पर तारीख फील्ड दिखी');
  const future = new Date(Date.now() + 3 * 864e5).toISOString().slice(0, 10);
  await page.evaluate(() => document.querySelector('#status_date').removeAttribute('max'));
  await page.fill('#status_date', future);
  await Promise.all([page.waitForNavigation(), page.click('button[name=after][value=view]')]);
  ok((await page.locator('.alert-error').innerText().catch(() => '')).includes('आने वाले दिन'), 'भविष्य की डिलीवरी तारीख पर एरर');
  // एरर के बाद एडिट पेज दोबारा खोलें (WebKit में भरी हुई date फील्ड JS से खाली करने पर भी :invalid रहती है)
  await page.goto(page.url());
  ok(await page.inputValue('#status') === 'Booked', 'गलत तारीख वाला बदलाव सेव नहीं हुआ (स्टेटस अब भी Booked)');
  await page.selectOption('#status', 'Delivered');
  ok(await page.inputValue('#status_date') === '', 'तारीख खाली (सर्वर आज की तारीख लेगा)');
  await Promise.all([page.waitForNavigation(), page.click('button[name=after][value=view]')]);
  const hist = await page.locator('table.audit-table').innerText();
  ok(hist.includes('Delivered') && (await page.locator('table.audit-table del.old').count()) > 0 && (await page.locator('table.audit-table ins.new').count()) > 0,
    'इतिहास में पुराना (लाल कटा) और नया (हरा) मान');
  await Promise.all([page.waitForNavigation(), page.click('form.danger-zone button[type=submit]')]);
  ok(page.url().includes('admin/parcels.php') && (await page.locator('.alert-success').innerText()).includes('हटा'), 'confirm के बाद पार्सल हटाया');

  // ==================================================================
  section('6. पेमेंट: लाइव बैलेंस, एडिट (कारण जरूरी), डिलीट');
  // ==================================================================
  await page.goto(base + '/admin/payments.php');
  await page.selectOption('#p_customer', { index: 1 });
  await page.waitForSelector('#liveBalanceValue', { timeout: 5000 }).catch(() => {});
  const lb = await page.locator('#liveBalanceValue').innerText().catch(() => '');
  ok(lb.includes('₹'), 'कस्टमर चुनते ही लाइव बैलेंस (' + lb + ')');
  await page.fill('#p_amount', '1');
  await page.fill('#p_ref', uniq + 'UTR');
  await Promise.all([page.waitForNavigation(), page.click('#paymentForm button[type=submit]')]);
  ok((await page.locator('.alert-success').innerText()).includes('सेव'), 'पेमेंट एंट्री सेव');
  await page.fill('#h_q', uniq + 'UTR');
  await Promise.all([page.waitForNavigation(), page.click('form.filters button[type=submit]')]);
  ok(await page.locator('table tbody tr').count() === 1, 'हिस्ट्री में UTR से सर्च');
  await Promise.all([page.waitForNavigation(), page.click('table tbody tr a.btn')]);
  await page.fill('#p_amount', '2');
  await page.evaluate(() => document.querySelector('#p_reason').removeAttribute('required'));
  await Promise.all([page.waitForNavigation(), page.click('#paymentForm button[type=submit]')]);
  ok((await page.locator('.alert-error').innerText().catch(() => '')).includes('कारण'), 'बिना कारण एडिट पर एरर (server-side)');
  await page.fill('#p_amount', '2');
  await page.fill('#p_reason', 'ब्राउज़र टेस्ट सुधार');
  await Promise.all([page.waitForNavigation(), page.click('#paymentForm button[type=submit]')]);
  const ph = await page.locator('table.audit-table').innerText();
  ok(ph.includes('ब्राउज़र टेस्ट सुधार') && ph.includes('amount'), 'एडिट का कारण और बदलाव इतिहास में');
  await Promise.all([page.waitForNavigation(), page.click('form.danger-zone button[type=submit]')]);
  ok((await page.locator('.alert-success').innerText()).includes('हटा'), 'पेमेंट एंट्री हटाई');

  // ==================================================================
  section('7. Excel/CSV import रिपोर्ट');
  // ==================================================================
  await page.goto(base + '/admin/import.php');
  const csv = '\uFEFFTracking Number,Client Code,Courier,Consignee Name,Weight (g),Status,Seller GSTIN\n'
    + `${uniq}I1,DEMO1,ekart,इम्पोर्ट टेस्ट,750,manifested,X\n`
    + `bad awb,DEMO1,ekart,X,abc,zzz,\n`;
  await page.setInputFiles('#file', { name: 'browser_import.csv', mimeType: 'text/csv', buffer: Buffer.from(csv, 'utf8') });
  await Promise.all([page.waitForNavigation(), page.click('#importSubmit')]);
  const rep = await page.locator('#importReport').innerText();
  ok(/1\s*नए पार्सल/.test(rep) && /1\s*एरर/.test(rep), 'रिपोर्ट: 1 नया, 1 एरर', rep);
  ok(rep.includes('Seller GSTIN') && rep.includes('AWB में space'), 'न पहचाना कॉलम और एरर का कारण दिखा');
  await snap(page, 'admin_import_report', { fullPage: true });
  await page.goto(base + '/admin/parcels.php?q=' + uniq + 'I1');
  await page.waitForFunction(() => !document.querySelector('#parcelRows').textContent.includes('लोड हो रहा'));
  await Promise.all([page.waitForNavigation(), page.click('#parcelRows a.btn')]);
  await Promise.all([page.waitForNavigation(), page.click('form.danger-zone button[type=submit]')]);
  ok((await page.locator('.alert-success').innerText()).includes('हटा'), 'import वाला टेस्ट पार्सल हटाया');

  // ==================================================================
  section('8. Audit log, लेजर');
  // ==================================================================
  await page.goto(base + '/admin/audit.php?q=' + uniq);
  ok(await page.locator('table.audit-table tbody tr').count() >= 5, 'बदलाव रिकॉर्ड में टेस्ट की entries (create/update/delete)');
  ok(await page.locator('table.audit-table').innerText().then(t => t.includes('browser_import.csv')), 'import entry में फाइल का नाम');
  await page.goto(base + '/admin/ledger.php');
  await Promise.all([page.waitForNavigation(), page.selectOption('#l_customer', { index: 1 })]);
  ok(await page.locator('.ledger-table tbody tr').count() > 3, 'कस्टमर चुनते ही लेजर खुला');
  await page.selectOption('#l_cat', 'cod');
  await Promise.all([page.waitForNavigation(), page.click('#ledgerFilters button[type=submit]')]);
  const cats = await page.locator('.ledger-table tbody tr:not(.opening) .badge').allInnerTexts();
  ok(cats.length > 0 && cats.every(c => c === 'COD डिलीवर'), 'लेजर कैटेगरी फिल्टर');
  await snap(page, 'admin_ledger', { fullPage: true });
  await ctx.close();

  // ==================================================================
  section('9. मोबाइल लेआउट (390×844)');
  // ==================================================================
  // Firefox में isMobile/hasTouch नहीं चलते, वहां सिर्फ छोटा viewport
  const mobileOpts = browserName === 'firefox' ? {} : { isMobile: true, hasTouch: true };
  const mctx = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, ...mobileOpts });
  const m = await mctx.newPage();
  watch(m, 'mobile');
  await m.goto(base + '/login.php');
  await m.fill('#login', adminUser);
  await m.fill('#password', adminPass);
  await Promise.all([m.waitForNavigation(), m.click('button[type=submit]')]);
  ok(await m.locator('#navToggle').isVisible(), 'मोबाइल पर hamburger बटन दिखा');
  ok(await m.locator('#sidebar').evaluate(el => el.getBoundingClientRect().right <= 1), 'साइडबार शुरू में छिपा');
  await m.click('#navToggle');
  await m.waitForTimeout(350);
  ok(await m.locator('#sidebar').evaluate(el => el.getBoundingClientRect().left >= 0), 'hamburger दबाने पर मेनू खुला');
  await m.click('#navOverlay', { position: { x: 360, y: 400 } });
  await m.waitForTimeout(350);
  ok(await m.locator('#sidebar').evaluate(el => el.getBoundingClientRect().right <= 1), 'बाहर टैप करने पर मेनू बंद');
  const qsw = await m.locator('#quickSearch').evaluate(el => el.getBoundingClientRect().width);
  ok(qsw > 330, `quick search मोबाइल पर पूरी चौड़ाई (${Math.round(qsw)}px)`);
  const theadHidden = await m.locator('table.responsive thead').first().evaluate(el => getComputedStyle(el).display === 'none');
  const tdBefore = await m.locator('table.responsive tbody td[data-label]').first().evaluate(el => getComputedStyle(el, '::before').content);
  ok(theadHidden && tdBefore && tdBefore !== 'none', 'मोबाइल पर टेबल कार्ड में (thead छिपा, लेबल ::before से)', tdBefore);
  const overflow = await m.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  ok(overflow <= 2, 'मोबाइल पर horizontal scroll नहीं', 'overflow=' + overflow);
  await snap(m, 'mobile_dashboard', { fullPage: true });
  await m.goto(base + '/admin/parcels.php');
  await m.waitForFunction(() => !document.querySelector('#parcelRows').textContent.includes('लोड हो रहा'));
  const ov2 = await m.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  ok(ov2 <= 2, 'मोबाइल पार्सल लिस्ट कार्ड में, horizontal scroll नहीं', 'overflow=' + ov2);
  await snap(m, 'mobile_parcels', { fullPage: false });
  await m.goto(base + '/admin/parcel_form.php');
  await m.fill('#actual_weight', '1.2kg');
  ok((await m.locator('#weightCalc').innerText()).includes('Actual Weight लगा'), 'मोबाइल पर भी लाइव वेट कैलकुलेशन');
  await snap(m, 'mobile_parcel_form', { fullPage: true });
  await mctx.close();

  // ==================================================================
  section('9b. टैबलेट लेआउट (768×1024)');
  // ==================================================================
  const tctx = await browser.newContext({ viewport: { width: 768, height: 1024 } });
  const t = await tctx.newPage();
  watch(t, 'tablet');
  await t.goto(base + '/login.php');
  await t.fill('#login', adminUser);
  await t.fill('#password', adminPass);
  await Promise.all([t.waitForNavigation(), t.click('button[type=submit]')]);
  for (const p of ['admin/index.php', 'admin/parcels.php', 'admin/payments.php', 'admin/audit.php', 'admin/parcel_form.php']) {
    await t.goto(base + '/' + p);
    await t.waitForTimeout(400);
    const ov = await t.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    ok(ov <= 2, `टैबलेट: ${p} में horizontal scroll नहीं`, 'overflow=' + ov);
  }
  await snap(t, 'tablet_parcel_form', { fullPage: true });
  await tctx.close();

  // ==================================================================
  section('10. कस्टमर पैनल');
  // ==================================================================
  const cctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const c = await cctx.newPage();
  watch(c, 'customer');
  await c.goto(base + '/login.php');
  await c.fill('#login', custUser);
  await c.fill('#password', custPass);
  await Promise.all([c.waitForNavigation(), c.click('button[type=submit]')]);
  ok(c.url().includes('customer/index.php'), 'कस्टमर लॉगिन -> कस्टमर डैशबोर्ड', c.url());
  const nav = await c.locator('#sidebar a').allInnerTexts();
  ok(nav.length === 4 && !nav.some(t => t.includes('API') || t.includes('कस्टमर')), 'कस्टमर मेनू में सिर्फ अपने पेज', nav.join(','));
  await c.goto(base + '/customer/parcels.php');
  await c.waitForFunction(() => !document.querySelector('#parcelRows').textContent.includes('लोड हो रहा'));
  ok(await c.locator('#f_customer').count() === 0 && await c.locator('#parcelRows tr').count() > 0, 'कस्टमर पार्सल लिस्ट (कस्टमर फिल्टर नहीं)');
  await c.goto(base + '/customer/ledger.php');
  ok(await c.locator('.ledger-table tbody tr').count() > 2, 'कस्टमर लेजर');
  const before403 = jsErrors.length;
  const res = await c.goto(base + '/admin/index.php');
  await c.waitForTimeout(200);
  ok(res.status() === 403, 'कस्टमर को एडमिन पेज पर 403');
  // यह 403 जानबूझकर था; ब्राउज़र इसे console में "Failed to load resource" लिखता है
  jsErrors.splice(before403).filter(x => !x.includes('status of 403')).forEach(x => jsErrors.push(x));
  await c.goto(base + '/customer/index.php');
  await Promise.all([c.waitForNavigation(), c.click('.user-menu button[type=submit]')]);
  ok(c.url().includes('login.php') && (await c.locator('.alert-success').innerText()).includes('लॉगआउट'), 'लॉगआउट (POST + CSRF)');
  await snap(c, 'customer_logout', {  });
  await cctx.close();

  // ==================================================================
  section('11. JavaScript / CSP errors');
  // ==================================================================
  const uniqErr = [...new Set(jsErrors)];
  ok(jsErrors.length === 0, 'किसी पेज पर कोई JS error या CSP violation नहीं', uniqErr.slice(0, 15).join('\n'));
  if (uniqErr.length) { console.log('      सभी errors:\n' + uniqErr.map(x => '        ' + x).join('\n')); }
} catch (e) {
  ok(false, 'टेस्ट बीच में रुका: ' + e.message, e.stack);
  // जांच के लिए: खुले पेज का URL, HTML validation में अटकी फील्ड, screenshot
  for (const ctxx of browser.contexts()) {
    for (const pg of ctxx.pages()) {
      try {
        const info = await pg.evaluate(() => ({
          url: location.href,
          invalid: [...document.querySelectorAll(':invalid')].filter(el => el.name).map(el => `${el.name}="${el.value}" -> ${el.validationMessage}`),
          disabled: [...document.querySelectorAll('button[disabled]')].map(b => b.textContent.trim()),
          alerts: [...document.querySelectorAll('.alert')].map(a => a.textContent.trim().slice(0, 200)),
        }));
        console.log('      पेज की हालत:', JSON.stringify(info, null, 1));
        await snap(pg, 'failure', { fullPage: true });
      } catch (x) { /* ignore */ }
    }
  }
} finally {
  await browser.close();
}
console.log(`\n==============================\nकुल: ${pass} पास, ${fail} फेल`);
if (fail) { console.log('फेल टेस्ट:\n - ' + failed.join('\n - ')); }
console.log(`screenshots: ${outDir}`);
process.exit(fail ? 1 : 0);
