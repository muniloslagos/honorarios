const months = 'enero febrero marzo abril mayo junio julio agosto septiembre octubre noviembre diciembre'.split(' ');

export function parseBoleta(text) {
    text = text.normalize('NFD').replace(/\p{M}/gu, '').replace(/[^\S\r\n]+/g, ' ');
    if (!/boleta\s+de\s+honorarios/i.test(text)) return {};
    const fields = {};
    const number = text.match(/\bN *[°ºo.*]+ *:? *(\d{1,15})\b/i);
    if (number) fields.boleta_number = number[1];
    const date = text.match(/\bFecha *: *(\d{1,2})(?: +de +|[/.\-])([a-z]+|\d{1,2})(?: +de +|[/.\-])(\d{4})\b/i);
    if (date) {
        const month = /^\d+$/.test(date[2]) ? Number(date[2]) : months.indexOf(date[2].toLowerCase()) + 1;
        const value = new Date(Date.UTC(Number(date[3]), month - 1, Number(date[1])));
        if (value.getUTCFullYear() === Number(date[3]) && value.getUTCMonth() + 1 === month && value.getUTCDate() === Number(date[1])) {
            fields.boleta_date = value.toISOString().slice(0, 10);
        }
    }
    // Table borders can appear as pipes and PDF text can split the label and value.
    const amount = text.match(/^[ |]*Total\s+Honorarios(?=[ :$|\r\n])[ :$|]*(?:\r?\n[ :$|]*)?(\d{1,3}(?:[., ]\d{3})+|\d+) *(?:\.-)?[ |)]*$/im);
    if (amount) {
        const value = Number(amount[1].replace(/\D/g, ''));
        if (value > 0 && value <= 999999999999) fields.boleta_amount = value;
    }
    return fields;
}

let ocrLibrary;
function loadOcrLibrary() {
    ocrLibrary ??= new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = new URL('./vendor/ocr/tesseract.min.js', import.meta.url).href;
        script.onload = () => globalThis.Tesseract?.createWorker ? resolve(globalThis.Tesseract) : reject(new Error('ocr-unavailable'));
        script.onerror = () => reject(new Error('ocr-unavailable'));
        document.head.append(script);
    }).catch(error => { ocrLibrary = undefined; throw error; });
    return ocrLibrary;
}

let preparedWorker;
function startWorker() {
    const state = {onError: null};
    const failure = new Promise((_, reject) => { state.onError = () => reject(new Error('ocr-assets')); });
    const dir = new URL('./vendor/ocr/', import.meta.url);
    const start = loadOcrLibrary().then(({createWorker}) => createWorker('spa', 1, {
        workerPath: new URL('worker.min.js', dir).href,
        corePath: new URL('tesseract-core-lstm.wasm.js', dir).href,
        langPath: dir.href, workerBlobURL: false, cacheMethod: 'write', cachePath: 'honorarios-ocr-spa-best-int-v1',
        errorHandler: () => state.onError(),
    }));
    state.ready = Promise.race([start, failure]);
    return state;
}

export function warmBoletaOcr() {
    if (preparedWorker) return;
    const state = preparedWorker = startWorker();
    state.ready.catch(() => { if (preparedWorker === state) preparedWorker = undefined; });
}

