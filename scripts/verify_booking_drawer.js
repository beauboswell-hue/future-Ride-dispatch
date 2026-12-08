const { spawn } = require('child_process');
const http = require('http');

// Console login comes from the environment; never commit credentials.
//   PROBE_IDENTITY=<console login> PROBE_PASSWORD=<password> node scripts/verify_booking_drawer.js
const PROBE_IDENTITY = process.env.PROBE_IDENTITY;
const PROBE_PASSWORD = process.env.PROBE_PASSWORD;
if (!PROBE_IDENTITY || !PROBE_PASSWORD) {
    console.error('Set PROBE_IDENTITY and PROBE_PASSWORD to the console login to use.');
    process.exit(2);
}

async function getAuthToken() {
    return new Promise((resolve, reject) => {
        const req = http.request('http://127.0.0.1:8000/int/v1/auth/login', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' }
        }, (res) => {
            let body = '';
            res.on('data', chunk => body += chunk);
            res.on('end', () => {
                try {
                    const parsed = JSON.parse(body);
                    resolve(parsed.token);
                } catch (e) {
                    reject(new Error('Failed to parse login: ' + body));
                }
            });
        });
        req.on('error', reject);
        req.write(JSON.stringify({ identity: PROBE_IDENTITY, password: PROBE_PASSWORD }));
        req.end();
    });
}

