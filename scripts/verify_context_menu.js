const { spawn } = require('child_process');
const http = require('http');
/*
 * Headless Chrome probe for the Dispatch Grid right-click menu (Phase 1 + Phase 2).
 * Only ever presses Cancel / Esc in dialogs and intercepts window.open, so it changes no data.
 *
 *   PROBE_IDENTITY=<console login> PROBE_PASSWORD=<password> PROBE_PASSENGER="<passenger name on a grid row>" \
 *     TZ=America/New_York node scripts/verify_context_menu.js
 *
 * PROBE_PASSENGER should be a row whose notes carry a flight number (for the Flight Tracker check).
 * Expected phone, flight and pickup time are read from that row at run time; nothing customer-specific is stored here.
 * Exits 0 on PASS, 1 on any failed check or console error, 2 on missing configuration.
 */
const BASE = process.env.PROBE_BASE_URL || 'https://console.futurelimo.website';
const PROBE_IDENTITY = process.env.PROBE_IDENTITY;
const PROBE_PASSWORD = process.env.PROBE_PASSWORD;
const TARGET = process.env.PROBE_PASSENGER;
if (!PROBE_IDENTITY || !PROBE_PASSWORD || !TARGET) {
    console.error('Set PROBE_IDENTITY, PROBE_PASSWORD and PROBE_PASSENGER (see the header of this file).');
    process.exit(2);
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function token() {
    return new Promise((resolve, reject) => {
        const req = http.request('http://127.0.0.1:8000/int/v1/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json' } }, (res) => {
            let b = ''; res.on('data', (c) => (b += c)); res.on('end', () => resolve(JSON.parse(b).token));
        });
        req.on('error', reject);
        req.write(JSON.stringify({ identity: PROBE_IDENTITY, password: PROBE_PASSWORD }));
        req.end();
    });
}

