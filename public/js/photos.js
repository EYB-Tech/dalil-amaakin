// Place page: upload a photo. Owner photos need no consent; visitor photos need the consent box.
(() => {
  const $ = (i) => document.getElementById(i), e = api.esc;
  const place = document.currentScript.dataset.place;
  if (!api.token()) return;
  $('photo-form').classList.remove('hidden');
  $('ph-send').onclick = async () => {
    $('photo-msg').textContent = '';
    const f = $('ph-file').files[0];
    if (!f) { $('photo-msg').textContent = 'اختار صورة الأول.'; return; }
    if (!$('ph-consent').checked) { $('photo-msg').textContent = 'لازم توافق إن الصورة تتنشر الأول.'; return; }
    const fd = new FormData(); fd.append('photo', f); fd.append('consent', '1');
    try {
      const r = await fetch(`/api/places/${place}/photos`, { method: 'POST', headers: { Accept: 'application/json', Authorization: 'Bearer ' + api.token() }, body: fd });
      const d = await r.json();
      if (!r.ok) throw d;
      $('ph-file').value = ''; $('ph-consent').checked = false;
      $('photo-msg').textContent = 'اتبعتت. الصورة بتظهر بعد المراجعة.';
    } catch (x) {
      const m = x && (x.message || (x.errors ? Object.values(x.errors).flat().join(' ') : '')) || '';
      $('photo-msg').textContent = /consent/i.test(m) ? 'لازم توافق إن الصورة تتنشر الأول.' : /image|mimes/i.test(m) ? 'الصورة لازم تبقى JPEG أو PNG أو WebP.' : /max/i.test(m) ? 'الصورة أكبر من 5 ميجا.' : 'مقدرناش نبعت الصورة.';
    }
  };
})();
