const sourceLimit = 20 * 1024 * 1024;
const resultLimit = 900 * 1024;
const maxSide = 1600;
const maxPixels = 1_600_000;

function readJpegSize(bytes, view) {
    let offset = 2;
    while (offset + 4 < bytes.length && bytes[offset++] === 255) {
        while (bytes[offset] === 255) offset++;
        const marker = bytes[offset++];
        if (marker === 0xda || marker === 0xd9 || offset + 2 > bytes.length) break;
        const length = view.getUint16(offset);
        if (length < 2 || offset + length > bytes.length) break;
        const isFrame = marker >= 0xc0 && marker <= 0xcf && ![0xc4,0xc8,0xcc].includes(marker);
        if (isFrame && length >= 7) return [view.getUint16(offset + 5), view.getUint16(offset + 3)];
        offset += length;
    }
    return [];
}

function dimensions(buffer) {
    const bytes = new Uint8Array(buffer);
    const view = new DataView(buffer);
    if (bytes.length < 30) return [];
    const text = (start, length) => String.fromCharCode(...bytes.subarray(start, start + length));
    if (bytes[0] === 255 && bytes[1] === 216 && bytes[2] === 255) return readJpegSize(bytes, view);
    if (view.getUint32(0) === 0x89504e47 && view.getUint32(4) === 0x0d0a1a0a && text(12,4) === 'IHDR') {
        return [view.getUint32(16), view.getUint32(20)];
    }
    if (text(0,6) === 'GIF87a' || text(0,6) === 'GIF89a') return [view.getUint16(6,true), view.getUint16(8,true)];
    if (text(0,4) !== 'RIFF' || text(8,4) !== 'WEBP') return [];
    const format = text(12,4);
    if (format === 'VP8X') {
        const little24 = at => bytes[at] + bytes[at+1] * 256 + bytes[at+2] * 65536;
        return [little24(24)+1, little24(27)+1];
    }
    if (format === 'VP8L' && bytes[20] === 47) {
        const packed = view.getUint32(21,true);
        return [(packed & 0x3fff)+1, ((packed >>> 14) & 0x3fff)+1];
    }
    if (format === 'VP8 ' && bytes[23] === 0x9d && bytes[24] === 1 && bytes[25] === 0x2a) {
        return [view.getUint16(26,true) & 0x3fff, view.getUint16(28,true) & 0x3fff];
    }
    return [];
}

function checkAbort(signal) {
    if (signal?.aborted) throw new DOMException('图片载入已取消。', 'AbortError');
}

async function decode(file) {
    if (typeof createImageBitmap === 'function') {
        try { return await createImageBitmap(file, {imageOrientation:'from-image'}); }
        catch { /* Browser Image decoders may support formats not exposed to ImageBitmap. */ }
    }
    const objectUrl = URL.createObjectURL(file);
    try {
        const image = new Image();
        image.src = objectUrl;
        await image.decode();
        return image;
    } catch {
        throw new Error('图片无法读取，请选一张完整的 JPG、PNG、WebP 或 GIF。');
    } finally {
        URL.revokeObjectURL(objectUrl);
    }
}

export async function prepareLocalImage(file, signal) {
    if (!(file instanceof Blob) || !file.size) throw new Error('请选择一张图片。');
    if (file.size > sourceLimit) throw new Error('原图不得超过 20 MB。');
    checkAbort(signal);
    const [sourceWidth, sourceHeight] = dimensions(await file.slice(0,1024*1024).arrayBuffer());
    if (!sourceWidth || !sourceHeight) throw new Error('请选择有效的 JPG、PNG、WebP 或 GIF 图片。');
    if (sourceWidth > 12000 || sourceHeight > 12000 || sourceWidth * sourceHeight > 64_000_000) {
        throw new Error('原图尺寸过大，请缩小后再选择。');
    }
    checkAbort(signal);
    const image = await decode(file);
    const width = image.naturalWidth || image.width;
    const height = image.naturalHeight || image.height;
    let scale = Math.min(1, maxSide / Math.max(width,height), Math.sqrt(maxPixels / (width*height)));
    const canvas = document.createElement('canvas');
    const ctx = canvas.getContext('2d');
    try {
        for (const quality of [0.86, 0.75, 0.66, 0.6]) {
            checkAbort(signal);
            canvas.width = Math.max(1,Math.floor(width*scale));
            canvas.height = Math.max(1,Math.floor(height*scale));
            ctx.imageSmoothingQuality = 'high';
            ctx.drawImage(image,0,0,canvas.width,canvas.height);
            const encoded = await new Promise(resolve => canvas.toBlob(resolve,'image/webp',quality));
            checkAbort(signal);
            if (encoded?.type !== 'image/webp') throw new Error('当前浏览器无法压缩 WebP，请用新版浏览器重试。');
            if (encoded.size <= resultLimit) return encoded;
            scale *= Math.min(0.93, Math.sqrt(resultLimit / encoded.size) * 0.95);
        }
        throw new Error('图片压缩后仍然过大，请选一张较小的图片。');
    } finally {
        image.close?.();
        canvas.width = canvas.height = 0;
    }
}

export async function uploadLocalImage(image, {name='', mobile=false, signal}={}) {
    const data = new FormData();
    data.append('image',image,'photo.webp');
    data.append('name',name);
    data.append('mobile',mobile?'1':'0');
    const response = await fetch('image.php',{method:'POST',body:data,credentials:'same-origin',signal});
    let result;
    try { result = await response.json(); }
    catch { throw new Error(response.status === 413 ? '压缩后的图片超过服务器限制。' : '图片载入失败，请重试。'); }
    if (!response.ok || !result.ok) {
        const error = new Error(result.error || '图片载入失败，请重试。');
        error.status = response.status;
        throw error;
    }
    return result;
}