(async () => {
    const tok = await token();
    if (!tok) throw new Error('no token');
    const chrome = spawn('google-chrome-stable', ['--headless=new', '--no-sandbox', '--disable-gpu', '--remote-debugging-port=9223', '--disable-dev-shm-usage', '--window-size=1600,1000', 'about:blank']);
    await sleep(2500);
    const targets = await new Promise((res, rej) => http.get('http://127.0.0.1:9223/json', (r) => { let d = ''; r.on('data', (c) => (d += c)); r.on('end', () => res(JSON.parse(d))); }).on('error', rej));
    const ws = new WebSocket(targets.find((t) => t.type === 'page').webSocketDebuggerUrl);
    let id = 1; const errors = []; let currentStep = 'load';
    ws.addEventListener('message', (e) => {
        const m = JSON.parse(e.data);
        if (m.method === 'Runtime.exceptionThrown') {
            const d = m.params.exceptionDetails;
            const at = (d.stackTrace?.callFrames || []).slice(0, 3).map((f) => `${f.functionName || '?'}@${f.url.split('/').pop()}:${f.lineNumber}`).join(' < ');
            errors.push('[' + currentStep + '] EXCEPTION: ' + (d.exception?.description || d.text).split('\n')[0] + (at ? ' (at ' + at + ')' : '') + (d.url ? ' {' + d.url.replace(BASE, '') + '}' : ''));
        }
        if (m.method === 'Runtime.consoleAPICalled' && m.params.type === 'error') errors.push('[' + currentStep + '] console.error: ' + m.params.args.map((a) => a.value ?? a.description).join(' ').slice(0, 300));
        if (m.method === 'Log.entryAdded' && m.params.entry.level === 'error') errors.push('[' + currentStep + '] log: ' + m.params.entry.text.slice(0, 200) + ' ' + (m.params.entry.url || ''));
    });
    const send = (method, params = {}) => new Promise((resolve) => {
        const rid = id++;
        const h = (e) => { const m = JSON.parse(e.data); if (m.id === rid) { ws.removeEventListener('message', h); resolve(m.result); } };
        ws.addEventListener('message', h); ws.send(JSON.stringify({ id: rid, method, params }));
    });
    const ev = async (expr) => (await send('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true })).result.value;
    await new Promise((r) => (ws.onopen = r));
    await send('Runtime.enable'); await send('Page.enable'); await send('Log.enable'); await sleep(3000); await send('Page.navigate', { url: BASE + '/auth' }); await sleep(8000); currentStep = 'auth-bootstrap';
    await ev(`localStorage.setItem('ember_simple_auth-session', JSON.stringify({authenticated:{authenticator:'authenticator:fleetbase',token:'${tok}',type:'admin'}}))`);

    const J = (v) => JSON.stringify(v);
    const menuState = `(() => {
        const m = document.querySelector('.dispatch-grid-context-menu');
        if (!m) return { open: false };
        const r = m.getBoundingClientRect();
        return { open: true, left: Math.round(r.left), top: Math.round(r.top), right: Math.round(r.right), bottom: Math.round(r.bottom), vw: innerWidth, vh: innerHeight,
                 bg: getComputedStyle(m).backgroundColor, header: m.querySelector('.font-semibold')?.innerText,
                 items: [...m.querySelectorAll('[role=menuitem]')].map(b => b.innerText.trim() + (b.disabled ? ' (disabled)' : '')) };
    })()`;
    const rightClick = (rowIndex, x, y) => ev(`(() => {
        const row = document.querySelectorAll('.dispatch-grid-row')[${rowIndex}];
        if (!row) return 'NO ROW';
        const r = row.getBoundingClientRect();
        const cx = ${x} ?? (r.left + 200), cy = ${y} ?? (r.top + r.height / 2);
        const target = row.querySelector('td') || row;
        target.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, button: 2, clientX: cx, clientY: cy }));
        const e = new MouseEvent('contextmenu', { bubbles: true, cancelable: true, button: 2, clientX: cx, clientY: cy });
        target.dispatchEvent(e);
        return { defaultPrevented: e.defaultPrevented, x: Math.round(cx), y: Math.round(cy), rowText: row.innerText.replace(/\\s+/g, ' ').slice(0, 60) };
    })()`);
    const clickItem = (id) => ev(`(() => { const b = document.querySelector('.dispatch-grid-context-menu [data-action="${id}"]'); if (!b) return 'MISSING ${id}'; b.click(); return 'ok'; })()`);
    const modalInfo = `(() => {
        const vis = (el) => el && el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden';
        const modal = [...document.querySelectorAll('.flb--default-modal')].filter(vis).pop();
        if (!modal) return { modal: false };
        return { modal: true, cls: modal.className.toString().slice(0, 50), title: (modal.querySelector('.modal-title, h1, h2, h3, h4, header')?.innerText || '').trim().slice(0, 60),
                 buttons: [...modal.querySelectorAll('button')].filter(vis).map(b => b.innerText.trim()).filter(Boolean).slice(0, 8) };
    })()`;
    // Only ever clicks a button whose text is exactly "Cancel" (the decline button), never an accept button.
    const declineModal = () => ev(`(() => {
        const vis = (el) => el && el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden';
        const btn = [...document.querySelectorAll('button')].filter(vis).find(b => b.innerText.trim() === 'Cancel');
        if (!btn) return 'NO CANCEL BUTTON';
        btn.click(); return 'ok';
    })()`);
    const log = (label, v) => { console.log(label.padEnd(36), typeof v === 'string' ? v : J(v)); currentStep = 'after ' + label.trim(); };
    const failures = [];
    const check = (label, ok, detail) => { if (!ok) failures.push(label + (detail === undefined ? '' : ' -> ' + J(detail))); return ok; };
    const EXPECTED_ITEMS = ['Quick Edit', 'Edit Reservation', 'Driver / Assign Chauffeur', 'App Dispatch', 'Copy Trip', 'Copy as Return', 'Email', 'Fax',
        'Print Trip Sheet / Greeting Sign', 'Flight Tracker', 'Settle Payment', 'Reservation & Dispatch Logs', 'Cancel Trip'];

    // Capture window.open instead of opening real windows (Print / Flight Tracker).
    const stubOpen = `(() => { window.__opened = []; window.open = (url, name, feat) => { const doc = { html: '', open(){}, write(h){ this.html += h; }, close(){} }; window.__opened.push({ url, doc }); return { document: doc, focus(){}, print(){} }; }; return 'stubbed'; })()`;

    await send('Page.navigate', { url: BASE + '/fleet-ops?date=all' });
    await sleep(9000);
    log('rows', await ev(`document.querySelectorAll('.dispatch-grid-row').length`));

    log('1. right-click row 0', await rightClick(0, null, null)); await sleep(400);
    const firstMenu = await ev(menuState);
    log('   menu', firstMenu);
    const itemNames = (firstMenu.items || []).map((i) => i.replace(/ \(disabled\)$/, ''));
    check('menu has all 13 items in order', J(itemNames) === J(EXPECTED_ITEMS), itemNames);
    log('   13 items present', itemNames.length === 13 && J(itemNames) === J(EXPECTED_ITEMS));
    await ev(`document.activeElement.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))`); await sleep(300);
    log('2. Esc closes', await ev(menuState));

    await rightClick(0, null, null); await sleep(300);
    await ev(`document.querySelector('.dispatch-grid-toolbar').dispatchEvent(new MouseEvent('mousedown', { bubbles: true }))`); await sleep(300);
    log('3. outside click closes', await ev(menuState));

    await rightClick(0, null, null); await sleep(300);
    await ev(`document.querySelector('.dispatch-grid-table-container').dispatchEvent(new Event('scroll'))`); await sleep(300);
    log('4. scroll closes', await ev(menuState));

    log('5. right-click near bottom-right', await rightClick(0, 1590, 990)); await sleep(300);
    log('   menu stays on screen', await ev(menuState));
    await rightClick(1, null, null); await sleep(300);
    log('6. right-click another row (moves)', await ev(menuState));
    await ev(`document.activeElement.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))`); await sleep(300);

    // Target row from PROBE_PASSENGER; expected values are read from the row itself.
    const findTarget = `[...document.querySelectorAll('.dispatch-grid-row')].findIndex(r => r.innerText.includes(${J(TARGET)}))`;
    const idx = await ev(findTarget);
    log('target row index', idx);
    if (!check('target passenger row found', idx >= 0, TARGET)) { console.log('RESULT: FAIL'); ws.close(); chrome.kill(); process.exit(1); }
    // The grid's time column uses native Date getters (browser zone = TZ above), e.g. "07:04 PM" -> "7:04 PM".
    const target = await ev(`(() => { const cells = [...document.querySelectorAll('.dispatch-grid-row')][${idx}].querySelectorAll('td');
        return { time: cells[0]?.innerText.trim().replace(/^0/, ''), phoneDigits: (cells[2]?.innerText || '').replace(/\\D/g, '') }; })()`);

    await ev(stubOpen);
    await rightClick(idx, null, null); await sleep(300); await clickItem('flight'); await sleep(500);
    const openedUrls = await ev(`window.__opened.map(o => o.url)`);
    log('7. Flight Tracker opens', openedUrls);
    const flightUrl = (openedUrls || []).find((u) => /flightaware\.com\/live\/flight\//.test(u || '')) || null;
    const flightCode = flightUrl ? decodeURIComponent(flightUrl.split('/').pop()) : null;
    check('flight tracker opens FlightAware for the target row', !!flightCode, openedUrls);
    log('   menu closed after action', await ev(menuState));

    await rightClick(idx, null, null); await sleep(300); await clickItem('print'); await sleep(500);
    const sheet8 = await ev(`(() => { const h = (window.__opened.at(-1) || {}).doc?.html || ''; return { opened: !!h, bytes: h.length, hasPassenger: h.includes(${J(TARGET)}), hasFlight: !!${J(flightCode)} && h.includes(${J(flightCode)}), hasGreeting: h.includes('class="sign"'), printsOnLoad: h.includes('window.print()'), hasPhone: !!${J(target.phoneDigits)} && h.replace(/\\D/g, '').includes(${J(target.phoneDigits)}), pickupEt: (h.match(/Pickup time<\\/th><td>([^<]*)/) || [null, null])[1] }; })()`);
    log('8. Print trip sheet', sheet8);
    check('print sheet has passenger, phone, flight, greeting sign', sheet8.opened && sheet8.hasPassenger && sheet8.hasPhone && sheet8.hasFlight && sheet8.hasGreeting && sheet8.printsOnLoad, sheet8);

    { const sheet = await ev(`(() => { const h = (window.__opened.at(-1) || {}).doc?.html || ''; return (h.match(/Pickup time<\\/th><td>([^<]*)/) || [null, null])[1]; })()`);
      check('print sheet pickup time is Eastern and matches the grid', !!sheet && sheet.endsWith(`, ${target.time} ET`), { sheet, grid: target.time }); }
    await rightClick(idx, null, null); await sleep(300); await clickItem('quick-edit'); await sleep(3000);
    log('9. Quick Edit modal', await ev(`(() => { const f = document.querySelector('.dispatch-grid-quick-edit'); if (!f) return 'NOT OPEN'; return { title: f.querySelector('.text-\\\\[11px\\\\]')?.innerText, status: f.querySelector('.dispatch-grid-quick-edit-status')?.selectedOptions[0]?.innerText, statusOptions: [...f.querySelectorAll('.dispatch-grid-quick-edit-status option')].map(o => o.innerText), driverTrigger: f.querySelectorAll('.ember-power-select-trigger')[0]?.innerText.trim(), vehicleTrigger: f.querySelectorAll('.ember-power-select-trigger')[1]?.innerText.trim(), time: f.querySelector('.dispatch-grid-quick-edit-time')?.value }; })()`));
    await declineModal(); await sleep(500);
    log('   Cancel closes (no save)', await ev(`!!document.querySelector('.dispatch-grid-quick-edit')`));

    await rightClick(idx, null, null); await sleep(300); await clickItem('logs'); await sleep(3500);
    log('10. Logs drawer', await ev(`(() => { const d = document.querySelector('.dispatch-grid-logs'); if (!d) return 'NOT OPEN'; return [...d.querySelectorAll('.dispatch-grid-log-entry')].map(e => e.innerText.replace(/\\s+/g, ' ').trim().slice(0, 90)); })()`));
    await ev(`document.querySelector('.dispatch-grid-logs [aria-label=Close]').click()`); await sleep(400);

    await rightClick(idx, null, null); await sleep(300); await clickItem('assign-driver'); await sleep(3000);
    log('11. Assign Chauffeur modal', await ev(modalInfo));
    log('    decline', await declineModal()); await sleep(800);

    await rightClick(idx, null, null); await sleep(300); await clickItem('cancel'); await sleep(2500);
    log('12. Cancel Trip confirm', await ev(modalInfo));
    log('    decline (NOT cancelling)', await declineModal()); await sleep(800);
    log('    order status unchanged', await ev(`[...document.querySelectorAll('.dispatch-grid-row')][${idx}]?.getAttribute('data-status')`));

    await rightClick(idx, null, null); await sleep(300); await clickItem('edit-reservation'); await sleep(6000);
    log('13. Edit Reservation', await ev(`({ url: location.pathname, ...(${modalInfo}) })`));
    log('    decline', await declineModal()); await sleep(800);
    await send('Page.navigate', { url: BASE + '/fleet-ops?date=all' }); await sleep(8000);

    await rightClick(idx, null, null); await sleep(300); await clickItem('copy-return'); await sleep(6000);
    log('14. Copy as Return', await ev(`(() => {
        const field = (name) => { const l = [...document.querySelectorAll('label')].find(x => x.innerText.trim() === name); return l ? (l.parentElement.parentElement.querySelector('.ember-power-select-trigger')?.innerText || '').replace(/\\s+/g, ' ').trim().slice(0, 70) : null; };
        return { url: location.pathname, pickup: field('Pickup'), dropoff: field('Dropoff') };
    })()`));
    await send('Page.navigate', { url: BASE + '/fleet-ops?date=all' }); await sleep(8000);
    await rightClick(idx, null, null); await sleep(300); await clickItem('copy-trip'); await sleep(6000);
    log('15. Copy Trip', await ev(`(() => {
        const field = (name) => { const l = [...document.querySelectorAll('label')].find(x => x.innerText.trim() === name); return l ? (l.parentElement.parentElement.querySelector('.ember-power-select-trigger')?.innerText || '').replace(/\\s+/g, ' ').trim().slice(0, 70) : null; };
        return { url: location.pathname, pickup: field('Pickup'), dropoff: field('Dropoff') };
    })()`));
    await send('Page.navigate', { url: BASE + '/fleet-ops?date=all' }); await sleep(8000);

    // ---------------------------------------------------------------- Phase 2: Email, App Dispatch, Settle Payment, Fax
    // Opens each modal and closes it with Cancel/Esc. Never presses Send, Dispatch or Save Payment.
    console.log('\n--- PHASE 2 ---');
    const idx2 = await ev(findTarget);
    const isOpen = (cls) => ev(`!!document.querySelector('.${cls}')`);
    const notice = (cls) => `document.querySelector('.${cls} .dispatch-grid-modal-notice')?.innerText.trim() || null`;
    const pressEsc = (cls) => ev(`document.querySelector('.${cls}').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))`);

    await rightClick(idx2, null, null); await sleep(300); await clickItem('email'); await sleep(3500);
    const email1 = await ev(`(() => { const f = document.querySelector('.dispatch-grid-email'); if (!f) return 'NOT OPEN'; const sel = f.querySelector('.dispatch-grid-email-template');
        return { templates: [...sel.options].map(o => o.innerText.trim()), selected: sel.selectedOptions[0]?.innerText.trim(), to: f.querySelector('.dispatch-grid-email-to').value,
                 subject: f.querySelector('.dispatch-grid-email-subject').value, bodyStart: f.querySelector('.dispatch-grid-email-body').value.split('\\n').slice(0, 6).join(' / '),
                 notice: ${notice('dispatch-grid-email')}, buttons: [...f.querySelectorAll('button')].map(b => b.innerText.trim()).filter(Boolean) }; })()`);
    log('16. Email modal', email1);
    check('email opens with 3 templates', J(email1.templates) === J(['Reservation Confirmation', 'Passenger Receipt', 'Chauffeur Trip Sheet']), email1);
    check('email subject/body pre-filled', /Reservation Confirmation/.test(email1.subject || '') && (email1.bodyStart || '').includes(TARGET), email1);
    check('email shows SMTP pending notice', /SMTP App Password pending/.test(email1.notice || ''), email1.notice);
    // Must match the grid's Eastern time, independent of the console's Intl polyfill (which renders UTC).
    check('email pickup time is Eastern and matches the grid', new RegExp(`Pickup time: [A-Z][a-z]{2}, .*, ${target.time} ET`).test(email1.bodyStart || ''), { body: email1.bodyStart, grid: target.time });
    await ev(`(() => { const sel = document.querySelector('.dispatch-grid-email-template'); sel.value = 'chauffeur_trip_sheet'; sel.dispatchEvent(new Event('change', { bubbles: true })); })()`); await sleep(400);
    const email2 = await ev(`({ to: document.querySelector('.dispatch-grid-email-to').value, subject: document.querySelector('.dispatch-grid-email-subject').value })`);
    log('    switch to Chauffeur Trip Sheet', email2);
    check('chauffeur template re-fills subject', /^Trip Sheet /.test(email2.subject || ''), email2);
    log('    Cancel', await declineModal()); await sleep(400);
    check('email cancel closes', !(await isOpen('dispatch-grid-email')));
    log('    closed (nothing sent)', !(await isOpen('dispatch-grid-email')));

    await rightClick(idx2, null, null); await sleep(300); await clickItem('app-dispatch'); await sleep(3500);
    const ad = await ev(`(() => { const f = document.querySelector('.dispatch-grid-app-dispatch'); if (!f) return 'NOT OPEN';
        return { notice: ${notice('dispatch-grid-app-dispatch')}, buttons: [...f.querySelectorAll('button')].map(b => b.innerText.trim()).filter(Boolean),
                 hasDispatchButton: !!f.querySelector('.dispatch-grid-app-dispatch-confirm'), sms: f.querySelector('.dispatch-grid-app-dispatch-sms')?.innerText.trim() || null }; })()`);
    log('17. App Dispatch modal', ad);
    check('app dispatch opens', ad !== 'NOT OPEN', ad);
    // Either state is valid depending on the order: no chauffeur -> notice + Assign Chauffeur; chauffeur -> Dispatch + SMS line.
    const noDriverState = /No chauffeur is assigned/.test(ad.notice || '') && !ad.hasDispatchButton && ad.buttons.includes('Assign Chauffeur');
    const driverState = !ad.notice && ad.hasDispatchButton && /^(Text the trip details to|No SMS:)/.test(ad.sms || '');
    check('app dispatch shows no-chauffeur notice or Dispatch + SMS line', noDriverState || driverState, ad);
    log('    Cancel', await declineModal()); await sleep(400);
    check('app dispatch cancel closes', !(await isOpen('dispatch-grid-app-dispatch')));
    log('    closed (nothing dispatched)', !(await isOpen('dispatch-grid-app-dispatch')));

    await rightClick(idx2, null, null); await sleep(300); await clickItem('settle-payment'); await sleep(3500);
    const pay = await ev(`(() => { const f = document.querySelector('.dispatch-grid-payment'); if (!f) return 'NOT OPEN';
        const opts = (c) => [...f.querySelectorAll(c + ' option')].map(o => o.innerText.trim());
        return { statuses: opts('.dispatch-grid-payment-status'), methods: opts('.dispatch-grid-payment-method'), status: f.querySelector('.dispatch-grid-payment-status').selectedOptions[0]?.innerText,
                 method: f.querySelector('.dispatch-grid-payment-method').selectedOptions[0]?.innerText, amount: f.querySelector('.dispatch-grid-payment-amount').value,
                 hasReference: !!f.querySelector('.dispatch-grid-payment-reference'), last: f.querySelector('.dispatch-grid-payment-last')?.innerText.trim() || null }; })()`);
    log('18. Settle Payment modal', pay);
    check('payment statuses', J(pay.statuses) === J(['Paid', 'Authorized', 'Pending', 'Comp']), pay);
    check('payment methods', J(pay.methods) === J(['Card', 'Cash', 'Corporate Account', 'Zelle/Venmo']), pay);
    check('payment has amount + reference fields', pay.hasReference && pay.amount !== undefined, pay);
    await pressEsc('dispatch-grid-payment'); await sleep(400);
    check('payment Esc closes', !(await isOpen('dispatch-grid-payment')));
    log('    Esc closes (nothing saved)', !(await isOpen('dispatch-grid-payment')));
    await rightClick(idx2, null, null); await sleep(300); await clickItem('settle-payment'); await sleep(3000);
    log('    reopen + Cancel', await declineModal()); await sleep(400);
    check('payment cancel closes', !(await isOpen('dispatch-grid-payment')));

    await ev(stubOpen);
    await rightClick(idx2, null, null); await sleep(300); await clickItem('fax'); await sleep(2500);
    const fax = await ev(`(() => { const f = document.querySelector('.dispatch-grid-fax'); if (!f) return 'NOT OPEN';
        return { notice: ${notice('dispatch-grid-fax')}, documents: [...f.querySelectorAll('.dispatch-grid-fax-document option')].map(o => o.innerText.trim()),
                 hasNumber: !!f.querySelector('.dispatch-grid-fax-number'), printInstead: !!f.querySelector('.dispatch-grid-fax-print'), sendDisabled: f.querySelector('.dispatch-grid-fax-send')?.disabled }; })()`);
    log('19. Fax modal', fax);
    check('fax documents', J(fax.documents) === J(['Trip Sheet', 'Confirmation']), fax);
    check('fax not-configured notice + print fallback', /Fax gateway not configured/.test(fax.notice || '') && fax.printInstead && fax.sendDisabled === true, fax);
    await ev(`document.querySelector('.dispatch-grid-fax-print').click()`); await sleep(600);
    const faxPrint = await ev(`(() => { const h = (window.__opened.at(-1) || {}).doc?.html || ''; return { printOpened: h.includes('Trip Sheet') && h.includes(${J(TARGET)}), faxClosed: !document.querySelector('.dispatch-grid-fax') }; })()`);
    log('    Print Trip Sheet instead', faxPrint);
    check('fax print fallback opens trip sheet and closes modal', faxPrint.printOpened && faxPrint.faxClosed, faxPrint);
    await rightClick(idx2, null, null); await sleep(300); await clickItem('fax'); await sleep(2000);
    log('    reopen + Cancel', await declineModal()); await sleep(400);
    check('fax cancel closes', !(await isOpen('dispatch-grid-fax')));
    log('    closed (nothing faxed)', !(await isOpen('dispatch-grid-fax')));

    await sleep(1000);
    console.log('\nERRORS (' + errors.length + '):');
    [...new Set(errors)].forEach((e) => console.log(' -', e));
    errors.forEach((e) => failures.push('console: ' + e));
    console.log('\nCHECK FAILURES (' + failures.length + '):');
    failures.forEach((f) => console.log(' -', f));
    console.log(failures.length === 0 ? '\nRESULT: PASS' : '\nRESULT: FAIL');
    ws.close(); chrome.kill();
    process.exit(failures.length === 0 ? 0 : 1);
})().catch((e) => { console.error(e); process.exit(1); });
