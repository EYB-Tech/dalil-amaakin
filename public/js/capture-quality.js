// On-device capture checks. Pure functions over RGBA pixels so they run in the browser and in node tests.
// The server re-checks size, dimensions and the reported sharpness number; it cannot see the camera feed.
(function (root) {
  // Box-downscale to at most `maxW` wide, return luma (0..255) as Float32Array.
  function luma(rgba, w, h, maxW) {
    const step = Math.max(1, Math.round(w / (maxW || 640)));
    const ow = Math.floor(w / step), oh = Math.floor(h / step), out = new Float32Array(ow * oh);
    for (let y = 0; y < oh; y++) for (let x = 0; x < ow; x++) {
      let s = 0;
      for (let dy = 0; dy < step; dy++) for (let dx = 0; dx < step; dx++) {
        const i = ((y * step + dy) * w + (x * step + dx)) * 4;
        s += 0.299 * rgba[i] + 0.587 * rgba[i + 1] + 0.114 * rgba[i + 2];
      }
      out[y * ow + x] = s / (step * step);
    }
    return { g: out, w: ow, h: oh };
  }
  // Variance of the 4-neighbour Laplacian on the downscaled luma. Higher is sharper.
  function sharpness(rgba, w, h) {
    const { g, w: gw, h: gh } = luma(rgba, w, h, 640);
    if (gw < 3 || gh < 3) return 0;
    let n = 0, sum = 0, sum2 = 0;
    for (let y = 1; y < gh - 1; y++) for (let x = 1; x < gw - 1; x++) {
      const i = y * gw + x, l = g[i - 1] + g[i + 1] + g[i - gw] + g[i + gw] - 4 * g[i];
      sum += l; sum2 += l * l; n++;
    }
    const mean = sum / n;
    return Math.round((sum2 / n - mean * mean) * 100) / 100;
  }
  // Share of near-white pixels (all channels >= 248). A flash or window reflection on a card shows up as a blown patch.
  function glareRatio(rgba, w, h) {
    const step = Math.max(1, Math.round(w / 320));
    let hot = 0, n = 0;
    for (let y = 0; y < h; y += step) for (let x = 0; x < w; x += step) {
      const i = (y * w + x) * 4;
      if (rgba[i] >= 248 && rgba[i + 1] >= 248 && rgba[i + 2] >= 248) hot++;
      n++;
    }
    return n ? hot / n : 0;
  }
  const GLARE_LIMIT = 0.06;
  const api = { sharpness, glareRatio, hasGlare: (r, w, h) => glareRatio(r, w, h) > GLARE_LIMIT, GLARE_LIMIT };
  if (typeof module !== 'undefined' && module.exports) module.exports = api; else root.CaptureQuality = api;
})(typeof window !== 'undefined' ? window : globalThis);
