/*
 * «I tuoi link»: pagine del gruppo e della serata aperte su questo dispositivo, salvate solo in localStorage.
 * Scadono 90 giorni dopo la data della serata, come le serate sul server; al massimo MAX link.
 */
const KEY = 'slice.links';
const MAX = 20;
const KEEP_DAYS = 90;
const KINDS = ['gruppo', 'serata'];

function valid(entry) {
    return entry !== null && typeof entry === 'object'
        && KINDS.includes(entry.kind)
        && typeof entry.path === 'string' && /^\/(g|s)\/[0-9a-f]{10}$/.test(entry.path)
        && typeof entry.name === 'string' && typeof entry.evening === 'string'
        && typeof entry.date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(entry.date)
        && typeof entry.visitedAt === 'number';
}

function expired(entry, now) {
    const until = new Date(entry.date + 'T00:00:00');
    until.setDate(until.getDate() + KEEP_DAYS + 1);

    return now >= until;
}

function read() {
    try {
        const data = JSON.parse(window.localStorage.getItem(KEY) ?? '[]');

        return Array.isArray(data) ? data.filter(valid) : [];
    } catch {
        return [];
    }
}

function write(entries) {
    try {
        window.localStorage.setItem(KEY, JSON.stringify(entries));
    } catch {
        // Storage pieno o non disponibile (es. navigazione privata): i link semplicemente non si ricordano.
    }
}

/** Link validi e non scaduti, il più recente per primo. */
export function list(now = new Date()) {
    const entries = read().filter((entry) => !expired(entry, now)).sort((a, b) => b.visitedAt - a.visitedAt).slice(0, MAX);
    write(entries);

    return entries;
}

export function remember({ kind, path, name, evening, date }) {
    const entry = { kind, path, name, evening, date, visitedAt: Date.now() };
    if (!valid(entry)) {
        return;
    }
    write([entry, ...list().filter((other) => other.path !== path)].slice(0, MAX));
}

export function forget(path) {
    write(read().filter((entry) => entry.path !== path));
}
