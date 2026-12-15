// ZIP32, stored entries: the original PDF bytes are never rewritten.
const table = Uint32Array.from({length: 256}, (_, n) => {
    for (let i = 0; i < 8; i++) n = n & 1 ? 0xedb88320 ^ (n >>> 1) : n >>> 1;
    return n >>> 0;
});

function crc32(bytes) {
    let crc = 0xffffffff;
    for (const byte of bytes) crc = table[(crc ^ byte) & 255] ^ (crc >>> 8);
    return (crc ^ 0xffffffff) >>> 0;
}

function header(length) {
    const bytes = new Uint8Array(length);
    const view = new DataView(bytes.buffer);
    return {bytes, u16: (i, n) => view.setUint16(i, n, true), u32: (i, n) => view.setUint32(i, n, true)};
}

export async function buildDocumentZip(documents, readDocument) {
    const entries = [], directory = [];
    const encoder = new TextEncoder();
    const limit = 256 * 1024 * 1024;
    let offset = 0, directorySize = 0;
    if (!documents.length || documents.length > 500) throw new Error('Cantidad de documentos fuera de límite.');
    for (const [index, document] of documents.entries()) {
        const safeTitle = (document.filename || document.title).replace(/[\\/:*?"<>|\x00-\x1f]/g, '_').trim().replace(/\.pdf$/i, '');
        const name = encoder.encode(String(index + 1).padStart(2, '0') + ' - ' + safeTitle.slice(0, 120) + '.pdf');
        const pdf = new Uint8Array(await readDocument(document, limit - offset));
        if (offset + pdf.length + 30 + name.length > limit) throw new Error('La descarga supera los 256 MB.');
        const crc = crc32(pdf);
        const local = header(30);
        local.u32(0, 0x04034b50); local.u16(4, 20); local.u16(6, 0x800); local.u16(12, 0x21);
        local.u32(14, crc); local.u32(18, pdf.length); local.u32(22, pdf.length); local.u16(26, name.length);
        const central = header(46);
        central.u32(0, 0x02014b50); central.u16(4, 20); central.u16(6, 20); central.u16(8, 0x800); central.u16(14, 0x21);
        central.u32(16, crc); central.u32(20, pdf.length); central.u32(24, pdf.length); central.u16(28, name.length); central.u32(42, offset);
        entries.push(local.bytes, name, pdf);
        directory.push(central.bytes, name);
        offset += local.bytes.length + name.length + pdf.length;
        directorySize += central.bytes.length + name.length;
    }
    const end = header(22);
    end.u32(0, 0x06054b50); end.u16(8, documents.length); end.u16(10, documents.length);
    end.u32(12, directorySize); end.u32(16, offset);
    return new Blob([...entries, ...directory, end.bytes], {type: 'application/zip'});
}
