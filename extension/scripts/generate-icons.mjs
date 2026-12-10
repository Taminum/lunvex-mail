import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';

const SIZES = [16, 32, 48, 128];
const OUT_DIR = path.resolve(import.meta.dirname, '..', 'src', 'icons');
fs.mkdirSync(OUT_DIR, { recursive: true });

// Carbon Industrial (#0C0D0E canvas, #2C3033 border, #C4E86B LV monogram)
const BG = [0x0c, 0x0d, 0x0e, 0xff];
const BORDER = [0x2c, 0x30, 0x33, 0xff];
const LIME = [0xc4, 0xe8, 0x6b, 0xff];

function distToSegment(px, py, ax, ay, bx, by) {
    const dx = bx - ax;
    const dy = by - ay;
    const lenSq = dx * dx + dy * dy;
    if (lenSq === 0) return Math.hypot(px - ax, py - ay);
    const t = Math.max(0, Math.min(1, ((px - ax) * dx + (py - ay) * dy) / lenSq));
    return Math.hypot(px - (ax + t * dx), py - (ay + t * dy));
}

function roundedBoxSdf(x, y, cx, cy, halfSize, radius) {
    const qx = Math.abs(x - cx) - (halfSize - radius);
    const qy = Math.abs(y - cy) - (halfSize - radius);
    return Math.hypot(Math.max(qx, 0), Math.max(qy, 0)) + Math.min(Math.max(qx, qy), 0) - radius;
}

function samplePixel(nx, ny) {
    // 32x32 viewBox coordinates (matching lunvexBrandSvg)
    const u = nx * 32;
    const v = ny * 32;

    const sdf = roundedBoxSdf(u, v, 16, 16, 15, 6);
    if (sdf > 0) return [0, 0, 0, 0];

    // Stroke geometry matching M5 5v22h22 and M12 5l8 14L28 5 (slightly centered inside rounded frame)
    const segs = [
        [6.5, 7.0, 6.5, 25.0],
        [6.5, 25.0, 24.5, 25.0],
        [12.5, 7.0, 19.0, 19.0],
        [19.0, 19.0, 25.5, 7.0],
    ];
    let minD = 999;
    for (const [ax, ay, bx, by] of segs) {
        minD = Math.min(minD, distToSegment(u, v, ax, ay, bx, by));
    }
    if (minD <= 1.75) return LIME;
    if (sdf > -1.2) return BORDER;
    return BG;
}

function crc32(buf) {
    let c = 0xffffffff;
    for (let i = 0; i < buf.length; i++) {
        c ^= buf[i];
        for (let k = 0; k < 8; k++) {
            c = (c >>> 1) ^ (c & 1 ? 0xedb88320 : 0);
        }
    }
    return (c ^ 0xffffffff) >>> 0;
}

function makeChunk(type, data) {
    const len = Buffer.alloc(4);
    len.writeUInt32BE(data.length, 0);
    const typeBuf = Buffer.from(type, 'ascii');
    const crcBuf = Buffer.alloc(4);
    crcBuf.writeUInt32BE(crc32(Buffer.concat([typeBuf, data])), 0);
    return Buffer.concat([len, typeBuf, data, crcBuf]);
}

function renderPng(size) {
    const raw = Buffer.alloc(size * (1 + size * 4));
    const sub = 4; // 4x4 supersampling for crisp edges at 16px and 128px

    for (let y = 0; y < size; y++) {
        const rowOffset = y * (1 + size * 4);
        raw[rowOffset] = 0; // filter None
        for (let x = 0; x < size; x++) {
            let rSum = 0;
            let gSum = 0;
            let bSum = 0;
            let aSum = 0;
            for (let sy = 0; sy < sub; sy++) {
                for (let sx = 0; sx < sub; sx++) {
                    const nx = (x + (sx + 0.5) / sub) / size;
                    const ny = (y + (sy + 0.5) / sub) / size;
                    const [r, g, b, a] = samplePixel(nx, ny);
                    rSum += r * (a / 255);
                    gSum += g * (a / 255);
                    bSum += b * (a / 255);
                    aSum += a;
                }
            }
            const samples = sub * sub;
            const outA = Math.round(aSum / samples);
            const pxOffset = rowOffset + 1 + x * 4;
            if (outA > 0) {
                raw[pxOffset] = Math.min(255, Math.round((rSum / samples) * (255 / outA)));
                raw[pxOffset + 1] = Math.min(255, Math.round((gSum / samples) * (255 / outA)));
                raw[pxOffset + 2] = Math.min(255, Math.round((bSum / samples) * (255 / outA)));
                raw[pxOffset + 3] = outA;
            }
        }
    }

    const ihdr = Buffer.alloc(13);
    ihdr.writeUInt32BE(size, 0);
    ihdr.writeUInt32BE(size, 4);
    ihdr[8] = 8; // bit depth
    ihdr[9] = 6; // RGBA
    ihdr[10] = 0;
    ihdr[11] = 0;
    ihdr[12] = 0;

    return Buffer.concat([
        Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
        makeChunk('IHDR', ihdr),
        makeChunk('IDAT', zlib.deflateSync(raw, { level: 9 })),
        makeChunk('IEND', Buffer.alloc(0)),
    ]);
}

for (const size of SIZES) {
    const outPath = path.join(OUT_DIR, `icon-${size}.png`);
    fs.writeFileSync(outPath, renderPng(size));
    console.log(`Generated ${outPath}`);
}
