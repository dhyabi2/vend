#!/usr/bin/env node
/**
 * Runs the Saleor Nano app on node:http. Configuration comes from the
 * environment only (see README): no key, no seed, no app token is read or kept.
 */

import { createServer } from 'node:http';
import { pathToFileURL } from 'node:url';

import { createApp, loadConfig } from './saleor.mjs';

const MAX_BODY_BYTES = 1024 * 1024;

export function startServer(config, options = {}) {
    const app = createApp(config, options);
    const server = createServer((req, res) => {
        const chunks = [];
        let size = 0;
        let tooLarge = false;
        req.on('data', (chunk) => {
            size += chunk.length;
            if (size > MAX_BODY_BYTES) tooLarge = true;
            else chunks.push(chunk);
        });
        req.on('end', async () => {
            let reply;
            try {
                reply = tooLarge
                    ? { status: 413, body: { error: 'too large' } }
                    : await app.handle({
                          method: req.method,
                          path: req.url,
                          headers: req.headers,
                          rawBody: Buffer.concat(chunks),
                      });
            } catch (error) {
                console.error('saleor-app-nano:', error);
                reply = { status: 500, body: { error: 'internal error' } };
            }
            res.writeHead(reply.status, { 'content-type': 'application/json' });
            res.end(JSON.stringify(reply.body));
        });
    });
    return server;
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
    const config = loadConfig(process.env);
    const port = Number(process.env.PORT ?? 3000);
    const host = process.env.HOST ?? '127.0.0.1';
    startServer(config).listen(port, host, () => {
        console.log('saleor-app-nano listening on ' + host + ':' + port + ', manifest at ' + config.appUrl + '/api/manifest');
    });
}
