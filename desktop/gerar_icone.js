// Gera icon.png (256x256) com o monograma GS em degradê índigo -> ciano (sem dependências externas)
const fs = require('fs');
const zlib = require('zlib');

const W = 256, H = 256, R = 56;
const raw = Buffer.alloc((W * 4 + 1) * H);

// Desenha um retângulo arredondado com degradê índigo (#4f46e5) -> ciano (#06b6d4)
function insideRoundedRect(x, y) {
    const cx = Math.max(R, Math.min(W - 1 - R, x));
    const cy = Math.max(R, Math.min(H - 1 - R, y));
    const dx = x - cx, dy = y - cy;
    return dx * dx + dy * dy <= R * R;
}

// Letras vetoriais simples "GS" usando bitmap 5x7 escalado
const FONT = {
    G: [
        '01110',
        '10001',
        '10000',
        '10111',
        '10001',
        '10001',
        '01110',
    ],
    S: [
        '01111',
        '10000',
        '10000',
        '01110',
        '00001',
        '00001',
        '11110',
    ],
};

function isLetterPixel(x, y) {
    const scale = 16;
    const startY = Math.floor((H - 7 * scale) / 2);
    const startXg = 38;
    const startXs = 138;
    const gy = Math.floor((y - startY) / scale);
    if (gy < 0 || gy >= 7) return false;
    const gx = Math.floor((x - startXg) / scale);
    if (gx >= 0 && gx < 5 && FONT.G[gy][gx] === '1') return true;
    const sx = Math.floor((x - startXs) / scale);
    if (sx >= 0 && sx < 5 && FONT.S[gy][sx] === '1') return true;
    return false;
}

for (let y = 0; y < H; y++) {
    const row = y * (W * 4 + 1);
    raw[row] = 0; // filter none
    for (let x = 0; x < W; x++) {
        const p = row + 1 + x * 4;
        if (!insideRoundedRect(x, y)) {
            raw[p] = raw[p + 1] = raw[p + 2] = raw[p + 3] = 0;
            continue;
        }
        if (isLetterPixel(x, y)) {
            raw[p] = 255; raw[p + 1] = 255; raw[p + 2] = 255; raw[p + 3] = 255;
        } else {
            const t = (x + y) / (W + H);
            raw[p]     = Math.round(79  + (6   - 79)  * t);
            raw[p + 1] = Math.round(70  + (182 - 70)  * t);
            raw[p + 2] = Math.round(229 + (212 - 229) * t);
            raw[p + 3] = 255;
        }
    }
}

function crc32(buf) {
    let c = 0xffffffff;
    for (let i = 0; i < buf.length; i++) {
        c ^= buf[i];
        for (let k = 0; k < 8; k++) c = (c >>> 1) ^ (0xedb88320 & -(c & 1));
    }
    return (c ^ 0xffffffff) >>> 0;
}

function chunk(type, data) {
    const len = Buffer.alloc(4); len.writeUInt32BE(data.length, 0);
    const t = Buffer.from(type);
    const crc = Buffer.alloc(4); crc.writeUInt32BE(crc32(Buffer.concat([t, data])), 0);
    return Buffer.concat([len, t, data, crc]);
}

const ihdr = Buffer.alloc(13);
ihdr.writeUInt32BE(W, 0); ihdr.writeUInt32BE(H, 4);
ihdr[8] = 8; ihdr[9] = 6; // 8-bit RGBA

const png = Buffer.concat([
    Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]),
    chunk('IHDR', ihdr),
    chunk('IDAT', zlib.deflateSync(raw)),
    chunk('IEND', Buffer.alloc(0)),
]);

fs.writeFileSync(__dirname + '/icon.png', png);
console.log('icon.png gerado (' + png.length + ' bytes)');
