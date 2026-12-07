const { spawn } = require('child_process');
const http = require('http');
const BASE = 'https://console.futurelimo.website';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function token() {
    return new Promise((resolve, reject) => {
        const req = http.request('http://127.0.0.1:8000/int/v1/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json' } }, (res) => {
            let b = ''; res.on('data', (c) => (b += c)); res.on('end', () => resolve(JSON.parse(b).token));
        });
        req.on('error', reject);
        req.write(JSON.stringify({ identity: 'admin@fleetbase.io', password: 'password' }));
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
        if (m.method === 'Runtime.exceptionThrown') errors.push('[' + currentStep + '] EXCEPTION: ' + (m.params.exceptionDetails.exception?.description || m.params.exceptionDetails.text).split('\n')[0]);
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

    // Capture window.open instead of opening real windows (Print / Flight Tracker).
    const stubOpen = `(() => { window.__opened = []; window.open = (url, name, feat) => { const doc = { html: '', open(){}, write(h){ this.html += h; }, close(){} }; window.__opened.push({ url, doc }); return { document: doc, focus(){}, print(){} }; }; return 'stubbed'; })()`;

    await send('Page.navigate', { url: BASE + '/fleet-ops?date=all' });
    await sleep(9000);
    log('rows', await ev(`document.querySelectorAll('.dispatch-grid-row').length`));

    log('1. right-click row 0', await rightClick(0, null, null)); await sleep(400);
    log('   menu', await ev(menuState));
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

    // Pick the row for order_xxxxxxxxxx (has "Flight: United UA 123").
    const idx = await ev(`[...document.querySelectorAll('.dispatch-grid-row')].findIndex(r => r.innerText.includes('PASSENGER NAME'))`);
    log('target row index (PASSENGER NAME)', idx);

    await ev(stubOpen);
    await rightClick(idx, null, null); await sleep(300); await clickItem('flight'); await sleep(500);
    log('7. Flight Tracker opens', await ev(`window.__opened.map(o => o.url)`));
    log('   menu closed after action', await ev(menuState));

    await rightClick(idx, null, null); await sleep(300); await clickItem('print'); await sleep(500);
    log('8. Print trip sheet', await ev(`(() => { const h = (window.__opened.at(-1) || {}).doc?.html || ''; return { opened: !!h, bytes: h.length, hasPassenger: h.includes('PASSENGER NAME'), hasFlight: h.includes('UA123'), hasGreeting: h.includes('class="sign"'), printsOnLoad: h.includes('window.print()'), phone: (h.match(/\\(555\\) 555-0100/) || [null])[0] }; })()`));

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
    await send('Page.navigate', { url: BASE + '/fleet-ops?date=all' }); await sleep(6000);
    console.log('\nERRORS (' + errors.length + '):');
    [...new Set(errors)].forEach((e) => console.log(' -', e));
    ws.close(); chrome.kill();
    process.exit(0);
})().catch((e) => { console.error(e); process.exit(1); });
