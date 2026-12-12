const { spawn, execFileSync } = require('node:child_process');
const { mkdirSync, writeFileSync } = require('node:fs');
const { request, createServer } = require('node:http');
const { resolve } = require('node:path');
const { chromium } = require(process.env.NOSQL_PLAYWRIGHT || resolve('vendor-runtime/nosql02-browser/package'));

const root = process.cwd();
const visualChecks = process.env.NOSQL_VISUAL_CHECKS === '1';
const finalChecks = visualChecks || process.env.NOSQL_FINAL_CHECKS === '1';
const output = resolve(visualChecks ? 'docs/nosql/evidence/nosql-04' : finalChecks ? 'docs/nosql/evidence/nosql-03' : 'docs/nosql/evidence');
const visual = require('./nosql04-visual.cjs');
const visualNames = {
    'browser-01-home':'01-home', 'browser-02-catalog':'02-catalog', 'browser-03-search':'03-search',
    'browser-04-product':'04-product', 'browser-05-cart':'06-cart', 'browser-06-checkout':'07-checkout',
    'browser-07-checkout-success':'08-checkout-success', 'browser-08-order-history':'09-order-history',
    'browser-10-realtime-status':'10-realtime-status', 'browser-13-management':'17-product-management',
    'browser-14-mobile-product':'20-mobile-product', 'browser-16-admin-backup':'19-backup',
};
const origin = 'http://127.0.0.1:8092';
const router = resolve('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php');
const children = [8093, 8094].map(port => spawn('php', ['-S', '127.0.0.1:' + port, router], {
    cwd: resolve('public'), env: { ...process.env, APP_URL: origin }, windowsHide: true, stdio: 'ignore',
}));
const proxy = createServer((incoming, outgoing) => {
    const port = incoming.url.split('?')[0].endsWith('/events') ? 8094 : 8093;
    const upstream = request({ hostname: '127.0.0.1', port, method: incoming.method, path: incoming.url, headers: incoming.headers },
        response => {
            outgoing.writeHead(response.statusCode, response.headers);
            response.pipe(outgoing);
        });
    upstream.on('error', () => { if (!outgoing.headersSent) outgoing.writeHead(503); outgoing.end(); });
    outgoing.on('close', () => upstream.destroy());
    incoming.pipe(upstream);
});
const log = [];
const browserIssues = [];
const catalogCode = 'AC-PVN297';
const connection = 'mongodb://127.0.0.1:27018/shop_hoatuoi_nosql_academic?replicaSet=tienRS';
const start = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));

async function go(page, pathname) {
    const response = await page.goto(origin + pathname, { waitUntil: 'domcontentloaded' });
    if (!response || !response.ok()) throw new Error(pathname + ' => ' + response?.status());
}

async function screenshot(page, name, fullPage = false) {
    if (visualChecks) await visual.waitForPaint(page);
    const filename = visualChecks ? visualNames[name] || name : name;
    await page.screenshot({ path: resolve(output, filename + '.png'), fullPage, timeout: 12000 });
    log.push({ screenshot: filename + '.png', url: page.url() });
}

async function login(page, username) {
    await go(page, '/login');
    await page.locator('[name=TenDangNhap]').fill(username);
    await page.locator('[name=MatKhau]').fill(process.env.NOSQL_ACADEMIC_PASSWORD);
    await Promise.all([page.waitForURL(url => !url.pathname.startsWith('/login')), page.locator('#login input[type=submit]').click()]);
}

function mongo(expression) {
    return JSON.parse(execFileSync('mongosh', [connection, '--quiet', '--eval',
        'print(JSON.stringify('+expression+'));'], { encoding:'utf8', windowsHide:true }).trim());
}

function redis(...args) {
    return execFileSync('docker', ['exec', 'flower-nosql-redis-1', 'sh', '-c',
        'REDISCLI_AUTH="$REDIS_PASSWORD" exec redis-cli --raw "$@"', 'sh', ...args],
    { encoding:'utf8', windowsHide:true }).trim();
}

