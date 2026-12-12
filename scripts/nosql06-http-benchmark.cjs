
const { performance } = require('node:perf_hooks')
const { writeFileSync } = require('node:fs')
const { cpus, totalmem, platform, release } = require('node:os')

const origin = process.env.NOSQL_BENCH_ORIGIN || 'http://127.0.0.1:8110'
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(origin)) throw new Error('Use a loopback benchmark server.')
const workers = 5
const requestCount = 1000
const warmupSeconds = 60

async function exercise(path, threshold, kind) {
    const durations = []
    let errors = 0
    let cursor = 0
    let completed = 0
    const request = async (measure) => {
        const start = performance.now()
        try {
            const res = await fetch(origin + path, { signal: AbortSignal.timeout(10000) })
            const body = kind === 'search' ? await res.json() : await res.text()
            const valid = kind === 'search' ? Array.isArray(body.products) : body.includes('Tất cả sản phẩm')
            if (!res.ok || !valid) throw new Error('Unexpected HTTP response.')
            if (measure) durations.push(performance.now() - start)
        } catch {
            if (measure) errors++
        }
        if (measure) completed++
    }
    const until = performance.now() + warmupSeconds * 1000
    await Promise.all(Array.from({ length: workers }, async () => {
        while (performance.now() < until) await request(false)
    }))
    const start = performance.now()
    await Promise.all(Array.from({ length: workers }, async () => {
        while (cursor++ < requestCount) await request(true)
    }))
    durations.sort((a, b) => a - b)
    const percentile = (rank) => durations.length ? +durations[Math.ceil(rank * durations.length) - 1].toFixed(3) : null
    const result = {
        kind, path, clients: workers, warmupSeconds, requests: completed, errors, errorRate: errors / requestCount,
        medianMs: percentile(0.5), p95Ms: percentile(0.95), p99Ms: percentile(0.99),
        throughput: +(1000 * completed / (performance.now() - start)).toFixed(2), thresholdMs: threshold,
    }
    return { ...result, pass: result.p95Ms !== null && result.p95Ms < threshold && errors === 0 }
}

;(async () => {
    const results = []
    const output = process.argv[2]
    if (!output) throw new Error('Supply an output JSON path.')
    const save = () => writeFileSync(output, JSON.stringify({
        origin, platform: platform(), release: release(), cpu: cpus()[0].model, logicalCores: cpus().length,
        ramBytes: totalmem(), node: process.version, durationScope: 'Full HTTP response body', results,
    }, null, 2) + '\n')
    results.push(await exercise('/products', 300, 'catalog'))
    save()
    results.push(await exercise('/api/products/search?q=h%E1%BB%93ng', 200, 'search'))
    save()
    console.log(JSON.stringify(results))
})().catch((error) => {
    console.error(error.message)
    process.exitCode = 1
})
