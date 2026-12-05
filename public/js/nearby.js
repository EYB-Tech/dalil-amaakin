(() => {
  const $ = (id) => document.getElementById(id);
  const fallback = $('fallback'), status = $('status'), results = $('results');
  let cat = '';

  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const km = (m) => (m < 1000 ? `${m} م` : `${(m / 1000).toFixed(1).replace('.', '٫')} كم`);

  // Fallback is shown at once, never a dead screen.
  function showFallback(why) {
    $('fb-why').textContent = why;
    fallback.classList.remove('hidden');
    results.innerHTML = '';
    status.classList.add('hidden');
  }

  function render(data, accuracy) {
    fallback.classList.add('hidden');
    status.classList.add('hidden');
    if (data.accuracy_warning) {
      status.textContent = `دقة الموقع ضعيفة (حوالي ${Math.round(accuracy)} متر). إذا كانت النتائج غير دقيقة، اختر منطقتك.`;
      status.classList.remove('hidden');
    }
    if (data.outside_coverage) return showFallback('موقعك خارج نطاق المحافظة المتاحة حاليًا. اختر منطقة من المتاح.');
    if (!data.places.length) {
      results.innerHTML = `<div class="notice">${$('open').checked ? 'لا توجد أماكن مفتوحة قريبة منك الآن. حاول إزالة عامل التصفية أو اختيار منطقة.' : 'لا توجد أماكن قريبة منك في هذه الدائرة. حاول اختيار منطقة.'}</div>`;
      fallback.classList.remove('hidden');
      return;
    }
    const card = (p, ad) => `
      <div class="card"><div><h3><a href="/places/${p.id}"${ad ? ` data-fc="${p.id}"` : ''}>${esc(p.name)}</a>${ad ? '<span class="tag ad">مميز</span>' : ''}${p.verified ? verifiedBadge(p.badge) : ''}${p.open_now === true ? '<span class="tag">مفتوح</span>' : p.open_now === false ? '<span class="tag closed">مغلق</span>' : ''}</h3>
      <div class="meta">${esc(p.address_text || '')}</div></div>
      <div style="display:flex;gap:8px;align-items:center"><span class="dist">${km(p.distance_m)}</span>
      <a class="btn ghost small" href="https://www.openstreetmap.org/?mlat=${p.latitude}&mlon=${p.longitude}#map=18/${p.latitude}/${p.longitude}" rel="noopener">خريطة</a></div></div>`;
    const ad = (data.featured || []).map((p) => card(p, true)).join('');
    results.innerHTML = (ad ? `<div class="featured-strip"><div class="meta">مميز: مساحة إعلانية، ولا تغيّر ترتيب النتائج أدناه.</div>${ad}</div>` : '') + data.places.map((p) => card(p, false)).join('');
  }

  async function search(pos) {
    const { latitude, longitude, accuracy } = pos.coords;
    status.textContent = 'يجري البحث عن الأماكن القريبة...';
    status.classList.remove('hidden');
    try {
      // Coordinates go in the request for this one query. They are not saved in the page, storage or any cookie.
      const q = new URLSearchParams({ lat: latitude, lng: longitude, accuracy });
      if (cat) q.set('category', cat);
      if ($('open').checked) q.set('open_now', '1');
      const r = await fetch('/api/places/nearby?' + q, { headers: { Accept: 'application/json' }, cache: 'no-store' });
      if (!r.ok) throw new Error('bad');
      render(await r.json(), accuracy);
    } catch (e) {
      showFallback('حدثت مشكلة في البحث. اختر منطقتك.');
    }
  }

  function locate() {
    if (!navigator.geolocation) return showFallback('متصفحك لا يدعم تحديد الموقع.');
    status.textContent = 'يجري تحديد موقعك...';
    status.classList.remove('hidden');
    navigator.geolocation.getCurrentPosition(search, (err) => {
      showFallback(err.code === 1 ? 'لا يوجد إذن للموقع. اختر منطقتك لعرض الأماكن فورًا.' : 'تعذّر تحديد موقعك. اختر منطقتك.');
    }, { enableHighAccuracy: true, timeout: 8000, maximumAge: 0 });
  }

  $('go').addEventListener('click', locate);
  $('cats').addEventListener('click', (e) => {
    const b = e.target.closest('[data-cat]');
    if (!b) return;
    cat = b.dataset.cat;
    document.querySelectorAll('#cats .chip').forEach((c) => c.classList.toggle('on', c === b));
  });

  // If the permission is already denied, skip the button and show the fallback immediately.
  if (navigator.permissions && navigator.permissions.query) {
    navigator.permissions.query({ name: 'geolocation' }).then((p) => {
      if (p.state === 'denied') showFallback('إذن الموقع محظور في المتصفح. اختر منطقتك.');
      if (p.state === 'granted') locate();
    }).catch(() => {});
  }
})();