function observe(context) {
    context.on('page', page => {
        page.on('pageerror', error => browserIssues.push({ type:'pageerror', message:error.message, page:page.url() }));
        page.on('response', response => {
            if (response.status() >= 400) browserIssues.push({ type:'http', status:response.status(), url:response.url() });
        });
        page.on('console', entry => {
            if (entry.type() === 'error') browserIssues.push({ type:'console', message:entry.text(), page:page.url() });
        });
    });
}

async function verifyManagement(page) {
    const suffix = Date.now().toString(36);
    const fixture = 'NOSQL03-' + suffix;
    const slug = 'nosql03-' + suffix;
    await go(page, '/admin/categories/create');
    await page.locator('#name').fill(fixture);
    await page.locator('#slug').fill(slug);
    await Promise.all([page.waitForURL('**/admin/categories'), page.locator('form[action$="/admin/categories"] button[type=submit]').click()]);
    const category = mongo('db.categories.findOne({slug:'+JSON.stringify(slug)+'},{name:1})');
    if (!category) throw new Error('Admin category creation did not commit');

    await go(page, '/admin/categories/' + category._id + '/edit');
    await page.locator('#name').fill(fixture + ' updated');
    await Promise.all([page.waitForURL('**/admin/categories'), page.locator('form[action*="/categories/"] button[type=submit]').click()]);
    if (mongo('db.categories.findOne({slug:'+JSON.stringify(slug)+'}).name') !== fixture + ' updated') {
        throw new Error('Admin category update did not commit');
    }
    await go(page, '/admin/products/create');
    await page.locator('#name').fill(fixture);
    await page.locator('#code').fill(fixture);
    await page.locator('#price').fill('100000');
    await page.locator('#image').setInputFiles(resolve('public/images/kt2a5767-1748932933010.jpg'));
    await page.locator('#category_id').selectOption(category._id);
    await page.locator('#stock').fill('3');
    await page.locator('form[data-confirm-form] button[type=submit]').click();
    await Promise.all([page.waitForURL('**/admin/products'), page.locator('[data-confirm-accept]').click()]);
    const product = mongo('db.products.findOne({code:'+JSON.stringify(fixture)+'},{price:1,stock:1})');
    if (!product || product.stock !== 3) throw new Error('Admin product creation did not commit');
    await go(page, '/admin/products/' + product._id + '/edit');
    await page.locator('#price').fill('125000');
    await page.locator('form[data-confirm-form] button[type=submit]').click();
    await Promise.all([page.waitForURL('**/admin/products'), page.locator('[data-confirm-accept]').click()]);
    if (mongo('db.products.findOne({_id:ObjectId('+JSON.stringify(product._id)+')}).price') !== 125000) {
        throw new Error('Admin product update did not commit');
    }
    const image = await page.locator('tr').filter({hasText:fixture}).locator('img').getAttribute('src');
    const uploadedImage = await page.request.get(new URL(image, origin).href);
    if (!uploadedImage.ok()) throw new Error('Uploaded product image: HTTP ' + uploadedImage.status());
    await screenshot(page, 'browser-13-management');
    const csrf = await page.locator('meta[name=csrf-token]').getAttribute('content');
    for (const [collection,id] of [['products', product._id], ['categories', category._id]]) {
        const response = await page.request.delete(origin + '/admin/' + collection + '/' + id,
            {headers:{'X-CSRF-TOKEN':csrf,'Accept':'application/json'}, maxRedirects:0});
        if (![200,302].includes(response.status())) throw new Error('Fixture cleanup failed: ' + collection + ' ' + response.status());
    }
    if (mongo('db.products.countDocuments({code:'+JSON.stringify(fixture)+'})') ||
        mongo('db.categories.countDocuments({slug:'+JSON.stringify(slug)+'})')) {
        throw new Error('Admin fixture survived cleanup');
    }
    log.push({admin_management:'Category create, update and delete. Product create, price update and delete. Fixture cleanup verified.', uploaded_image_http:uploadedImage.status()});
}

