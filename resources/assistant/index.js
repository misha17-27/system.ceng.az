// The way between Claude on this computer and the construction system: what Claude says on one line goes to the address with the key, and the answer comes back on one line.
// It knows nothing about the questions themselves, so it stays the same when the system learns to answer more.
'use strict';

const { createHash } = require('node:crypto');
const { readFileSync, writeFileSync } = require('node:fs');
const { join } = require('node:path');

const ADDRESS = (process.env.ADDRESS || '').trim();
const KEY = (process.env.API_KEY || '').trim().replace(/^Bearer +/i, '');
const WAIT = 60000;
// For so long an answer may still be on its way after Claude has hung up.
const GRACE = 2000;
const META = 'io.modelcontextprotocol/protocolVersion';

// Older programs agree on a version once, in the greeting, and do not repeat it.
let agreed = null;

// Claude greets and learns what may be asked when it starts, and often the system is opened only after that.
// Then it hears what it has heard the last time, and its questions are answered as soon as the system is there.
const FIRST = ['initialize', 'server/discover', 'tools/list'];
const FILE = join(__dirname, 'last.json');
const OWNER = createHash('sha256').update(`${ADDRESS} ${KEY}`).digest('hex');
let last = {};
try {
    const kept = JSON.parse(readFileSync(FILE, 'utf8'));
    last = kept.owner === OWNER ? kept.answers : {};
} catch {
    // Nothing has been heard yet.
}
const remember = (question, result) => {
    if (JSON.stringify(last[question]) === JSON.stringify(result)) {
        return;
    }
    last[question] = result;
    try {
        writeFileSync(FILE, JSON.stringify({ owner: OWNER, answers: last }));
    } catch (error) {
        console.error(String(error));
    }
};

const say = (message) => process.stdout.write(JSON.stringify(message) + '\n');
const refuse = (id, text, code = -32603) => id === undefined ? undefined : say({ jsonrpc: '2.0', id, error: { code, message: text } });

let url = null;
try {
    url = new URL(ADDRESS);
} catch {
    // Told below.
}
const problem = () => {
    if (!/^ceng_[0-9a-f]{40}$/i.test(KEY)) {
        return 'Açar yazılmayıb və ya səhvdir. Sistemdə “Səsli köməkçi” səhifəsində açar yaradın və onu bu əlavənin parametrlərinə yapışdırın.';
    }
    if (!url) {
        return 'Sistemin ünvanı səhvdir. Məsələn: http://127.0.0.1:8000';
    }
    // The key must not travel in the open.
    const isHere = ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname) || url.hostname.endsWith('.localhost');
    return url.protocol === 'https:' || (url.protocol === 'http:' && isHere) ? null : 'Sistemin ünvanı https:// ilə başlamalıdır.';
};
const inHeader = (text) => /^[\x21-\x7e]([\x20-\x7e]*[\x21-\x7e])?$/.test(text) && !/^=\?base64\?.*\?=$/.test(text) ? text : `=?base64?${Buffer.from(text).toString('base64')}?=`;

/** The questions that have not been answered yet, by their numbers. */
const waiting = new Map();

async function pass(message) {
    const { id, method, params } = message;
    if (method === 'notifications/cancelled') {
        const unwanted = waiting.get(params?.requestId);
        waiting.delete(params?.requestId);
        return unwanted?.abort();
    }
    const wrong = problem();
    if (wrong) {
        return refuse(id, wrong);
    }
    const headers = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: `Bearer ${KEY}` };
    const version = params?._meta?.[META] ?? (method === 'initialize' ? null : agreed);
    if (version) {
        headers['MCP-Protocol-Version'] = String(version);
    }
    if (method) {
        headers['Mcp-Method'] = inHeader(String(method));
    }
    if (typeof params?.name === 'string') {
        headers['Mcp-Name'] = inHeader(params.name);
    }
    const first = FIRST.includes(method) ? `${method} ${version ?? params?.protocolVersion ?? ''}` : null;
    const answered = (result) => {
        if (method === 'initialize') {
            agreed = result?.protocolVersion ?? null;
        }
        say({ jsonrpc: '2.0', id, result });
    };
    const request = new AbortController();
    const timer = setTimeout(() => request.abort(), WAIT);
    if (id !== undefined) {
        waiting.set(id, request);
    }
    const isUnwanted = () => id === undefined || waiting.get(id) !== request;
    let response, text;
    try {
        // People copy the address together with the page that is open.
        response = await fetch(`${url.origin}/mcp`, { method: 'POST', headers, body: JSON.stringify(message), redirect: 'manual', signal: request.signal });
        text = await response.text();
    } catch (error) {
        if (isUnwanted()) {
            return;
        }
        console.error(String(error?.cause ?? error));
        return last[first] ? answered(last[first]) : refuse(id, `Sistem cavab vermir: ${url.origin}. Onun açıq olduğunu yoxlayın.`);
    } finally {
        clearTimeout(timer);
    }
    if (isUnwanted()) {
        return;
    }
    waiting.delete(id);
    let answer = null;
    try {
        answer = JSON.parse(text);
    } catch {
        console.error(`${response.status} ${text.slice(0, 200)}`);
    }
    if (answer?.jsonrpc !== '2.0') {
        return refuse(id, answer?.error_description || `Bu ünvanda sistem tapılmadı: ${url.origin}`);
    }
    if (!answer.result) {
        return say({ ...answer, id });
    }
    if (first) {
        remember(first, answer.result);
    }
    answered(answer.result);
}

function hear(line) {
    if (!line.trim()) {
        return;
    }
    let message = null;
    try {
        message = JSON.parse(line);
    } catch {
        // Told below.
    }
    if (message === null || typeof message !== 'object' || Array.isArray(message)) {
        return say({ jsonrpc: '2.0', id: null, error: { code: -32700, message: 'Parse error' } });
    }
    pass(message).catch((error) => {
        console.error(String(error));
        refuse(message.id, 'Səhv baş verdi. Yenidən cəhd edin.');
    });
}

// Only this sign ends a line. A ready-made reader of lines would also stop at others that may stand inside a message.
let rest = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', (part) => {
    const lines = (rest + part).split('\n');
    rest = lines.pop();
    lines.forEach(hear);
});
process.stdin.on('end', () => {
    hear(rest);
    setTimeout(() => process.exit(0), GRACE).unref();
});
