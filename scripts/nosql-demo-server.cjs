const { spawn } = require('node:child_process');
const http = require('node:http');
const { resolve } = require('node:path');

const publicPort = Number(process.env.NOSQL_HTTP_PORT || 8092);
const primaryPort = Number(process.env.NOSQL_HTTP_WORKER_BASE || 8093);
const workerCount = Number(process.env.NOSQL_HTTP_WORKERS || 1);
if (!Number.isInteger(workerCount) || workerCount < 1 || workerCount > 20
    || !Number.isInteger(publicPort) || !Number.isInteger(primaryPort)
    || publicPort < 1024 || publicPort > 65535 || primaryPort < 1024 || primaryPort + workerCount > 65535
    || (publicPort >= primaryPort && publicPort <= primaryPort + workerCount)) {
    throw new Error('Configure distinct loopback ports and 1 to 20 HTTP workers.');
}
const origin = 'http://127.0.0.1:' + publicPort;
const streamPort = primaryPort + workerCount;
let cursor = 0;
const router = resolve('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php');
const workers = [];
const sockets = new Set();
let closing = false;

const proxy = http.createServer((incoming, outgoing) => {
    const path = new URL(incoming.url, origin).pathname;
    const port = /^\/account\/orders\/[a-f0-9]{24}\/events$/i.test(path)
        ? streamPort
        : primaryPort + (cursor++ % workerCount);
    const upstream = http.request({
        hostname: '127.0.0.1', port, method: incoming.method,
        path: incoming.url, headers: incoming.headers,
    }, response => {
        outgoing.writeHead(response.statusCode, response.headers);
        response.pipe(outgoing);
    });
    upstream.on('error', () => {
        if (!outgoing.headersSent) outgoing.writeHead(503);
        outgoing.end();
    });
    outgoing.on('close', () => upstream.destroy());
    incoming.pipe(upstream);
});

function stop(code = 0) {
    if (closing) return;
    closing = true;
    process.exitCode = code;
    for (const socket of sockets) socket.destroy();
    proxy.close();
    for (const worker of workers) worker.kill();
}

proxy.on('connection', socket => {
    sockets.add(socket);
    socket.on('close', () => sockets.delete(socket));
});
proxy.on('error', error => {
    console.error(error.message);
    stop(1);
});
proxy.listen(publicPort, '127.0.0.1', () => {
    for (let port = primaryPort; port <= streamPort; port += 1) {
        const worker = spawn('php', ['-S', '127.0.0.1:' + port, router], {
            cwd: resolve('public'),
            env: { ...process.env, APP_URL: origin },
            windowsHide: true,
            stdio: process.env.NOSQL_HTTP_QUIET === '1' ? 'ignore' : 'inherit',
        });
        workers.push(worker);
        worker.on('error', error => {
            console.error(error.message);
            stop(1);
        });
        worker.on('exit', code => stop(code || 0));
    }
    console.log('Academic demo at ' + origin);
});
process.on('SIGINT', () => stop());
process.on('SIGTERM', () => stop());