async function verifyDemoBackup(browser) {
    const demoOrigin = 'http://127.0.0.1:8096';
    const env = { ...process.env, APP_ENV:'local', APP_URL:demoOrigin,
        MONGODB_DATABASE:'shop_hoatuoi_nosql_demo', NOSQL_REDIS_PREFIX:'flower:' };
    const worker = spawn('php', ['-S', '127.0.0.1:8096', router], {
        cwd:resolve('public'), env, windowsHide:true, stdio:'ignore',
    });
    const context = await browser.newContext({ viewport:{width:1440,height:950} });
    try {
        for (let tries = 0; tries < 25; tries++) {
            const response = await fetch(demoOrigin + '/up').catch(() => null);
            if (response?.ok) break;
            if (tries === 24) throw new Error('Demo backup server did not become ready');
            await start(250);
        }
        const page = await context.newPage();
        await page.goto(demoOrigin + '/login');
        await page.locator('[name=TenDangNhap]').fill('admin.dung@example.test');
        await page.locator('[name=MatKhau]').fill(process.env.FLOWER_DEMO_ADMIN_PASSWORD);
        await Promise.all([page.waitForURL(url => !url.pathname.startsWith('/login')), page.locator('#login input[type=submit]').click()]);
        await page.goto(demoOrigin + '/admin/nosql');
        await page.getByRole('button', {name:'Sao lưu MongoDB demo'}).click();
        await page.getByText('Trạng thái sao lưu MongoDB: queued').waitFor();
        execFileSync('php', ['artisan', 'nosql:backup-work'], { cwd:root, env, windowsHide:true, stdio:'pipe' });
        await page.reload();
        await page.getByText('Trạng thái sao lưu MongoDB: complete').waitFor();
        if (visualChecks) await visual.section(page, '[aria-labelledby="nosql-operations"]');
        await screenshot(page, 'browser-16-admin-backup');
        log.push({backup:{database:'shop_hoatuoi_nosql_demo', state:'complete'}});
    } finally {
        await context.close();
        worker.kill();
    }
}

