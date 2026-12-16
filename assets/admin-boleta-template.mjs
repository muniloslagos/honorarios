import {openBoletaPdf, readBoleta} from './boleta-pdf.mjs?v=total-honorarios-fila';

const form = document.getElementById('boleta-template-form');
const picker = document.getElementById('boleta-template-file');
const canvas = document.getElementById('boleta-template-preview');
const field = document.getElementById('boleta-template-field');
const status = document.getElementById('boleta-template-status');
const testButton = document.getElementById('boleta-template-test');
const testStatus = document.getElementById('boleta-template-test-status');
const testResults = document.getElementById('boleta-template-test-results');
const image = document.createElement('canvas');
const fields = ['boleta_number', 'boleta_date', 'boleta_amount'];
const colors = ['#b22352', '#087b68', '#145bc3'];
const input = (name, key) => form.elements.namedItem(`zones[${name}][${key}]`);
let start, drawingField, revision = 0;
let testReading;

function zonesForTest() {
    if (!form.elements.namedItem('template_enabled').checked) return null;
    return Object.fromEntries(fields.map(name => {
        const coordinates = Object.fromEntries(['x', 'y', 'w', 'h'].map(key => {
            const field = input(name, key);
            return [key, field.valueAsNumber];
        }));
        const {x, y, w, h} = coordinates;
        if (![x, y, w, h].every(Number.isFinite) || x < 0 || y < 0 || w < 1 || h < 1 ||
            x + w > 100.001 || y + h > 100.001) {
            throw new Error('Marca las tres zonas dentro de la página o desactiva la plantilla para probar la lectura general.');
        }
        return [name, coordinates];
    }));
}

testButton.addEventListener('click', async () => {
    const file = picker.files[0];
    if (!file || testReading) return;
    const controller = testReading = new AbortController();
    testButton.disabled = true;
    testResults.hidden = true;
    testStatus.textContent = 'Leyendo datos de boleta…';
    try {
        const data = await readBoleta(file, {
            signal: controller.signal,
            zones: zonesForTest(),
            onOcr: () => {
                if (!controller.signal.aborted) testStatus.textContent = 'Reconociendo la boleta con OCR en este navegador…';
            },
        });
        if (controller.signal.aborted) return;
        for (const result of testResults.querySelectorAll('[data-test-result]')) {
            const value = data[result.dataset.testResult];
            result.textContent = value == null ? 'No detectado' : String(value);
        }
        testResults.hidden = false;
        testStatus.textContent = fields.every(name => data[name] != null)
            ? 'Datos extraídos. Compáralos con el PDF de ejemplo.'
            : 'No se detectaron todos los datos. Revisa las zonas y vuelve a probar.';
    } catch (error) {
        if (!controller.signal.aborted) {
            testStatus.textContent = error.message === 'ocr-timeout'
                ? 'El OCR tardó demasiado. Vuelve a intentar.'
                : error.message?.startsWith('Marca las tres zonas')
                    ? error.message
                    : 'No fue posible leer la boleta automáticamente.';
        }
    } finally {
        if (testReading === controller) {
            testReading = undefined;
            testButton.disabled = !picker.files.length;
        }
    }
});

function selectZone(name) {
    if (!fields.includes(name)) return;
    field.value = name;
    form.querySelectorAll('[data-mark-zone]').forEach(button => {
        const active = button.dataset.markZone === name;
        button.setAttribute('aria-pressed', String(active));
        button.classList.toggle('light', !active);
    });
    if (!canvas.hidden) status.textContent = `Marcando: ${field.selectedOptions[0].textContent}. Arrastra sobre la boleta.`;
}

field.addEventListener('change', () => selectZone(field.value));
form.addEventListener('focusin', event => {
    const group = event.target.closest('[data-boleta-zone]');
    if (group) selectZone(group.dataset.boletaZone);
});
form.querySelectorAll('[data-mark-zone]').forEach(button => button.addEventListener('click', () => {
    selectZone(button.dataset.markZone);
    if (!canvas.hidden) canvas.scrollIntoView({block: 'nearest'});
}));
selectZone(field.value);

function draw(draft) {
    if (canvas.hidden) return;
    const ctx = canvas.getContext('2d');
    ctx.drawImage(image, 0, 0);
    fields.forEach((name, index) => {
        const [x, y, w, h] = name === drawingField && draft ? draft : ['x','y','w','h'].map(k => Number(input(name,k).value));
        ctx.strokeStyle = colors[index];
        ctx.lineWidth = 3;
        ctx.strokeRect(x * canvas.width / 100, y * canvas.height / 100, w * canvas.width / 100, h * canvas.height / 100);
    });
}

picker.addEventListener('change', async () => {
    const current = ++revision;
    const file = picker.files[0];
    testReading?.abort();
    testReading = undefined;
    testButton.disabled = !file;
    testResults.hidden = true;
    testStatus.textContent = '';
    canvas.hidden = true;
    status.textContent = '';
    if (!file) return;
    let task;
    try {
        status.textContent = 'Abriendo primera página…';
        task = (await openBoletaPdf(file)).task;
        const page = await (await task.promise).getPage(1);
        const original = page.getViewport({scale: 1});
        const viewport = page.getViewport({scale: Math.min(900 / original.width, 1500 / original.height)});
        const rendered = document.createElement('canvas');
        rendered.width = Math.ceil(viewport.width);
        rendered.height = Math.ceil(viewport.height);
        await page.render({canvasContext: rendered.getContext('2d'), viewport}).promise;
        if (current !== revision) return;
        canvas.width = image.width = rendered.width;
        canvas.height = image.height = rendered.height;
        image.getContext('2d').drawImage(rendered, 0, 0);
        canvas.hidden = false;
        draw();
        selectZone(field.value);
    } catch {
        if (current === revision) status.textContent = 'No se pudo abrir el PDF de ejemplo.';
    } finally {
        if (task) await task.destroy();
    }
});

function point(event) {
    const rect = canvas.getBoundingClientRect();
    return [(event.clientX - rect.left) / rect.width, (event.clientY - rect.top) / rect.height].map(n => Math.min(100, Math.max(0, n * 100)));
}
function box([x,y], [a,b]) { return [Math.min(x,a), Math.min(y,b), Math.abs(x-a), Math.abs(y-b)]; }
canvas.addEventListener('pointerdown', event => { canvas.setPointerCapture(event.pointerId); drawingField = field.value; start = point(event); });
canvas.addEventListener('pointermove', event => { if (start) draw(box(start,point(event))); });
canvas.addEventListener('pointercancel', () => { start = null; draw(); });
canvas.addEventListener('pointerup', event => {
    if (!start) return;
    const zone = box(start, point(event));
    start = null;
    if (zone[2] >= 1 && zone[3] >= 1) ['x','y','w','h'].forEach((key, index) => { input(drawingField,key).value = (Math.floor(zone[index] * 100) / 100).toFixed(2); });
    draw();
});
form.addEventListener('input', event => { if (event.target.name.startsWith('zones[')) draw(); });
