const http = require('node:http');
const fs = require('node:fs');
const keys = new Set(['Enter', 'Tab', 'Backspace', 'Delete', 'Escape', 'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End']);

class BrowserCompanionBridge {
    constructor(socketPath) {
        if (!socketPath) return;
        this.socketPath = socketPath;
        // The launcher owns this private directory. A completed store leaves the socket for its replacement.
        if (fs.existsSync(socketPath)) fs.unlinkSync(socketPath);
        this.server = http.createServer((request, response) => {
            this.handle(request, response).catch(() => response.writeHead(503).end());
        });
        this.ready = new Promise((resolve, reject) => {
            this.server.once('error', reject);
            this.server.listen(socketPath, resolve);
        });
        this.server.unref();
    }

    async show(page, transition = null, guidance = null) {
        if (!this.server) return;
        await this.ready;
        this.active = { page, transition, guidance };
    }

    close() {
        if (!this.server) return;
        this.server.close();
        this.server.closeAllConnections();
    }

    async handle(request, response) {
        const active = this.active;
        const page = active?.page;
        if (!page || page.isClosed()) return response.writeHead(503).end();
        if (request.method === 'GET' && request.url === '/frame') {
            const picture = await page.screenshot({ type: 'jpeg', quality: 65, timeout: 2000 });
            if (this.active !== active) return response.writeHead(503).end();
            const panel = page.locator('#permit-walkthrough-companion');
            const { step, reset, playing, waiting } = active.transition ? { step: 'transition', reset: 'false' }
                : await panel.evaluate(element => ({
                    step: element.dataset.step, reset: element.dataset.reset, playing: element.dataset.playing === 'true', waiting: element.dataset.waitingForFrame === 'true',
                }), undefined, { timeout: 1000 });
            if (this.active !== active || (active.guidance && active.guidance.id !== step)) {
                return response.writeHead(503).end();
            }
            response.setHeader('X-Walkthrough-Step', step);
            response.setHeader('X-Walkthrough-Reset', reset || 'false');
            if (active.transition) response.setHeader('X-Walkthrough-Transition', encodeURIComponent(active.transition));
            if (active.guidance) {
                for (const field of ['title', 'actor', 'tutorial']) {
                    response.setHeader('X-Walkthrough-' + field, encodeURIComponent(active.guidance[field]));
                }
            }
            if (active.guidance) response.setHeader('X-Walkthrough-Controls', encodeURIComponent(JSON.stringify({
                ...active.guidance.ui.controls, playing, final: active.guidance.next.action === 'finished',
            })));
            response.setHeader('Content-Type', 'image/jpeg');
            response.end(picture);
            if (waiting) {
                await panel.evaluate((element, stepId) => {
                    if (element.dataset.step === stepId) element.dispatchEvent(new Event('companion-frame'));
                }, step, { timeout: 1000 }).catch(() => {});
            }
            return;
        }
        if (request.method !== 'POST' || request.url !== '/input') return response.writeHead(404).end();
        let body = '';
        for await (const chunk of request) {
            body += chunk.toString();
            if (body.length > 70000) return response.writeHead(413).end();
        }
        if (this.active !== active || active.transition) return response.writeHead(409).end();
        const input = JSON.parse(body);
        await this.interact(page, input);
        response.writeHead(204).end();
    }

    async interact(page, input) {
        const controls = {
            playback: 'playback', next: 'next', finish: 'next', restart: 'restart', confirm: 'confirm', cancel: 'cancel',
        };
        if (Object.hasOwn(controls, input.action)) {
            return page.locator('#permit-walkthrough-companion').locator('[data-companion-control=' + controls[input.action] + ']').click({ timeout: 2000 });
        }
        if (['down', 'move', 'up', 'wheel'].includes(input.action)) {
            if (!Number.isFinite(input.x) || !Number.isFinite(input.y)) throw new Error('Invalid pointer coordinates.');
            if (input.action === 'wheel') {
                if (Number.isFinite(input.pointerX) && Number.isFinite(input.pointerY)) {
                    await page.mouse.move(Math.max(0, Math.min(1279, input.pointerX)), Math.max(0, Math.min(799, input.pointerY)));
                }
                return page.mouse.wheel(Math.max(-5000, Math.min(5000, input.x)), Math.max(-5000, Math.min(5000, input.y)));
            }
            await page.mouse.move(Math.max(0, Math.min(1279, input.x)), Math.max(0, Math.min(799, input.y)));
            if (input.action === 'down') await page.mouse.down();
            if (input.action === 'up') await page.mouse.up();
            return;
        }
        if (input.action === 'text' && typeof input.text === 'string') return page.keyboard.insertText(input.text.slice(0, 16000));
        if (input.action !== 'key') throw new Error('Unsupported input.');
        if (input.select) return page.keyboard.press('ControlOrMeta+A');
        if (keys.has(input.key)) return page.keyboard.press(input.shift ? 'Shift+' + input.key : input.key);
        if (typeof input.key === 'string' && input.key.length === 1) return page.keyboard.insertText(input.key);
    }
}

module.exports = BrowserCompanionBridge;