async function main() {
    mkdirSync(output, { recursive: true });
    await new Promise((done, reject) => proxy.listen(8092, '127.0.0.1', done).on('error', reject));
    for (let tries = 0; tries < 25; tries++) {
        const response = await fetch(origin + '/up').catch(() => null);
        if (response?.ok) break;
        if (tries === 24) throw new Error('PHP servers did not become ready');
        await start(250);
    }
    const browser = await chromium.launch({ executablePath: process.env.NOSQL_CHROME ||
        'C:/Program Files/Google/Chrome/Application/chrome.exe', args: ['--disable-dev-shm-usage'] });
    try {
        const context = await browser.newContext({ viewport: { width: 1440, height: 950 } });
        if (finalChecks) observe(context);
        const page = await context.newPage();
        await go(page, '/');
        await screenshot(page, 'browser-01-home');
        await go(page, '/products');
        await screenshot(page, 'browser-02-catalog');
        await go(page, finalChecks ? '/products?q=Hồng&category_slug=bo-hoa-tuoi&sort=price-asc' : '/products?q=Hồng&sort=price-asc');
        await screenshot(page, 'browser-03-search');
        await login(page, 'academic_01');
        if (visualChecks) {
            const csrf = await page.locator('meta[name=csrf-token]').getAttribute('content');
            const cleared = await page.request.delete(origin + '/cart/items/' + catalogCode, {
                headers:{Accept:'application/json', 'X-CSRF-TOKEN':csrf},
            });
            if (!cleared.ok() && cleared.status() !== 404) throw new Error('Visual-test cart cleanup returned HTTP ' + cleared.status());
        }
        await go(page, '/products/AC-PVN297');
        await screenshot(page, 'browser-04-product');
        if (visualChecks) {
            const title = page.getByRole('heading', {name:'Sản phẩm gợi ý'});
            await title.evaluate(element => element.scrollIntoView({block:'start',behavior:'instant'}));
            await page.waitForFunction(() => [...document.querySelectorAll('.bodywrap h2')].some(element =>
                element.textContent.trim() === 'Sản phẩm gợi ý' && element.getBoundingClientRect().top >= 0 && element.getBoundingClientRect().top < innerHeight / 2));
            await screenshot(page, '05-storefront-recommendations');
        }
        const stock = finalChecks ? mongo('db.products.findOne({code:"AC-PVN297"}).stock') : 0;
        if (finalChecks) {
            const metrics = 'flower:academic:metrics:cache';
            const before = Number(redis('HGET', metrics, 'product_hit') || 0);
            for (let i = 0; i < 2; i++) {
                const info = await page.request.get(origin + '/api/products/' + catalogCode + '/info');
                if (!info.ok()) throw new Error('Product API failed');
            }
            const hitDelta = Number(redis('HGET', metrics, 'product_hit')) - before;
            const ttl = Number(redis('TTL', 'flower:academic:cache:product:' + catalogCode));
            if (hitDelta < 1 || ttl <= 0) throw new Error('Redis product cache did not warm');
            log.push({redis_cache:{key:'flower:academic:cache:product:' + catalogCode, hit_delta:hitDelta, ttl_seconds:ttl}});
        }
        await page.locator('#add-to-cart-form .btn-buyNow').click();
        await page.waitForURL('**/checkout');
        await go(page, '/cart');
        if (finalChecks) {
            const updated = page.waitForResponse(response => response.url().includes('/cart/items/') && response.request().method() !== 'GET');
            await page.locator('.btn-qty-plus:visible').first().click();
            const response = await updated;
            if (!response.ok()) throw new Error('Browser quantity update failed: ' + response.status());
            await page.reload({waitUntil:'domcontentloaded'});
            if (await page.locator('input.cart-quantity-input:visible').first().inputValue() !== '2') throw new Error('Quantity update did not persist');
            log.push({cart_quantity:2});
        }
        await screenshot(page, 'browser-05-cart');
        await go(page, '/checkout');
        await page.locator('[name=receiver_name]').fill('Academic Browser');
        await page.locator('[name=receiver_phone]').fill('0901234567');
        await page.locator('[name=receiver_address]').fill('Academic demo address');
        await page.locator('[name=receiver_name]').focus();
        await page.locator('#cod').check({force:true});
        if (visualChecks) await page.evaluate(() => window.scrollTo({top:0,behavior:'instant'}));
        await screenshot(page, 'browser-06-checkout', visualChecks);
        await page.locator('#checkoutForm').evaluate(form => HTMLFormElement.prototype.submit.call(form));
        await page.waitForURL('**/orders/success');
        await screenshot(page, 'browser-07-checkout-success');
        await go(page, '/account/orders');
        if (visualChecks && await page.locator('.table-orders').evaluate(table => table.scrollWidth > table.parentElement.clientWidth + 1)) {
            throw new Error('Order history action column exceeds its desktop table');
        }
        await screenshot(page, 'browser-08-order-history');
        const href = await page.locator('a.order-code').first().getAttribute('href');
        const orderId = new URL(href).pathname.split('/').pop();
        if (finalChecks) {
            const line = mongo('db.orders.findOne({_id:ObjectId('+JSON.stringify(orderId)+')}).items.find(row=>row.product_code==="AC-PVN297")');
            const after = mongo('db.products.findOne({code:"AC-PVN297"}).stock');
            if (line.quantity !== 2 || stock - after !== 2) throw new Error('MongoDB inventory or order line mismatch');
            log.push({checkout:{orderId, code:catalogCode, quantity:line.quantity, stock_before:stock, stock_after:after}});
        }
        await context.addInitScript(() => {
            const Source = window.EventSource;
            window.EventSource = class extends Source {
                constructor(...args) {
                    super(...args);
                    this.addEventListener('snapshot', () => sessionStorage.setItem('observedSnapshot', 'yes'));
                    this.addEventListener('status', event => sessionStorage.setItem('observedEvent', event.data));
                }
            };
        });
        await go(page, '/account/orders/' + orderId);
        await page.waitForFunction(() => sessionStorage.getItem('observedSnapshot') === 'yes');
        const admin = await browser.newContext({ viewport: { width: 1440, height: visualChecks ? 900 : 950 } });
        if (finalChecks) observe(admin);
        const adminPage = await admin.newPage();
        await login(adminPage, 'academic_admin');
        await go(adminPage, '/admin/dashboard');
        if (visualChecks) {
            await visual.verifyRevenue(adminPage, mongo, screenshot, log);
            await go(adminPage, '/admin/users');
            await screenshot(adminPage, '18-user-management');
        } else await screenshot(adminPage, 'browser-09-admin');
        if (finalChecks) await verifyManagement(adminPage);
        const customerForbidden = await page.request.get(origin + '/admin/nosql');
        if (customerForbidden.status() !== 403) throw new Error('Customer was allowed into analytics');
        const outsider = await browser.newContext();
        const otherPage = await outsider.newPage();
        await login(otherPage, 'academic_02');
        const blocked = await otherPage.request.get(origin + '/account/orders/' + orderId + '/events');
        if (blocked.status() !== 404) throw new Error('Non-owner SSE check failed: ' + blocked.status());
        await outsider.close();
        // Wait for a fresh subscription, then perform the status change through the administrator browser.
        await page.evaluate(() => sessionStorage.removeItem('observedSnapshot'));
        await page.waitForFunction(() => sessionStorage.getItem('observedSnapshot') === 'yes');
        const token = await adminPage.locator('meta[name=csrf-token]').getAttribute('content');
        const changed = await adminPage.request.post(origin + '/admin/orders/' + orderId + '/complete',
            { form: { _token: token }, maxRedirects: 0 });
        if (changed.status() !== 302) throw new Error('Completion failed: ' + changed.status());
        execFileSync('php', ['artisan', 'nosql:sync'], { cwd: root, windowsHide: true, stdio: 'pipe' });
        await page.waitForFunction(() => sessionStorage.getItem('observedEvent')?.includes('Completed'));
        await page.getByText('Đã hoàn thành', { exact: false }).first().waitFor({timeout:10000}).catch(() => {});
        await screenshot(page, 'browser-10-realtime-status');
        log.push({ realtime: await page.evaluate(() => JSON.parse(sessionStorage.getItem('observedEvent'))), denied_status: blocked.status() });
        const statusData=JSON.parse(execFileSync('mongosh', [
            'mongodb://127.0.0.1:27018/shop_hoatuoi_nosql_academic?replicaSet=tienRS','--quiet','--eval',
            'const o=db.orders.findOne({_id:ObjectId('+JSON.stringify(orderId)+')}); print(JSON.stringify({user:String(o.user_id),order:o.order_code}));',
        ], {encoding:'utf8',windowsHide:true}).trim());
        await go(adminPage, '/admin/nosql?product=AC-PVN297&day=2026-12-09&user='+statusData.user+'&order='+statusData.order);
        await adminPage.getByText('Completed',{exact:true}).waitFor();
        if (visualChecks) {
            await visual.section(adminPage, '[aria-labelledby="nosql-redis"]');
            await screenshot(adminPage, '13-redis-ranking-cache');
            await visual.section(adminPage, '[aria-labelledby="nosql-activity"]');
            await screenshot(adminPage, '14-cassandra-activity');
            await visual.section(adminPage, '[aria-labelledby="nosql-timeline"]');
            await screenshot(adminPage, '15-cassandra-timeline');
            await visual.section(adminPage, '[aria-labelledby="nosql-neo4j"]');
            await screenshot(adminPage, '16-neo4j-recommendations');
        } else {
            await screenshot(adminPage, 'browser-11-analytics');
            await adminPage.getByText('Dòng thời gian đơn hàng',{exact:true}).scrollIntoViewIfNeeded();
            await screenshot(adminPage, 'browser-12-cassandra-timeline');
        }
        const downloadable = await adminPage.request.get(origin + '/admin/nosql/export');
        if (!downloadable.ok() || (await downloadable.json()).orders.length < 200) throw new Error('Academic export missing');

        if (finalChecks) {
            const recommendations = await adminPage.locator('section').filter({hasText:'Gợi ý sản phẩm Neo4j'}).locator('a[href*="/products/"]').count();
            const bestsellers = await adminPage.locator('section').filter({hasText:'Top 10 sản phẩm bán chạy'}).locator('ol li').allTextContents();
            const activity = await adminPage.locator('[aria-labelledby="nosql-activity"] tbody').innerText();
            if (!recommendations || !bestsellers.some(row => /AC-[A-Z0-9]+/.test(row)) || !activity.includes('product.viewed')) {
                throw new Error('Missing recommendation, bestseller or product-view data in analytics');
            }
            log.push({analytics:{recommendations, bestsellers:bestsellers.length, cassandra_product_view:true}});
            const pending = mongo('db.nosql_outbox.countDocuments({pending:true})');
            if (pending !== 0) throw new Error('Outbox not empty: ' + pending);
            log.push({academic_export_count:(await downloadable.json()).orders.length, pending_outbox:pending});
            await page.setViewportSize({width:390,height:844});
            await go(page, '/products/AC-PVN297');
            await screenshot(page, 'browser-14-mobile-product');
            const productOverflow = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
            if (visualChecks) {
                const noJs = await browser.newContext({javaScriptEnabled:false, reducedMotion:'reduce', viewport:{width:390,height:844}});
                const plainPage = await noJs.newPage();
                await go(plainPage, '/products/AC-PVN297');
                const opacity = await plainPage.locator('.bodywrap').evaluate(el => getComputedStyle(el).opacity);
                if (opacity !== '1') throw new Error('Storefront was faded without JavaScript');
                log.push({storefront_without_js:{opacity}});
                await noJs.close();
                await visual.verifyAnalyticsLayout(adminPage, adminPage.url(), screenshot, log);
                await verifyDemoBackup(browser);
                if (productOverflow || browserIssues.length) throw new Error('Unexpected mobile overflow or browser errors');
                return;
            }
            await adminPage.setViewportSize({width:768,height:1024});
            await go(adminPage, '/admin/nosql');
            await screenshot(adminPage, 'browser-15-tablet-admin');
            const adminOverflow = await adminPage.evaluate(() => document.documentElement.scrollWidth - innerWidth);
            log.push({responsive:{customer_390px_overflow:productOverflow, admin_768px_overflow:adminOverflow}});
            if (productOverflow || adminOverflow) throw new Error('Horizontal overflow on tested viewports');
            await verifyDemoBackup(browser);
            if (browserIssues.length) throw new Error('Browser errors were recorded');
            return;
        }

        const timing = [];
        const requests = Array.from({length:4},async () => {
            for(let index=0;index<33;index++) {
                const measured=performance.now();
                const response = await fetch(origin + '/api/products/AC-PVN297/info');
                await response.arrayBuffer();
                if(index>=3) timing.push({ms:performance.now()-measured,ok:response.ok});
            }
        });
        const begun=performance.now();
        await Promise.all(requests);
        const elapsed=(performance.now()-begun)/1000;
        const sorted=timing.map(item=>item.ms).sort((a,b)=>a-b);
        const percentile=q=>Math.round(sorted[Math.ceil(q*sorted.length)-1]*1000)/1000;
        writeFileSync(resolve(output,'benchmark-http.json'),JSON.stringify({workload:'Product information API over HTTP',dataset:80,workers:4,warmup:12,samples:120,p50:percentile(.5),p95:percentile(.95),p99:percentile(.99),throughput_ops:Math.round(120/elapsed*100)/100,error_rate:timing.filter(item=>!item.ok).length/120,throughput_elapsed_includes_warmup:true},null,2));
    } finally {
        writeFileSync(resolve(output,'browser-results.json'),JSON.stringify(log,null,2));
        if (finalChecks) writeFileSync(resolve(output,'browser-issues.json'),JSON.stringify(browserIssues,null,2));
        await browser.close();
    }
}

main().catch(error => { console.error(error.message); process.exitCode = 1; }).finally(() => {
    proxy.close();
    for (const child of children) child.kill();
});
