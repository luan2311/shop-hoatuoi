const assert = require('node:assert/strict')
const { execFileSync } = require('node:child_process')
const { writeFileSync } = require('node:fs')
const { chromium } = require(process.env.NOSQL_PLAYWRIGHT || require('node:path').resolve('vendor-runtime/nosql02-browser/package'))
const origin = process.env.APP_URL
const lab = process.env.NOSQL_COMPOSE_PROJECT
const password = process.env.NOSQL_ACADEMIC_PASSWORD
if (lab !== 'flower-nosql07-lab' || !/^http:\/\/127\.0\.0\.1:\d+$/.test(origin) || !password) {
    throw new Error('Use the isolated NOSQL-07 acceptance stack.')
}
const output = 'docs/nosql/evidence/nosql-07/'

function mongo(query) {
    return JSON.parse(execFileSync('docker', ['exec', lab+'-mongo-1', 'mongosh', '--port', '27018',
        'shop_hoatuoi_nosql_academic','--quiet','--eval','print(JSON.stringify('+query+'))'],
    { encoding:'utf8', windowsHide:true }).trim())
}
async function login(page, account) {
    await page.goto(origin + '/login', { waitUntil:'domcontentloaded' })
    await page.locator('[name=TenDangNhap]').fill(account)
    await page.locator('[name=MatKhau]').fill(password)
    await Promise.all([page.waitForURL(url=>url.pathname!=='/login'),page.locator('#login input[type=submit]').click()])
}
async function layout(page, width) {
    return page.evaluate(expected => {
        const root = document.documentElement
        const fields = [...document.querySelectorAll('input, select, textarea')].filter(el =>
            !['hidden','submit','button'].includes(el.type) && el.getClientRects().length);
        const labelMissing = fields.filter(el => !el.labels?.length && !el.getAttribute('aria-label') &&
            !el.getAttribute('aria-labelledby')).map(el => el.name || el.id || el.type);
        const broken = [...document.images].filter(el => el.complete && !el.naturalWidth && el.getClientRects().length).length;
        return { overflowPx: Math.max(0, root.scrollWidth - expected), unnamedVisibleFields: [...new Set(labelMissing)], brokenVisibleImages:broken };
    }, width)
}
async function run() {
    const browser = await chromium.launch({channel:'chrome',headless:true})
    const admin = await browser.newPage()
    const customer = await browser.newPage()
    const guest = await browser.newPage()
    const results = []
    try {
        const data = mongo('(() => {const u=db.users.findOne({username:"academic_30"});const p=db.products.findOne({code:"AC-PVN297"});const o=db.orders.find({user_id:u._id,status:"Completed","items.product_code":/^N7-/}).sort({created_at:-1}).limit(1).next();return {slug:p.slug,order:String(o._id)};})()')
        await login(admin,'academic_admin')
        await login(customer,'academic_30')
        const screens = [
            ['otp',guest,'/forgot-password'],
            ['accounts',admin,'/admin/users'],
            ['voucher',admin,'/admin/vouchers/create'],
            ['price-filter',guest,'/products?min_price=100000&max_price=700000'],
            ['recommendations',customer,'/products/'+data.slug],
            ['timeline',customer,'/account/orders/'+data.order],
            ['dashboard',admin,'/admin/dashboard'],
            ['analytics',admin,'/admin/nosql'],
            ['audit',admin,'/admin/nosql/audit'],
        ]
        for (const width of [1920,1440,768,390,375,360]) {
            for (const [name,page,path] of screens) {
                await page.setViewportSize({ width,height:900 })
                const response = await page.goto(origin+path,{waitUntil:'domcontentloaded'})
                const actual = await layout(page,width)
                results.push({screen:name,width,status:response.status(),...actual})
                if (width===1440 || width===390) {
                    await page.screenshot({path:output+name+'-'+width+'.png',animations:'disabled',timeout:10000})
                }
            }
        }
        await guest.goto(origin+'/forgot-password',{waitUntil:'domcontentloaded'})
        await guest.locator('body').click({position:{x:1,y:1}})
        const keyboard = []
        for (let n=0;n<15;n++) {
            await guest.keyboard.press('Tab')
            const item = await guest.evaluate(() => {
                const item = document.activeElement
                return {tag:item.tagName,name:item.name || '',focusVisible:item.matches(':focus-visible')};
            })
            keyboard.push(item)
            if (item.name==='email') break
        }
        assert.ok(keyboard.some(entry=>entry.name==='email'&&entry.focusVisible))
        writeFileSync(output+'browser-layout.json',JSON.stringify({checks:results,keyboardOtp:keyboard},null,2)+'\n')
    } finally {
        await browser.close()
    }
}
run().catch(error => {
    writeFileSync(output+'browser-error.json',JSON.stringify({message:error.message},null,2)+'\n')
    process.exitCode=1
})