async function recognizePage(page, signal, onWorkerError, zones) {
    signal?.throwIfAborted();
    const original = page.getViewport({scale: 1});
    const longestSide = Math.max(original.width, original.height);
    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d', {alpha: false});
    if (!context) throw new Error('canvas-unavailable');
    const renderAt = async (pixels) => {
        signal?.throwIfAborted();
        const viewport = page.getViewport({scale: Math.min(3.5, pixels / longestSide)});
        canvas.width = Math.ceil(viewport.width);
        canvas.height = Math.ceil(viewport.height);
        const render = page.render({canvasContext: context, viewport});
        const cancel = () => render.cancel();
        signal?.addEventListener('abort', cancel, {once: true});
        try { await render.promise; }
        finally { signal?.removeEventListener('abort', cancel); }
        signal?.throwIfAborted();
    };
    let worker;
    try {
        const state = preparedWorker ?? startWorker();
        preparedWorker = undefined;
        worker = await state.ready;
        state.onError = onWorkerError;
        signal?.throwIfAborted();
        await renderAt(2200);
        let zoned = {};
        if (zones) {
            const rectangles = ['boleta_number','boleta_date','boleta_amount'].map(key => {
                const zone = zones[key];
                const left = Math.floor(canvas.width * zone.x / 100), top = Math.floor(canvas.height * zone.y / 100);
                const width = Math.min(canvas.width - left, Math.ceil(canvas.width * zone.w / 100));
                const height = Math.min(canvas.height - top, Math.ceil(canvas.height * zone.h / 100));
                return {left, top, width, height};
            });
            const strip = document.createElement('canvas');
            strip.width = Math.max(...rectangles.map(rect => rect.width)) + 24;
            strip.height = rectangles.reduce((total, rect) => total + rect.height + 24, 12);
            const stripContext = strip.getContext('2d', {alpha: false});
            if (stripContext) {
                stripContext.fillStyle = '#fff';
                stripContext.fillRect(0, 0, strip.width, strip.height);
                let y = 12;
                for (const {left, top, width, height} of rectangles) {
                    stripContext.drawImage(canvas, left, top, width, height, 12, y, width, height);
                    y += height + 24;
                }
                try {
                    const {data} = await worker.recognize(strip);
                    zoned = parseBoleta('BOLETA DE HONORARIOS\n' + data.text);
                    onWorkerError.partial = zoned;
                    if (Object.keys(zoned).length === 3) return zoned;
                    if (zoned.boleta_amount == null) {
                        signal?.throwIfAborted();
                        const {left, top, width, height} = rectangles[2];
                        // Read the selected gross-amount row on its own at higher scale.
                        strip.width = width * 2 + 24;
                        strip.height = height * 2 + 24;
                        stripContext.fillStyle = '#fff';
                        stripContext.fillRect(0, 0, strip.width, strip.height);
                        stripContext.drawImage(canvas, left, top, width, height, 12, 12, width * 2, height * 2);
                        const gross = await worker.recognize(strip);
                        const amount = parseBoleta('BOLETA DE HONORARIOS\n' + gross.data.text).boleta_amount;
                        if (amount != null) zoned.boleta_amount = amount;
                        if (Object.keys(zoned).length === 3) return zoned;
                    }
                } finally { strip.width = strip.height = 0; }
            }
        }
        signal?.throwIfAborted();
        const {data} = await worker.recognize(canvas);
        signal?.throwIfAborted();
        const fields = {...parseBoleta(data.text), ...zoned};
        if (Object.keys(fields).length === 3 || longestSide * 3.5 <= 2200) return fields;
        // Report a partial first pass before retrying so the deadline can preserve it.
        onWorkerError.partial = fields;
        await renderAt(3000);
        const retry = await worker.recognize(canvas);
        signal?.throwIfAborted();
        return {...fields, ...parseBoleta(retry.data.text), ...zoned};
    } finally {
        if (worker) await worker.terminate();
        canvas.width = canvas.height = 0;
    }
}

async function recognizeWithDeadline(page, signal, zones) {
    const controller = new AbortController();
    const cancel = () => controller.abort(signal.reason);
    signal?.addEventListener('abort', cancel, {once: true});
    if (signal?.aborted) cancel();
    let timer, rejectWorker;
    const stop = new Promise((_, reject) => {
        const abort = () => reject(controller.signal.reason);
        controller.signal.addEventListener('abort', abort, {once: true});
        if (controller.signal.aborted) abort();
        timer = setTimeout(() => controller.abort(new Error('ocr-timeout')), 30000);
        // A language-load error in Tesseract can leave createWorker pending.
        rejectWorker = () => reject(new Error('ocr-assets'));
    });
    try {
        return await Promise.race([recognizePage(page, controller.signal, rejectWorker, zones), stop]);
    } catch (error) {
        if (!signal?.aborted && Object.keys(rejectWorker.partial ?? {}).length) return rejectWorker.partial;
        throw error;
    } finally {
        clearTimeout(timer);
        signal?.removeEventListener('abort', cancel);
        controller.abort();
    }
}

export async function openBoletaPdf(file) {
    if (file.size > 20 * 1024 * 1024) throw new Error('file-too-large');
    const pdfjs = await import('./vendor/pdfjs/pdf.min.mjs');
    pdfjs.GlobalWorkerOptions.workerSrc = new URL('./vendor/pdfjs/pdf.worker.min.mjs', import.meta.url).href;
    const task = pdfjs.getDocument({data: await file.arrayBuffer(), isEvalSupported: false, useWasm: false});
    task.onPassword = () => { void task.destroy(); };
    return {task, pdfjs};
}

export async function readBoleta(file, {signal, onOcr, zones} = {}) {
    const {task, pdfjs} = await openBoletaPdf(file);
    try {
        const pdf = await task.promise;
        const permissions = await pdf.getPermissions();
        const page = await pdf.getPage(1);
        let fields = {};
        if (!permissions || Array.from(permissions).includes(pdfjs.PermissionFlag.COPY)) {
            const {items} = await page.getTextContent();
            fields = parseBoleta(items.map(item => (item.str ?? '') + (item.hasEOL ? '\n' : ' ')).join(''));
        }
        if (Object.keys(fields).length === 3) return fields;
        signal?.throwIfAborted();
        onOcr?.();
        try {
            return {...await recognizeWithDeadline(page, signal, zones), ...fields};
        } catch (error) {
            if (Object.keys(fields).length) return fields;
            throw error;
        }
    } finally {
        await task.destroy();
    }
}
