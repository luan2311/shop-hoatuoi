const { execFileSync } = require('node:child_process')
const { randomUUID } = require('node:crypto')
const { writeFileSync } = require('node:fs')
const assert = require('node:assert/strict')
const { request } = require(process.env.NOSQL_PLAYWRIGHT || require('node:path').resolve('vendor-runtime/nosql02-browser/package'))

const project = process.env.NOSQL_COMPOSE_PROJECT
const origin = process.env.APP_URL
const password = process.env.NOSQL_ACADEMIC_PASSWORD
if (project !== 'flower-nosql07-lab' || !/^http:\/\/127\.0\.0\.1:\d+$/.test(origin) || !password) {
    throw new Error('Use the isolated NOSQL-07 acceptance stack.')
}

const directory = 'docs/nosql/evidence/nosql-07/'
const tag = 'n7-' + Date.now().toString(36)
const sample = {
    code: tag.toUpperCase(),
    slug: tag,
    name: 'Fixture ' + tag,
    stock: '20',
    price: '100000',
    status: 'Còn hàng',
}
const expected = {
    'order.created': ['redis', 'cassandra', 'neo4j'],
    'order.status': ['redis', 'cassandra', 'neo4j'],
    'admin.product.created': ['redis', 'cassandra', 'neo4j'],
    'admin.product.updated': ['redis', 'cassandra', 'neo4j'],
    'admin.product.stopped': ['redis', 'cassandra', 'neo4j'],
    'admin.product.resumed': ['redis', 'cassandra', 'neo4j'],
    'wishlist.changed': ['redis', 'neo4j'],
    'search.recorded': ['cassandra'],
    'audit.recorded': ['cassandra'],
}

function docker(store, args, input) {
    return execFileSync('docker', ['exec', ...(input ? ['-i'] : []), project + '-' + store + '-1', ...args],
        { encoding: 'utf8', input, windowsHide: true }).trim()
}
function mongo(expression) {
    return JSON.parse(docker('mongo', ['mongosh', '--port', '27018', 'shop_hoatuoi_nosql_academic', '--quiet',
        '--eval', 'print(JSON.stringify(' + expression + '));']))
}
const quote = JSON.stringify

function graph(query) {
    return docker('neo4j', ['sh', '-c', 'exec cypher-shell -u neo4j -p "${NEO4J_AUTH#*/}" --format plain'], query + '\n')
}
function write(file, data) {
    writeFileSync(directory + file + '.json', JSON.stringify(data, null, 2) + '\n')
}
function wait(seconds) {
    return new Promise(resolve => setTimeout(resolve, seconds * 1000))
}
async function credentials(context, username) {
    const landing = await context.get('/login')
    const csrf = (await landing.text()).match(/name="csrf-token" content="([^"]+)"/)?.[1]
    assert.ok(csrf)
    const response = await context.post('/login', { form: { email: username, password }, headers: { 'X-CSRF-TOKEN': csrf } })
    assert.equal(response.status(), 302)
    return /name="csrf-token" content="([^"]+)"/.exec(await (await context.get('/profile')).text())[1]
}
async function submit(context, csrf, path, form, method = 'POST', multipart = false) {
    return context.fetch(path, {
        method,
        ...(multipart ? { multipart: form } : { form }),
        headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
    })
}
async function pollEvents(start, order, actor) {
    const scope = '(() => {const rows=db.nosql_outbox.find({at:{$gte:'+start+'},$or:[{"data.order":'+quote(order)+
        '},{"data.product":'+quote(sample.code)+'},{"data.term":'+quote(tag)+'},{"data.subject":'+quote(sample.code)+
        '},{"data.user":'+quote(actor)+',kind:"audit.recorded"}]}).toArray(); return {pending:db.nosql_outbox.countDocuments({pending:true}),failed:db.nosql_outbox.countDocuments({state:"failed"}),events:rows.map(e=>({_id:e._id,kind:e.kind,state:e.state,at:Number(e.at),done:e.done,attempts:e.attempts,delivered:e.delivered_at}))};})()'
    let snapshot
    for (let attempt = 0; attempt < 30; attempt++) {
        snapshot = mongo(scope)
        if (snapshot.events.length >= 17 && snapshot.events.every(event => !expected[event.kind] || event.state === 'completed')) {
            break
        }
        await wait(2)
    }
    return snapshot
}