async function main() {
    console.log('Obtaining authentication token...');
    const token = await getAuthToken();

    console.log('Launching headless Chrome...');
    const chrome = spawn('google-chrome-stable', [
        '--headless=new',
        '--no-sandbox',
        '--disable-gpu',
        '--disable-web-security',
        '--remote-debugging-port=9223',
        '--disable-dev-shm-usage',
        'https://console.futurelimo.website/auth'
    ]);
    await new Promise(r => setTimeout(r, 2000));

    const targets = await new Promise((resolve, reject) => {
        http.get('http://127.0.0.1:9223/json', (res) => {
            let data = '';
            res.on('data', chunk => data += chunk);
            res.on('end', () => resolve(JSON.parse(data)));
        }).on('error', reject);
    });

    const pageTarget = targets.find(t => t.type === 'page' && !t.url.startsWith('chrome-extension')) || targets.find(t => t.type === 'page');
    const ws = new WebSocket(pageTarget.webSocketDebuggerUrl);
    let id = 1;
    function send(method, params = {}) {
        return new Promise((resolve) => {
            const reqId = id++;
            const handler = (event) => {
                const msg = JSON.parse(event.data);
                if (msg.id === reqId) {
                    ws.removeEventListener('message', handler);
                    resolve(msg.result);
                }
            };
            ws.addEventListener('message', handler);
            ws.send(JSON.stringify({ id: reqId, method, params }));
        });
    }
    await new Promise(r => ws.onopen = r);
    await send('Runtime.enable');
    await send('Page.enable');

    console.log('Injecting session and navigating to Orders view...');
    await send('Runtime.evaluate', {
        expression: `
            window.localStorage.setItem('ember_simple_auth-session', JSON.stringify({
                authenticated: {
                    authenticator: 'authenticator:fleetbase',
                    token: '${token}',
                    type: 'admin'
                }
            }));
        `
    });

    await send('Page.navigate', { url: 'https://console.futurelimo.website/fleet-ops/operations/orders?layout=grid' });
    await new Promise(r => setTimeout(r, 7000));

    console.log('\n--- 1. VERIFYING TOP-BAR BOOKING BUTTON ---');
    const buttonCheck = await send('Runtime.evaluate', {
        expression: `
            (() => {
                const btn = document.getElementById('ops-booking-button');
                const switchContainer = btn ? btn.closest('.next-map-container-view-switch') : null;
                const gridBtn = document.getElementById('ops-grid-view-button');
                return {
                    buttonFound: !!btn,
                    buttonText: btn ? btn.innerText.trim() : null,
                    insideViewSwitch: !!switchContainer,
                    isNextToGridBtn: btn && gridBtn ? (btn.previousElementSibling === gridBtn || btn.parentElement === gridBtn.parentElement || btn.closest('.btn-wrapper')?.previousElementSibling === gridBtn) : false,
                    buttonClasses: btn ? btn.className : null,
                    parentClasses: btn && btn.parentElement ? btn.parentElement.className : null
                };
            })()
        `,
        returnByValue: true
    });
    console.log('Top-bar button check:', JSON.stringify(buttonCheck.result.value, null, 2));

    if (!buttonCheck.result.value.buttonFound) {
        console.error('FAIL: #ops-booking-button not found in DOM!');
        process.exit(1);
    }

    console.log('\n--- 2. VERIFY INITIAL DRAWER STATE (CLOSED) ---');
    const initialDrawerCheck = await send('Runtime.evaluate', {
        expression: `
            (() => {
                const drawer = document.querySelector('.future-limo-drawer-panel');
                const backdrop = document.querySelector('.future-limo-drawer-backdrop');
                return {
                    drawerPresent: !!drawer,
                    backdropPresent: !!backdrop
                };
            })()
        `,
        returnByValue: true
    });
    console.log('Initial drawer state:', JSON.stringify(initialDrawerCheck.result.value, null, 2));

    console.log('\n--- 3. CLICKING TOP-BAR BOOKING BUTTON ---');
    await send('Runtime.evaluate', {
        expression: `document.getElementById('ops-booking-button').click()`
    });
    await new Promise(r => setTimeout(r, 1000));

    const openedDrawerCheck = await send('Runtime.evaluate', {
        expression: `
            (() => {
                const drawer = document.querySelector('.future-limo-drawer-panel');
                const backdrop = document.querySelector('.future-limo-drawer-backdrop');
                const iframe = drawer ? drawer.querySelector('iframe') : null;
                const closeBtn = drawer ? drawer.querySelector('button[aria-label="Close Booking"]') : null;
                const headerText = drawer ? drawer.querySelector('.font-semibold')?.innerText : null;
                const rect = drawer ? drawer.getBoundingClientRect() : null;
                return {
                    drawerPresent: !!drawer,
                    backdropPresent: !!backdrop,
                    headerText,
                    iframeSrc: iframe ? iframe.src : null,
                    iframeTitle: iframe ? iframe.title : null,
                    closeBtnFound: !!closeBtn,
                    drawerRect: rect ? {
                        top: rect.top,
                        right: rect.right,
                        bottom: rect.bottom,
                        width: rect.width,
                        height: rect.height,
                        visible: rect.width > 0 && rect.height > 0
                    } : null
                };
            })()
        `,
        returnByValue: true
    });
    console.log('Opened drawer state:', JSON.stringify(openedDrawerCheck.result.value, null, 2));

    if (!openedDrawerCheck.result.value.drawerPresent) {
        console.error('FAIL: Drawer did not open when #ops-booking-button was clicked!');
        process.exit(1);
    }

    console.log('\n--- 4. CLOSING DRAWER VIA CLOSE BUTTON ---');
    await send('Runtime.evaluate', {
        expression: `
            (() => {
                const closeBtn = document.querySelector('.future-limo-drawer-panel button[aria-label="Close Booking"]');
                if (closeBtn) closeBtn.click();
            })()
        `
    });
    await new Promise(r => setTimeout(r, 800));

    const closedDrawerCheck = await send('Runtime.evaluate', {
        expression: `
            (() => {
                const drawer = document.querySelector('.future-limo-drawer-panel');
                const backdrop = document.querySelector('.future-limo-drawer-backdrop');
                return {
                    drawerPresent: !!drawer,
                    backdropPresent: !!backdrop
                };
            })()
        `,
        returnByValue: true
    });
    console.log('Closed drawer state:', JSON.stringify(closedDrawerCheck.result.value, null, 2));

    if (closedDrawerCheck.result.value.drawerPresent) {
        console.error('FAIL: Drawer did not close when close button was clicked!');
        process.exit(1);
    }

    console.log('\n--- 5. OPENING AGAIN AND CLOSING VIA BACKDROP CLICK ---');
    await send('Runtime.evaluate', {
        expression: `document.getElementById('ops-booking-button').click()`
    });
    await new Promise(r => setTimeout(r, 800));

    const reOpenedCheck = await send('Runtime.evaluate', {
        expression: `!!document.querySelector('.future-limo-drawer-panel')`,
        returnByValue: true
    });
    console.log('Re-opened drawer:', reOpenedCheck.result.value);

    await send('Runtime.evaluate', {
        expression: `
            (() => {
                const backdrop = document.querySelector('.future-limo-drawer-backdrop');
                if (backdrop) backdrop.click();
            })()
        `
    });
    await new Promise(r => setTimeout(r, 800));

    const backdropCloseCheck = await send('Runtime.evaluate', {
        expression: `
            (() => {
                const drawer = document.querySelector('.future-limo-drawer-panel');
                const backdrop = document.querySelector('.future-limo-drawer-backdrop');
                return {
                    drawerPresent: !!drawer,
                    backdropPresent: !!backdrop
                };
            })()
        `,
        returnByValue: true
    });
    console.log('After backdrop click state:', JSON.stringify(backdropCloseCheck.result.value, null, 2));

    if (backdropCloseCheck.result.value.drawerPresent) {
        console.error('FAIL: Drawer did not close when backdrop was clicked!');
        process.exit(1);
    }

    console.log('\n--- 6. OPENING AGAIN AND CLOSING VIA ESCAPE KEY ---');
    await send('Runtime.evaluate', {
        expression: `document.getElementById('ops-booking-button').click()`
    });
    await new Promise(r => setTimeout(r, 800));

    await send('Runtime.evaluate', {
        expression: `
            window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27, which: 27, bubbles: true }))
        `
    });
    await new Promise(r => setTimeout(r, 800));

    const escCloseCheck = await send('Runtime.evaluate', {
        expression: `
            (() => {
                const drawer = document.querySelector('.future-limo-drawer-panel');
                const backdrop = document.querySelector('.future-limo-drawer-backdrop');
                return {
                    drawerPresent: !!drawer,
                    backdropPresent: !!backdrop
                };
            })()
        `,
        returnByValue: true
    });
    console.log('After Escape key press state:', JSON.stringify(escCloseCheck.result.value, null, 2));

    if (escCloseCheck.result.value.drawerPresent) {
        console.error('FAIL: Drawer did not close on Escape key press!');
        process.exit(1);
    }

    console.log('\n--- 7. TESTING DIRECT BUTTON TOGGLING (CLICK TO OPEN, CLICK TO CLOSE) ---');
    // Ensure closed
    let state = await send('Runtime.evaluate', {
        expression: `!!document.querySelector('.future-limo-drawer-panel')`,
        returnByValue: true
    });
    console.log('Initially closed:', !state.result.value);

    // Click 1: Open
    console.log('Clicking #ops-booking-button to open...');
    await send('Runtime.evaluate', { expression: `document.getElementById('ops-booking-button').click()` });
    await new Promise(r => setTimeout(r, 600));
    state = await send('Runtime.evaluate', {
        expression: `
            (() => {
                const panel = document.querySelector('.future-limo-drawer-panel');
                const iframe = panel ? panel.querySelector('iframe') : null;
                return {
                    open: !!panel,
                    src: iframe ? iframe.src : null
                };
            })()
        `,
        returnByValue: true
    });
    console.log('After click 1 (should be open):', state.result.value);
    if (!state.result.value.open) {
        console.error('FAIL: Button did not open drawer on click 1!');
        process.exit(1);
    }
    if (state.result.value.src !== 'https://future.limo/' && state.result.value.src !== 'https://future.limo') {
        console.error('FAIL: iframe src is not exclusively https://future.limo! Got:', state.result.value.src);
        process.exit(1);
    }

    // Click 2: Close
    console.log('Clicking #ops-booking-button to toggle close...');
    await send('Runtime.evaluate', { expression: `document.getElementById('ops-booking-button').click()` });
    await new Promise(r => setTimeout(r, 600));
    state = await send('Runtime.evaluate', {
        expression: `!!document.querySelector('.future-limo-drawer-panel')`,
        returnByValue: true
    });
    console.log('After click 2 (should be closed):', !state.result.value);
    if (state.result.value) {
        console.error('FAIL: Button did not toggle drawer closed on click 2!');
        process.exit(1);
    }

    // Click 3: Re-open
    console.log('Clicking #ops-booking-button to toggle open again...');
    await send('Runtime.evaluate', { expression: `document.getElementById('ops-booking-button').click()` });
    await new Promise(r => setTimeout(r, 600));
    state = await send('Runtime.evaluate', {
        expression: `!!document.querySelector('.future-limo-drawer-panel')`,
        returnByValue: true
    });
    console.log('After click 3 (should be open again):', state.result.value);
    if (!state.result.value) {
        console.error('FAIL: Button did not toggle drawer open on click 3!');
        process.exit(1);
    }

    // Click 4: Close
    console.log('Clicking #ops-booking-button to toggle close again...');
    await send('Runtime.evaluate', { expression: `document.getElementById('ops-booking-button').click()` });
    await new Promise(r => setTimeout(r, 600));
    state = await send('Runtime.evaluate', {
        expression: `!!document.querySelector('.future-limo-drawer-panel')`,
        returnByValue: true
    });
    console.log('After click 4 (should be closed again):', !state.result.value);
    if (state.result.value) {
        console.error('FAIL: Button did not toggle drawer closed on click 4!');
        process.exit(1);
    }

    console.log('\n✓ ALL VERIFICATION CHECKS PASSED SUCCESSFULLY!');
    chrome.kill();
    process.exit(0);
}

main().catch(err => {
    console.error('Error during verification:', err);
    process.exit(1);
});
