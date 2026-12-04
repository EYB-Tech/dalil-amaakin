// Place page: upload a photo. Owner photos need no consent; visitor photos need the consent box.
(() => {
  const $ = (i) => document.getElementById(i), e = api.esc;
  const place = document.currentScript.dataset.place;
  if (!api.token()) return;
  $('photo-form').classList.remove('hidden');
  $('ph-file').onchange = () => { const f = $('ph-file').files[0]; $('ph-name').textContent = f ? f.name : 'لم تُختَر صورة'; };
  $('ph-send').onclick = async () => {
    $('photo-msg').textContent = '';
    const f = $('ph-file').files[0];
    if (!f) { $('photo-msg').textContent = 'اختر صورة أولًا.'; return; }
    if (!$('ph-consent').checked) { $('photo-msg').textContent = 'يجب أن توافق على نشر الصورة أولًا.'; return; }
    const fd = new FormData(); fd.append('photo', f); fd.append('consent', '1');
    try {
      const r = await fetch(`/api/places/${place}/photos`, { method: 'POST', headers: { Accept: 'application/json', Authorization: 'Bearer ' + api.token() }, body: fd });
      const d = await r.json();
      if (!r.ok) throw d;
      $('ph-file').value = ''; $('ph-name').textContent = 'لم تُختَر صورة'; $('ph-consent').checked = false;
      $('photo-msg').textContent = 'تم الإرسال. الصورة تظهر بعد المراجعة.';
    } catch (x) {
      const m = x && (x.message || (x.errors ? Object.values(x.errors).flat().join(' ') : '')) || '';
      $('photo-msg').textContent = /consent/i.test(m) ? 'يجب أن توافق على نشر الصورة أولًا.' : /image|mimes/i.test(m) ? 'يجب أن تكون الصورة JPEG أو PNG أو WebP.' : /max/i.test(m) ? 'الصورة أكبر من 5 ميجا.' : 'تعذّر إرسال الصورة.';
    }
  };
})();
