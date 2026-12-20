const http = require('node:http');
const net = require('node:net');
const fs = require('node:fs');
const crypto = require('node:crypto');
const os = require('node:os');
const path = require('node:path');
const { spawn } = require('node:child_process');

const Companion = require('./walkthrough-companion.cjs');

// Reject invalid script order and assets before advertising a browser session.
new Companion('manual');

const scriptName = process.env.PERMIT_COMPANION_SCRIPT || 'companion.yaml';
const scriptIdentity = process.env.PERMIT_COMPANION_DRAFT ? scriptName + '@' + process.env.PERMIT_COMPANION_DRAFT : scriptName;
const view = fs.readFileSync(path.join(__dirname, 'browser-companion-view.html'));
const privateDirectory = fs.mkdtempSync(path.join(os.tmpdir(), 'lgu-companion-view.'));
const socketPath = path.join(privateDirectory, 'view.sock');
const discoveryFile = process.env.PERMIT_COMPANION_DISCOVERY_FILE;
const rehearsalPort = net.createServer();
let child;

rehearsalPort.listen(0, '127.0.0.1', () => {
    const port = rehearsalPort.address().port;
    rehearsalPort.close(() => start(port));
});

function start(port) {
    const token = crypto.randomBytes(24).toString('hex');
    const prefix = '/' + token;
    let stopping = false;
    const server = http.createServer((request, response) => {
        const host = '127.0.0.1:' + server.address().port;
        response.setHeader('Cache-Control', 'no-store');
        response.setHeader('Referrer-Policy', 'no-referrer');
        response.setHeader('Content-Security-Policy', "default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'");
        response.setHeader('X-Content-Type-Options', 'nosniff');
        if (request.headers.host !== host) return response.writeHead(403).end();
        if (request.method === 'POST' && request.url === prefix + '/stop'
            && request.headers.origin === 'http://' + host && child?.pid && !stopping) {
            stopping = true;
            response.writeHead(204).end(() => process.kill(-child.pid, 'SIGTERM'));
            return;
        }
        if (request.method === 'GET' && request.url === prefix + '/') {
            response.setHeader('Content-Type', 'text/html;charset=utf-8');
            response.setHeader('X-LGU-Walkthrough-Viewer', '1');
            response.setHeader('X-LGU-Walkthrough-Script', scriptIdentity);
            return response.end(view);
        }
        const endpoint = request.url.slice(prefix.length);
        if (!request.url.startsWith(prefix + '/') ||
            !((request.method === 'GET' && endpoint === '/frame') ||
              (request.method === 'POST' && endpoint === '/input' && request.headers.origin === 'http://' + host))) {
            return response.writeHead(404).end();
        }
        const upstream = http.request({ socketPath, path: endpoint, method: request.method }, result => {
            response.writeHead(result.statusCode, {
                'Content-Type': result.headers['content-type'] || 'text/plain',
                ...(result.statusCode === 200 && result.headers['x-walkthrough-step'] && {
                    'X-Walkthrough-Step': result.headers['x-walkthrough-step'],
                    'X-Walkthrough-Reset': result.headers['x-walkthrough-reset'] || 'false',
                    'X-Walkthrough-Transition': result.headers['x-walkthrough-transition'] || '',
                    'X-Walkthrough-Title': result.headers['x-walkthrough-title'] || '',
                    'X-Walkthrough-Actor': result.headers['x-walkthrough-actor'] || '',
                    'X-Walkthrough-Controls': result.headers['x-walkthrough-controls'] || '',
                    'X-Walkthrough-Tutorial': result.headers['x-walkthrough-tutorial'] || '',
                }),
            });
            result.pipe(response);
        });
        upstream.on('error', () => response.writeHead(503).end());
        request.pipe(upstream);
    });

    server.listen(0, '127.0.0.1', () => {
        const url = 'http://127.0.0.1:' + server.address().port + prefix + '/';
        if (discoveryFile) {
            const temporary = discoveryFile + '.' + process.pid;
            fs.writeFileSync(temporary, url, { mode: 0o600, flag: 'wx' });
            fs.renameSync(temporary, discoveryFile);
        }
        console.log('Open the Walkthrough Companion at ' + url);
        child = spawn('bin/lgu-permit-walkthrough', ['manual'], {
            stdio: 'inherit', detached: true,
            env: { ...process.env, PERMIT_RECORDING_HOST: '127.0.0.1', PERMIT_RECORDING_PORT: String(port), PERMIT_COMPANION_VIEW_SOCKET: socketPath },
        });
        child.once('exit', code => {
            server.closeAllConnections();
            server.close();
            if (discoveryFile && fs.existsSync(discoveryFile) && fs.readFileSync(discoveryFile, 'utf8') === url) {
                fs.rmSync(discoveryFile, { force: true });
            }
            fs.rmSync(privateDirectory, { recursive: true, force: true });
            process.exitCode = code ?? 1;
        });
    });

    for (const signal of ['SIGINT', 'SIGTERM']) {
        process.once(signal, () => { if (child?.pid) process.kill(-child.pid, signal); });
    }
}
