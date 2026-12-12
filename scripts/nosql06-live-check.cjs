
const { request, chromium } = require(process.env.NOSQL_PLAYWRIGHT || require('node:path').resolve('vendor-runtime/nosql02-browser/package'))
const { execFileSync } = require('node:child_process')
const { writeFileSync } = require('node:fs')
const { randomUUID } = require('node:crypto')
const { performance } = require('node:perf_hooks')
const a = require('node:assert/strict')

const origin = process.env.NOSQL_LIVE_ORIGIN || 'http://127.0.0.1:8110'
const pass = process.env.NOSQL_ACADEMIC_PASSWORD
const records = {}
const lab = process.env.NOSQL_COMPOSE_PROJECT
const match = /^flower-nosql(06|07)-lab$/.exec(lab || '')
if (!pass || !match || !/^http:\/\/127\.0\.0\.1:\d+$/.test(origin)) throw new Error('Use the isolated lab.')
const report = 'docs/nosql/evidence/nosql-' + match[1] + '/'
const mailpit = 'http://127.0.0.1:' + (match[1] === '07' ? '8027' : '8026')
function native(store, command, args) {
    return execFileSync('docker', ['exec', lab+'-'+store+'-1', ...command, ...args], {encoding:'utf8', windowsHide:true}).trim()
}
function mongo(code) {
    return JSON.parse(native('mongo',['mongosh','--port','27018','shop_hoatuoi_nosql_academic','--quiet','--eval'],['print(JSON.stringify('+code+'));']))
}
function redis(...args) {
    return native('redis',['sh','-c','REDISCLI_AUTH="$REDIS_PASSWORD" exec redis-cli --raw "$@"','sh'],args)
}
async function http() { return request.newContext({baseURL:origin, timeout:25000, maxRedirects:0}) }
async function token(ctx,path='/login') {
    const page = await ctx.get(path)
    a.equal(page.status(),200,path)
    const value = (await page.text()).match(/name="csrf-token" content="([^"]+)"/)?.[1]
    a.ok(value,'CSRF token missing')
    return value
}
async function submit(ctx,path,csrf,form) {
    return ctx.post(path,{form,headers:{'X-CSRF-TOKEN':csrf,Accept:'application/json'}})
}
async function login(ctx,user,password=pass) {
    return submit(ctx,'/login',await token(ctx),{email:user,password})
}
function record(key,value) {
    records[key]=value
    writeFileSync(report+'live-results.json',JSON.stringify(records,null,2)+'\n')
}
async function otp() {
    const username='nosql06_otp_'+Date.now()
    const email=username+'@example.test'
    const client = await http()
    const browser = await chromium.launch({channel:'chrome',headless:true})
    try {
        const registered = await submit(client,'/register',await token(client,'/register'),{name:username,email,password:pass,password_confirmation:pass})
        a.equal(registered.status(),302,'registration')
        const s1=await http(), s2=await http(), reset=await http()
        try {
            for (const session of [s1,s2]) {
                a.equal((await login(session,email)).status(),302,'login')
                a.equal((await session.get('/profile')).status(),200,'session survives a second request')
            }
            const who=mongo('String(db.users.findOne({email:'+JSON.stringify(email)+'})._id)')
            const key='flower:academic:sessions:user:'+who
            const ttl=Number(redis('TTL',key)), size=Number(redis('ZCARD',key))
            a.ok(ttl>0 && ttl<=7200 && size===2)
            a.equal((await submit(reset,'/forgot-password',await token(reset,'/forgot-password'),{email})).status(),302,'OTP request')
            const list = await (await fetch(mailpit+'/api/v1/messages')).json()
            const msg = list.messages.find(item=>item.To.some(name=>name.Address===email))
            a.ok(msg,'No message arrived in Mailpit')
            const delivered = await (await fetch(mailpit+'/api/v1/message/'+msg.ID)).json()
            const otp=delivered.Text.match(/(?:^|\D)(\d{6})(?:\D|$)/)?.[1]
            a.ok(otp,'Mailpit did not receive a six-digit challenge')
            const resetInput={email,otp,password:pass+'X1',password_confirmation:pass+'X1'}
            const path='/reset-password-otp'
            const passwordReset=(await submit(reset,path,await token(reset,'/forgot-password'),resetInput)).status()
            a.equal(passwordReset,302,'OTP reset')
            const replay=(await submit(reset,path,await token(reset,'/forgot-password'),resetInput)).status()
            a.equal(replay,422,'OTP replay')
            const revoked=await Promise.all([s1,s2].map(async session=>(await session.get('/profile')).status()))
            a.deepEqual(revoked,[302,302])
            const page = await browser.newPage({viewport:{width:1366,height:900}})
            await page.goto(origin+'/forgot-password',{waitUntil:'domcontentloaded'})
            await page.locator('#email').fill(email)
            await page.locator('form[action$=forgot-password] button[type=submit]').click()
            await page.locator('#reset-otp').waitFor()
            await page.locator('h1').first().screenshot({path:report+'otp-form-title.png'})
            await page.screenshot({path:report+'otp-form.png',fullPage:false})
            // Keep the screenshot to the Mailpit mailbox header; the message and OTP never appear in the image.
            await page.goto(mailpit+'/',{waitUntil:'domcontentloaded'})
            const brand=page.getByText('Mailpit',{exact:true}).first()
            if (await brand.isVisible()) await brand.screenshot({path:report+'mailpit-sandbox.png'})
            record('otp',{smtp:'Mailpit',delivered:true,codeDigits:6,resetStatus:passwordReset,replayStatus:replay,revokedSessions:revoked,sessionTtlSeconds:ttl,trackedSessions:size})
        } finally {for (const session of [s1,s2,reset]) await session.dispose()}
    } finally {await client.dispose();await browser.close()}
}
async function concurrent() {
    const code='N6-'+Date.now().toString(36).toUpperCase()
    const item=mongo('(() => {const row=db.products.findOne({code:"AC-PVN297"}); delete row._id; Object.assign(row,{code:'+JSON.stringify(code)+',slug:'+JSON.stringify(code.toLowerCase())+',name:"Hoa fixture nghiệm thu",stock:5,price:100000,status:"Còn hàng",is_selling:true}); return String(db.products.insertOne(row).insertedId);})()')
    const buyers=await Promise.all(Array.from({length:20},()=>http()))
    try {
        const tokens=await Promise.all(buyers.map(async (client,i)=>{
            a.equal((await login(client,'academic_'+String(i+1).padStart(2,'0'))).status(),302,'academic login')
            const csrf=await token(client,'/cart')
            const empty=await client.delete('/cart',{headers:{'X-CSRF-TOKEN':csrf,Accept:'application/json'}})
            a.ok([200,302].includes(empty.status()),'clear test cart')
            a.equal((await submit(client,'/cart/add',csrf,{product_id:item,quantity:'1'})).status(),200,'add stock fixture')
            return csrf
        }))
        const started=performance.now()
        const attempts=await Promise.all(buyers.map(async (client,i)=>{
            const result=await submit(client,'/checkout',tokens[i],{
                checkout_token:randomUUID(),receiver_name:'Fixture NoSQL 06',receiver_phone:'0900000000',
                receiver_address:'Địa chỉ giả lập',payment_method:'COD',
            })
            const data = result.status()===422 ? await result.json() : null
            return {status:result.status(),expectedRejection:!!data?.errors?.quantity||!!data?.errors?.cart}
        }))
        const actual=mongo('(() => {const code='+JSON.stringify(code)+'; const orders=db.orders.find({"items.product_code":code}).toArray(); return {stock:db.products.findOne({code}).stock,orders:orders.length,unique:new Set(orders.map(o=>o.checkout_key)).size,priceCorrect:orders.every(o=>o.total_amount===100000&&o.items.length===1&&o.items[0].quantity===1)};})()')
        const success=attempts.filter(r=>r.status===302).length
        const rejected=attempts.filter(r=>r.status===422&&r.expectedRejection).length
        const data={fixture:code,customers:20,simultaneousSubmissions:attempts.length,success,rejected,elapsedMs:Math.round(performance.now()-started),...actual}
        record('concurrency',data)
        a.deepEqual([success,rejected,actual.orders,actual.unique,actual.stock,actual.priceCorrect],[5,15,5,5,0,true])
    } finally {await Promise.all(buyers.map(client=>client.dispose()))}
}
(async()=>{
    for (const [name,check] of [['otp',otp],['concurrency',concurrent]]) {
        try { await check() } catch(e) {
            record(name+'Error',e.message)
            process.exitCode=1
        }
    }
})()
