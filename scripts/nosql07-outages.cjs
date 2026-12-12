const { execFileSync } = require('node:child_process')
const assert = require('node:assert/strict')
const { writeFileSync } = require('node:fs')
const { request } = require(process.env.NOSQL_PLAYWRIGHT || require('node:path').resolve('vendor-runtime/nosql02-browser/package'))
const origin = process.env.APP_URL
const lab = process.env.NOSQL_COMPOSE_PROJECT
if (lab !== 'flower-nosql07-lab' || !/^http:\/\/127\.0\.0\.1:\d+$/.test(origin)) throw new Error('Use the isolated lab.')
const dir = 'docs/nosql/evidence/nosql-07/'
const result = {}
const delay = seconds => new Promise(resolve=>setTimeout(resolve,seconds*1000))
function docker(...args) {
    return execFileSync('docker',args,{ encoding:'utf8',windowsHide:true,timeout:30000 }).trim()
}
function mongo(expr) {
    return JSON.parse(docker('exec',lab+'-mongo-1','mongosh','--quiet','--port','27018',
        'shop_hoatuoi_nosql_academic','--eval','print(JSON.stringify('+expr+'));'))
}
async function stopped(store,check) {
    const container = lab+'-'+store+'-1'
    docker('stop',container)
    try { return await check() } finally {
        docker('start',container)
        let healthy = false
        for(let i=0; i<60; i++){
            if(docker('inspect','--format','{{.State.Health.Status}}',container)==='healthy') {
                healthy = true
                break
            }
            await delay(2)
        }
        if (!healthy) throw new Error(store+' has not recovered')
    }
}
async function csrf(client,path='/login'){
    return /name="csrf-token" content="([^"]+)"/.exec(await (await client.get(path)).text())[1]
}
async function submit(client,path,token,form){
    return client.post(path,{form,headers:{'X-CSRF-TOKEN':token,Accept:'application/json'}})
}
function save(){
    writeFileSync(dir+'outages-and-audit.json',JSON.stringify(result,null,2)+'\n')
}
async function eventually(check) {
    for(let i=0;i<25;i++){
        const state=await check()
        if(state) return state
        await delay(2)
    }
    throw new Error('Timed out waiting for a durable outbox transition.')
}
async function run(){
    const client=await request.newContext({baseURL:origin,maxRedirects:0,timeout:20000})
    const anon=await request.newContext({baseURL:origin,maxRedirects:0,timeout:20000})
    try {
        const login=(await submit(client,'/login',await csrf(client),{email:'academic_30',password:process.env.NOSQL_ACADEMIC_PASSWORD})).status()
        assert.equal(login,302)
        const token=await csrf(client,'/profile')
        const order=mongo('(() => {const u=db.users.findOne({username:"academic_30"});return String(db.orders.find({user_id:u._id,status:"Completed","items.product_code":/^N7-/}).sort({created_at:-1}).limit(1).next()._id);})()')
        const slug=mongo('db.products.findOne({code:"AC-PVN297"}).slug')
        const count=mongo('db.orders.countDocuments({})')
        result.redis={}
        await stopped('redis',async()=>{
            result.redis.login=(await anon.get('/login')).status()
            result.redis.checkout=(await submit(client,'/checkout',token,{})).status()
            result.redis.catalog=(await anon.get('/products')).status()
            result.redis.search=(await anon.get('/api/products/search?q=hoa')).status()
        })
        result.redis.noNewOrder=count===mongo('db.orders.countDocuments({})')
        result.redis.recovered=(await anon.get('/login')).status()
        save()
        assert.deepEqual(Object.values(result.redis),[503,503,200,200,true,200])

        const canary='N7AUDIT'+Date.now().toString(36)
        result.cassandra={}
        let target
        await stopped('cassandra',async()=>{
            const response=await client.get('/account/orders/'+order)
            result.cassandra.orderPage=response.status()
            result.cassandra.timelineFallback=(await response.text()).includes('Chưa tải được lịch sử')
            const contact=await submit(client,'/contact',token,{name:'Synthetic contact',email:canary+'@example.test',
                phone:'0900000000',message:'Synthetic canary content '+canary})
            result.cassandra.contact=contact.status()
            assert.equal(contact.status(),302)
            target=mongo('String(db.contacts.findOne({email:'+JSON.stringify(canary+'@example.test')+'})._id)')
            result.cassandra.during=await eventually(()=>{
                const row=mongo('(() => {const e=db.nosql_outbox.findOne({"data.subject":'+JSON.stringify(target)+
                    ',"data.action":"CONTACT_CREATED"});return e?{state:e.state,errors:e.errors,containsCanary:JSON.stringify(e.data).includes('+JSON.stringify(canary)+')}:null;})()')
                return row?.state==='retry' && row.errors.includes('cassandra') ? row : null
            })
        })
        result.cassandra.after=await eventually(()=>{
            const row=mongo('(() => {const e=db.nosql_outbox.findOne({"data.subject":'+JSON.stringify(target)+
                ',"data.action":"CONTACT_CREATED"});return e?{state:e.state,done:e.done,attempts:Number(e.attempts)}:null;})()')
            return row?.state==='completed' ? row : null
        })
        const day=new Date().toISOString().slice(0,10)
        const audit=docker('exec',lab+'-cassandra-1','bash','/flower/cqlsh-app.sh','--no-color','-e',
            "SELECT action,subject FROM flower_analytics.audit_action_by_day WHERE bucket='"+day+"' AND action='CONTACT_CREATED';")
        result.cassandra.nativeRows=audit.split(/\r?\n/).filter(line=>line.includes(target)).length
        result.cassandra.auditContainsCanary=audit.includes(canary)
        save()
        assert.ok(result.cassandra.timelineFallback&&result.cassandra.nativeRows===1&&!result.cassandra.during.containsCanary&&!result.cassandra.auditContainsCanary)

        result.neo4j={}
        await stopped('neo4j',async()=>{
            const page=await anon.get('/products/'+slug)
            result.neo4j.productPage=page.status()
            result.neo4j.fallback=/Sản phẩm gợi ý/.test(await page.text())
        })
        result.neo4j.recovered=(await anon.get('/products/'+slug)).status()
        result.mongo={}
        await stopped('mongo',async()=>{
            result.mongo.catalog=(await anon.get('/products')).status()
        })
        result.mongo.recovered=(await anon.get('/products')).status()
        result.mongo.noNewOrder=count===mongo('db.orders.countDocuments({})')
        save()
        assert.deepEqual(Object.values(result.neo4j),[200,true,200])
        assert.deepEqual(Object.values(result.mongo),[503,200,true])
    } finally {
        await Promise.all([client.dispose(),anon.dispose()])
    }
}
run().catch(error=>{
    result.error=error.message
    save()
    process.exitCode=1
})
