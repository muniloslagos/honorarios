import * as pdfjs from './vendor/pdfjs/pdf.min.mjs';

pdfjs.GlobalWorkerOptions.workerSrc = new URL('./vendor/pdfjs/pdf.worker.min.mjs', import.meta.url).href;

export async function appendVisualPrintPages(merged, bytes, name) {
    const prefix = 'No se pudo incluir: ' + name + '. ';
    const maxBytes = 64 * 1024 * 1024;
    if (bytes.byteLength > maxBytes) throw new Error(prefix + 'El documento supera el límite de 64 MB.');
    const task = pdfjs.getDocument({data: bytes, isEvalSupported: false, useWasm: false, enableXfa: false});
    const canvas = document.createElement('canvas');
    try {
        const source = await task.promise;
        const permissions = await source.getPermissions();
        const flags = new Set(permissions ?? []);
        const highQuality = flags.has(pdfjs.PermissionFlag.PRINT_HIGH_QUALITY);
        if (!flags.has(pdfjs.PermissionFlag.PRINT)) {
            throw new Error(prefix + 'El PDF no permite imprimir o no se pudieron verificar sus permisos. Adjunta una versión autorizada.');
        }
        if (source.numPages < 1 || source.numPages > 120) {
            throw new Error(prefix + 'El documento supera el límite de páginas o no tiene páginas.');
        }
        const context = canvas.getContext('2d', {alpha: false});
        if (!context) throw new Error(prefix + 'El navegador no pudo crear la copia visual.');
        let totalSize = 0;
        for (let index = 1; index <= source.numPages; index++) {
            const page = await source.getPage(index);
            try {
                const original = page.getViewport({scale: 1});
                const scale = Math.min((highQuality ? 160 : 120) / 72, 2600 / Math.max(original.width, original.height));
                const viewport = page.getViewport({scale});
                canvas.width = Math.ceil(viewport.width);
                canvas.height = Math.ceil(viewport.height);
                await page.render({canvasContext: context, viewport, intent: 'print', background: '#fff'}).promise;
                const image = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.86));
                if (!image) throw new Error(prefix + 'El navegador no pudo generar la imagen de impresión.');
                totalSize += image.size;
                if (totalSize > maxBytes) throw new Error(prefix + 'La copia de impresión supera el límite de 64 MB.');
                const jpg = await merged.embedJpg(await image.arrayBuffer());
                merged.addPage([original.width, original.height]).drawImage(jpg, {x: 0, y: 0, width: original.width, height: original.height});
            } finally {
                page.cleanup();
            }
        }
    } catch (error) {
        if (error.name === 'PasswordException') throw new Error(prefix + 'El PDF requiere contraseña. Adjunta una versión autorizada para impresión.');
        if (error.message?.startsWith(prefix)) throw error;
        throw new Error(prefix + 'El navegador no pudo leer o renderizar el PDF.');
    } finally {
        canvas.width = canvas.height = 0;
        await task.destroy();
    }
}
