const months = 'enero febrero marzo abril mayo junio julio agosto septiembre octubre noviembre diciembre'.split(' ');

export function parseBoleta(text) {
    text = text.normalize('NFD').replace(/\p{M}/gu, '').replace(/[^\S\r\n]+/g, ' ');
    if (!/boleta\s+de\s+honorarios/i.test(text)) return {};
    const fields = {};
    const number = text.match(/\bN *[°ºo.]+ *:? *(\d{1,15})\b/i);
    if (number) fields.boleta_number = number[1];
    const date = text.match(/\bFecha *: *(\d{1,2})(?: +de +|[/.\-])([a-z]+|\d{1,2})(?: +de +|[/.\-])(\d{4})\b/i);
    if (date) {
        const month = /^\d+$/.test(date[2]) ? Number(date[2]) : months.indexOf(date[2].toLowerCase()) + 1;
        const value = new Date(Date.UTC(Number(date[3]), month - 1, Number(date[1])));
        if (value.getUTCFullYear() === Number(date[3]) && value.getUTCMonth() + 1 === month && value.getUTCDate() === Number(date[1])) {
            fields.boleta_date = value.toISOString().slice(0, 10);
        }
    }
    const amount = text.match(/^ *Total(?: +liquido)? *: *\$? *(?:\n *\$? *)?(\d{1,3}(?:[., ]\d{3})+|\d+) *(?:\.-)? *$/im);
    if (amount) {
        const value = Number(amount[1].replace(/\D/g, ''));
        if (value > 0 && value <= 999999999999) fields.boleta_amount = value;
    }
    return fields;
}

export async function readBoleta(file) {
    if (file.size > 20 * 1024 * 1024) throw new Error('file-too-large');
    const pdfjs = await import('./vendor/pdfjs/pdf.min.mjs');
    pdfjs.GlobalWorkerOptions.workerSrc = new URL('./vendor/pdfjs/pdf.worker.min.mjs', import.meta.url).href;
    const task = pdfjs.getDocument({data: await file.arrayBuffer(), isEvalSupported: false, useWasm: false, useSystemFonts: false});
    task.onPassword = () => { void task.destroy(); };
    try {
        const pdf = await task.promise;
        const permissions = await pdf.getPermissions();
        if (permissions && !Array.from(permissions).includes(pdfjs.PermissionFlag.COPY)) throw new Error('copy-restricted');
        const page = await pdf.getPage(1);
        const {items} = await page.getTextContent();
        return parseBoleta(items.map(item => (item.str ?? '') + (item.hasEOL ? '\n' : ' ')).join(''));
    } finally {
        await task.destroy();
    }
}
