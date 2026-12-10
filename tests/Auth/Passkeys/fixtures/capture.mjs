// Captures what Chromium's virtual authenticator answers to a WebAuthn registration and an
// assertion, for each algorithm asked, as fixtures for OZone's passkey tests.
// Usage: node capture.mjs <out.json>
import { createServer } from 'node:http';
import { writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';

// Run with Playwright installed where Node resolves it.
const require = createRequire(import.meta.url);
const { chromium } = require('playwright');

const server = createServer((req, res) => {
	res.writeHead(200, { 'content-type': 'text/html' });
	res.end('<!doctype html><title>capture</title>');
});
await new Promise((ok) => server.listen(0, '127.0.0.1', ok));
const port = server.address().port;
const origin = `http://localhost:${port}`;

const browser = await chromium.launch();
const page = await browser.newPage();
const cdp = await page.context().newCDPSession(page);
await cdp.send('WebAuthn.enable');
await cdp.send('WebAuthn.addVirtualAuthenticator', {
	options: {
		protocol: 'ctap2',
		transport: 'internal',
		hasResidentKey: true,
		hasUserVerification: true,
		isUserVerified: true,
	},
});
await page.goto(origin);

const out = { rpId: 'localhost', origin, cases: {} };

for (const [name, alg] of [['es256', -7], ['rs256', -257]]) {
	out.cases[name] = await page.evaluate(async (alg) => {
		const b64 = (buf) =>
			btoa(String.fromCharCode(...new Uint8Array(buf)))
				.replaceAll('+', '-')
				.replaceAll('/', '_')
				.replace(/=+$/u, '');
		const challenge1 = crypto.getRandomValues(new Uint8Array(32));
		const made = await navigator.credentials.create({
			publicKey: {
				challenge: challenge1,
				rp: { id: 'localhost', name: 'capture' },
				user: { id: crypto.getRandomValues(new Uint8Array(32)), name: 'jane', displayName: 'jane' },
				pubKeyCredParams: [{ type: 'public-key', alg }],
				authenticatorSelection: { residentKey: 'required', userVerification: 'required' },
				attestation: 'none',
			},
		});
		const challenge2 = crypto.getRandomValues(new Uint8Array(32));
		const used = await navigator.credentials.get({
			publicKey: {
				challenge: challenge2,
				rpId: 'localhost',
				allowCredentials: [{ type: 'public-key', id: made.rawId }],
				userVerification: 'required',
			},
		});
		return {
			alg,
			create: {
				challenge: b64(challenge1),
				id: made.id,
				clientDataJSON: b64(made.response.clientDataJSON),
				attestationObject: b64(made.response.attestationObject),
			},
			get: {
				challenge: b64(challenge2),
				id: used.id,
				clientDataJSON: b64(used.response.clientDataJSON),
				authenticatorData: b64(used.response.authenticatorData),
				signature: b64(used.response.signature),
			},
		};
	}, alg);
}

out.browser = browser.version();
writeFileSync(process.argv[2], JSON.stringify(out, null, '\t') + '\n');
await browser.close();
server.close();