async function run() {
    const admin = await request.newContext({ baseURL: origin, maxRedirects: 0, timeout: 15000 })
    const buyer = await request.newContext({ baseURL: origin, maxRedirects: 0, timeout: 15000 })
    const guest = await request.newContext({ baseURL: origin, maxRedirects: 0, timeout: 15000 })
    const start = Date.now()
    try {
        const adminCsrf = await credentials(admin, 'academic_admin')
        const buyerCsrf = await credentials(buyer, 'academic_30')
        const clear = await submit(buyer, buyerCsrf, '/cart', {}, 'DELETE')
        assert.ok([200, 302].includes(clear.status()), 'could not clear the isolated test cart')
        const actor = mongo('String(db.users.findOne({username:"academic_30"})._id)')
        const base = mongo('(() => {const p=db.products.findOne({code:"AC-PVN297"});return {id:String(p._id),slug:p.slug,categories:db.categories.find().sort({code:1}).limit(2).toArray().map(c=>({id:String(c._id),code:c.code}))};})()')
        const png = { name: 'fixture.png', mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aEXYAAAAASUVORK5CYII=', 'base64') }
        const create = {...sample, category_id:base.categories[0].id, image:png}
        const duplicate = await submit(admin, adminCsrf, '/admin/products', {...create, price:'1000000001',stock:'-1'}, 'POST', true)
        assert.equal(duplicate.status(), 422)
        assert.ok((await duplicate.json()).errors.price)
        assert.equal((await submit(admin, adminCsrf, '/admin/products', create, 'POST', true)).status(), 200)
        const product = mongo('String(db.products.findOne({code:'+quote(sample.code)+'})._id)')
        const path = '/admin/products/' + product
        const update = {...sample, category_id: base.categories[1].id, stock:'19', price:'135000', _method:'PATCH', image:png}
        assert.equal((await submit(admin, adminCsrf, path, update, 'POST', true)).status(), 200)
        assert.equal((await submit(admin, adminCsrf, '/admin/categories/'+base.categories[1].id, {}, 'DELETE')).status(), 422)
        const search = '/api/products/search?q=' + encodeURIComponent(tag)
        for (let i = 0; i < 3; i++) {
            assert.ok((await (await guest.get(search)).text()).includes(sample.slug))
        }
        const add = () => submit(buyer, buyerCsrf, '/cart/add', { product_id: product, quantity: '1' })
        assert.equal((await add()).status(), 200)
        assert.equal((await submit(admin,adminCsrf,path+'/stop-selling',{})).status(),200)
        assert.equal((await add()).status(), 422)
        const address = () => ({
            checkout_token:randomUUID(), receiver_name:'Synthetic NOSQL-07',
            receiver_phone:'0900000000', receiver_address:'Synthetic local address', payment_method:'COD',
        })
        assert.equal((await submit(buyer,buyerCsrf,'/checkout',address())).status(),422)
        for (let i = 0; i < 3; i++) {
            assert.ok(!(await (await guest.get(search)).text()).includes(sample.slug))
        }
        const listing = await (await guest.get('/products?q=' + encodeURIComponent(tag))).text()
        assert.ok(!listing.includes('/products/' + sample.slug + '"'))
        const guestCsrf = /name="csrf-token" content="([^"]+)"/.exec(await (await guest.get('/login')).text())[1]
        const anonymousToggle = await submit(guest, guestCsrf, '/wishlist/toggle', {product_code: sample.code})
        assert.equal(anonymousToggle.status(), 401)
        const toggle = () => submit(buyer,buyerCsrf,'/wishlist/toggle',{product_code:sample.code})
        const parity = []
        for (const count of [2, 3]) {
            const requests = await Promise.all(Array.from({ length:count }, toggle))
            assert.ok(requests.every(response => response.status()===200))
            const rows = mongo('db.wishlists.countDocuments({user_id:'+quote(actor)+',product_code:'+quote(sample.code)+'})')
            assert.equal(rows, count % 2, 'wishlist parity after ' + count + ' concurrent toggles')
            parity.push({ requests:count, rows })
        }
        // An inactive product stays visible to the owner as a discontinued wishlist entry.
        const wishlist = await (await buyer.get('/wishlist')).text()
        assert.ok(wishlist.includes(sample.name) && /Ngừng kinh doanh|Ngừng bán/.test(wishlist))
        assert.equal((await submit(admin,adminCsrf,path+'/resume-selling',{})).status(),200)
        assert.ok((await (await guest.get(search)).text()).includes(sample.slug))
        assert.equal((await submit(buyer,buyerCsrf,'/cart/add',{product_id:base.id,quantity:'1'})).status(),200)
        const checkout = await submit(buyer,buyerCsrf,'/checkout',address())
        assert.equal(checkout.status(),302,'checkout after resuming and adding the second item')
        const order = mongo('(() => {const o=db.orders.findOne({user_id:ObjectId('+quote(actor)+'),"items.product_code":'+quote(sample.code)+'});return {id:String(o._id),code:o.order_code};})()')
        for (const status of ['Processing','Shipped','Completed']) {
            assert.equal((await submit(admin,adminCsrf,'/admin/orders/'+order.id+'/status',{status},'PATCH')).status(),302,'order status '+status)
            await wait(3)
        }
        assert.equal((await submit(admin,adminCsrf,path,{},'DELETE')).status(),422)
        const report = await pollEvents(start,order.code,actor)
        const measured = report.events.filter(event => expected[event.kind])
        const counts = {}
        const delays = []
        let missing = 0
        let duplicateTargets = 0
        for (const event of measured) {
            counts[event.kind] = (counts[event.kind] || 0) + 1
            const completeTargets = new Set(event.done)
            duplicateTargets += event.done.length - completeTargets.size
            for (const target of expected[event.kind]) {
                if (!event.delivered?.[target] || !completeTargets.has(target)) {
                    missing++
                    continue
                }
                delays.push(Date.parse(event.delivered[target]) - event.at)
            }
        }
        delays.sort((first,second)=>first-second)
        const graphOutput = graph("MATCH (p:Product {code:'"+sample.code+"'})-[:IN_CATEGORY]->(c:Category) RETURN p.is_selling,c.code;")
        const graphWishlist = graph("MATCH (:User {id:'"+actor+"'})-[w:WISHLISTED]->(:Product {code:'"+sample.code+"'}) RETURN count(w);")
        const recommended = (await (await guest.get('/products/'+base.slug)).text()).includes('/products/'+sample.slug+'"')
        const summary = {
            fixture: sample.code, invalidPriceAndStock422:true, adminCreated:true, editedCategory:base.categories[1].code,
            stoppedSearchAndCatalog:true, directCartAndOldCartCheckout422:true, resumed:true,
            categoryDeleteBlocked:true, orderedProductDeleteBlocked:true, inactiveWishlistLabel:true, parity,
            graphCorrect:graphOutput.includes('TRUE')&&graphOutput.includes(base.categories[1].code),
            graphWishlist: /\n1$/.test(graphWishlist), coPurchaseOnProductPage:recommended,
        }
        write('product-wishlist',summary)
        const percentile = fraction => delays[Math.ceil(delays.length*fraction)-1] ?? null
        write('continuous-outbox', {
            worker:'php artisan schedule:work', events:measured.length, counts, expectedDeliveries:delays.length+missing,
            delivered:delays.length, missing, duplicateTargets, p50Ms:percentile(.5), p95Ms:percentile(.95),
            p99Ms:percentile(.99), maxMs:delays.at(-1), pendingAtEnd:report.pending, failedAtEnd:report.failed,
            trackedOrders:1, durationMs:Date.now()-start,
        })
        assert.ok(Object.keys(expected).every(kind => counts[kind]>0))
        assert.equal(missing,0)
        assert.ok(delays.every(delay => Number.isFinite(delay) && delay >= 0 && delay < 60000))
        assert.ok(summary.graphCorrect && summary.graphWishlist && recommended)
    } finally {
        await Promise.all([admin.dispose(), buyer.dispose(), guest.dispose()])
    }
}
run().catch(error => {
    write('acceptance-error', { error: String(error.message) })
    process.exitCode = 1
})
