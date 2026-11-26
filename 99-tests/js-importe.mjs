// Prüft, ob jeder benannte Import aus einer eigenen Datei dort auch exportiert
// wird. ESLint und knip melden das nicht; im Browser bricht dann das ganze Modul.
// Aufruf: node 99-tests/js-importe.mjs
import { readFileSync, existsSync, readdirSync, statSync } from 'node:fs';
import { join, dirname, normalize } from 'node:path';

const dateien = [];
(function sammle(ordner) {
    for (const name of readdirSync(ordner)) {
        const pfad = join(ordner, name);
        if (statSync(pfad).isDirectory()) {
            if (name !== 'lib') sammle(pfad);
        } else if (name.endsWith('.js')) {
            dateien.push(pfad);
        }
    }
})('public');

const exporte = new Map();
function exporteVon(datei) {
    if (!exporte.has(datei)) {
        const text = readFileSync(datei, 'utf8');
        const namen = new Set([...text.matchAll(/export\s+(?:async\s+)?(?:function\*?|const|let|class)\s+([A-Za-z_$][\w$]*)/g)].map(m => m[1]));
        for (const [, block] of text.matchAll(/export\s*\{([^}]*)\}/g)) {
            block.split(',').map(t => t.trim()).filter(Boolean).forEach(t => namen.add(t.split(' as ').pop().trim()));
        }
        exporte.set(datei, namen);
    }
    return exporte.get(datei);
}

const fehler = [];
for (const datei of dateien) {
    for (const [, namen, pfad] of readFileSync(datei, 'utf8').matchAll(/import\s*\{([^}]*)\}\s*from\s*'([^']+)'/g)) {
        if (!pfad.startsWith('.')) continue;
        const ziel = normalize(join(dirname(datei), pfad.split('?')[0]));
        if (!existsSync(ziel)) {
            fehler.push(`${datei}: ${pfad} gibt es nicht`);
            continue;
        }
        for (const name of namen.split(',').map(n => n.trim().split(' as ')[0].trim()).filter(Boolean)) {
            if (!exporteVon(ziel).has(name)) fehler.push(`${datei}: ${name} wird von ${pfad} nicht exportiert`);
        }
    }
}
fehler.forEach(f => console.error(f));
process.exit(fehler.length ? 1 : 0);
