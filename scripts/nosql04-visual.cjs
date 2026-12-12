async function waitForPaint(page) {
    await page.locator('.ajax-notification.cart-toast:visible').first().waitFor({state:'hidden',timeout:7000});
    await page.waitForFunction(() => {
        const content = document.querySelector('.bodywrap, .content-body, .checkout-main-wrap');
        if (!content || !content.getBoundingClientRect().height || document.fonts.status !== 'loaded') return false;
        for (let node = content; node; node = node.parentElement) {
            const style = getComputedStyle(node);
            if (style.opacity !== '1' || style.visibility !== 'visible') return false;
        }
        const overlay = document.getElementById('loading-overlay');
        if (overlay && getComputedStyle(overlay).display !== 'none') return false;
        return Array.from(document.images).every(image => {
            const bounds = image.getBoundingClientRect();
            const onScreen = bounds.width && bounds.height && bounds.top < innerHeight && bounds.bottom > 0;
            return !onScreen || (image.complete && image.naturalWidth > 0);
        });
    });
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
}

async function section(page, selector) {
    await page.locator(selector).evaluate(element => element.scrollIntoView({ block:'start', behavior:'instant' }));
}

async function verifyRevenue(page, mongo, screenshot, log) {
    await page.waitForFunction(() => {
        const canvas = document.querySelector('#revenueChart');
        const chart = window.Chart?.getChart(canvas);
        return chart && chart.data.datasets[0].data.some(value => value > 0) && !window.Chart.animator?.running(chart);
    });
    const chart = await page.evaluate(() => {
        const chart = window.Chart.getChart(document.querySelector('#revenueChart'));
        return {
            all:Number(document.querySelector('#dashboard-total-orders').textContent),
            completed:Number(document.querySelector('#dashboard-completed-orders').textContent),
            revenue:Number(document.querySelector('#dashboard-total-revenue').textContent.replaceAll('.', '')),
            from:document.querySelector('#fromDate').value,
            to:document.querySelector('#toDate').value,
            series:Object.fromEntries(chart.data.labels.map((label,index) => [label,chart.data.datasets[0].data[index]])),
        };
    });
    const database = mongo(`(() => {
        const from = new Date('${chart.from}T00:00:00+07:00');
        const until = new Date(new Date('${chart.to}T00:00:00+07:00').getTime()+86400000);
        const completed = {status:'Completed'};
        const sum = { $sum:{ $ifNull:['$total','$total_amount',0] } };
        return {
            all:db.orders.countDocuments(),
            completed:db.orders.countDocuments(completed),
            cancelled:db.orders.countDocuments({status:'Cancelled'}),
            seeded:db.orders.countDocuments({order_code:/^AC-HD-/}),
            revenue:db.orders.aggregate([{ $match:completed },{ $group:{ _id:null,value:sum } }]).toArray()[0]?.value || 0,
            series:db.orders.aggregate([
                { $match:{ ...completed,created_at:{ $gte:from,$lt:until } } },
                { $group:{ _id:{ $dateToString:{ date:'$created_at',timezone:'Asia/Ho_Chi_Minh',format:'%d/%m/%Y' } },value:sum } }
            ]).toArray()
        };
    })()`);
    const byDay = Object.fromEntries(database.series.map(row => [row._id, row.value]));
    const allDaysMatch = Object.entries(chart.series).every(([day,revenue]) => revenue === (byDay[day] ?? 0))
        && Object.keys(byDay).every(day => day in chart.series);
    if (chart.all !== database.all || chart.completed !== database.completed || chart.revenue !== database.revenue || !allDaysMatch) {
        throw new Error('Dashboard metrics or chart differ from MongoDB');
    }
    await page.evaluate(() => window.scrollTo({top:0,behavior:'instant'}));
    await screenshot(page, '11-dashboard-revenue');

    await page.locator('#fromDate').fill('2000-01-01');
    await page.locator('#toDate').fill('2000-01-02');
    await page.getByText('Không có doanh thu trong khoảng ngày đã chọn.', {exact:true}).waitFor();
    log.push({dashboard:{chart,database,all_days_match:allDaysMatch,empty_state:true}});
}

async function verifyAnalyticsLayout(page, url, screenshot, log) {
    for (const [width,height] of [[1920,1080],[1440,900],[768,1024],[390,844],[360,800]]) {
        await page.setViewportSize({width,height});
        await page.goto(url, {waitUntil:'domcontentloaded'});
        await waitForPaint(page);
        const layout = await page.evaluate(() => {
            const elements = selector => [...document.querySelectorAll(selector)];
            const panels = elements('.nosql-panel').map(el => el.getBoundingClientRect());
            const overlaps = panels.some((a,i) => panels.slice(i+1).some(b =>
                Math.min(a.right,b.right)-Math.max(a.left,b.left)>1 &&
                Math.min(a.bottom,b.bottom)-Math.max(a.top,b.top)>1));
            const sidebar = document.querySelector('.sidebar').getBoundingClientRect();
            const heading = document.querySelector('.nosql-analytics h1').getBoundingClientRect();
            return {
                overflow:document.documentElement.scrollWidth - innerWidth,
                overlaps,
                sidebarCoversHeading: Math.max(sidebar.left,heading.left) + 1 < Math.min(sidebar.right,heading.right),
                clippedHeadings:elements('.nosql-analytics h1, .nosql-analytics h2, .nosql-analytics h3')
                    .filter(el => el.scrollWidth > el.clientWidth + 1).length,
                smallestFilter:Math.round(Math.min(...elements('.nosql-filter-grid input').map(el => el.getBoundingClientRect().width))),
                containedTableScroll:elements('.nosql-table-wrap').filter(el => el.scrollWidth > el.clientWidth).length,
            };
        });
        log.push({viewport:{width,height,...layout}});
        if (layout.overflow || layout.overlaps || layout.sidebarCoversHeading || layout.clippedHeadings || layout.smallestFilter < 140) {
            throw new Error('Analytics layout gate failed at ' + width + ': ' + JSON.stringify(layout));
        }
        await screenshot(page, {1920:'23-analytics-desktop',1440:'12-analytics',768:'21-tablet-analytics',390:'22-mobile-analytics',360:'24-narrow-analytics'}[width], true);
    }
}

module.exports = {waitForPaint, section, verifyRevenue, verifyAnalyticsLayout};
