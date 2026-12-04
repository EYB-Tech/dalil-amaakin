// Run: node --test tests/js/capture-quality.test.cjs
const test = require('node:test'), assert = require('node:assert');
const vm = require('node:vm'), fs = require('node:fs');
// The browser file is plain script (the package is type=module), so load it the way a page would.
const ctx = { globalThis: {} }; ctx.window = ctx.globalThis; vm.createContext(ctx);
vm.runInContext(fs.readFileSync(__dirname + '/../../public/js/capture-quality.js', 'utf8'), ctx);
const Q = ctx.globalThis.CaptureQuality;
const W = 800, H = 500;
function img(fn) { const d = new Uint8ClampedArray(W * H * 4); for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) { const v = fn(x, y), i = (y * W + x) * 4; d[i] = d[i + 1] = d[i + 2] = v; d[i + 3] = 255; } return d; }
// Text-like content: thin dark strokes on a light card.
const sharp = img((x, y) => ((x >> 1) + (y >> 3)) % 3 === 0 ? 30 : 200);
function blur(src, r) { const o = new Uint8ClampedArray(src.length); for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) { let s = 0, c = 0; for (let d = -r; d <= r; d++) { const xx = Math.min(W - 1, Math.max(0, x + d)); s += src[(y * W + xx) * 4]; c++; } const i = (y * W + x) * 4; o[i] = o[i + 1] = o[i + 2] = s / c; o[i + 3] = 255; } return o; }
test('sharp content clears the server threshold, blurred content does not', () => {
  const s = Q.sharpness(sharp, W, H), b = Q.sharpness(blur(blur(sharp, 6), 6), W, H);
  assert.ok(s >= 60, 'sharp=' + s); assert.ok(b < 60, 'blur=' + b); assert.ok(s > b * 5);
});
test('a flat frame has no detail', () => assert.ok(Q.sharpness(img(() => 128), W, H) < 1));
test('glare: a blown patch is flagged, a normal card is not', () => {
  const glare = img((x, y) => (x > 300 && x < 600 && y > 100 && y < 350) ? 255 : 160);
  assert.ok(Q.hasGlare(glare, W, H)); assert.ok(!Q.hasGlare(img(() => 170), W, H));
});
