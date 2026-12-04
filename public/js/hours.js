// Owner screen for working hours. ISO weekdays (1 = Monday ... 7 = Sunday), shown Saturday first like the Egyptian week.
(() => {
  const $ = (i) => document.getElementById(i), e = api.esc;
  const id = Number(location.pathname.split('/').pop());
  const DAYS = [[6, 'السبت'], [7, 'الأحد'], [1, 'الاثنين'], [2, 'الثلاثاء'], [3, 'الأربعاء'], [4, 'الخميس'], [5, 'الجمعة']];
  const slotHtml = (s) => `<div class="slot"><span>من</span><input type="time" class="o" value="${e(s.open)}"><span>إلى</span><input type="time" class="c" value="${e(s.close)}"><button type="button" class="btn ghost small rm">إزالة</button></div>`;
  function day(d, n, slots) {
    return `<div class="dayrow" data-day="${d}"><strong>${n}</strong><div class="slots">${slots.map(slotHtml).join('')}<div><button type="button" class="btn ghost small add">أضف فترة</button><span class="meta closed-note"></span></div></div></div>`;
  }
  function note(row) { const n = row.querySelectorAll('.slot').length; row.querySelector('.closed-note').textContent = n ? '' : ' مغلق'; row.querySelector('.add').disabled = n >= 2; }
  // Dates are typed Arabic-style day/month/year; stored and sent as Y-m-d.
  const fmtDate = (d) => { const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(d || ''); return m ? `${m[3]}/${m[2]}/${m[1]}` : (d || ''); };
  const parseDate = (v) => { const m = /^(\d{1,2})\/(\d{1,2})\/(\d{4})$/.exec((v || '').trim()); if (!m) return null; const dt = new Date(Date.UTC(+m[3], +m[2] - 1, +m[1])); return dt.getUTCFullYear() === +m[3] && dt.getUTCMonth() === +m[2] - 1 && dt.getUTCDate() === +m[1] ? `${m[3]}-${m[2].padStart(2, '0')}-${m[1].padStart(2, '0')}` : null; };
  const excHtml = (x) => `<div class="excrow"><input class="d" inputmode="numeric" placeholder="يوم/شهر/سنة" maxlength="10" value="${e(fmtDate(x.date))}"><label style="margin:0"><input type="checkbox" class="cl" ${x.closed ? 'checked' : ''} style="width:auto"> مغلق</label><input type="time" class="o" value="${e(x.open || '')}"><input type="time" class="c" value="${e(x.close || '')}"><input class="n" placeholder="ملاحظة" maxlength="100" value="${e(x.note || '')}"><button type="button" class="btn ghost small rmx">إزالة</button></div>`;

  function render(h) {
    $('days').innerHTML = DAYS.map(([d, n]) => day(d, n, (h.weekly[d] || []))).join('');
    document.querySelectorAll('.dayrow').forEach(note);
    $('exc').innerHTML = h.exceptions.map(excHtml).join('');
  }
  $('days').addEventListener('click', (ev) => {
    const row = ev.target.closest('.dayrow'); if (!row) return;
    if (ev.target.closest('.add')) row.querySelector('.add').parentNode.insertAdjacentHTML('beforebegin', slotHtml({ open: '09:00', close: '17:00' }));
    if (ev.target.closest('.rm')) ev.target.closest('.slot').remove();
    note(row);
  });
  $('add-exc').onclick = () => $('exc').insertAdjacentHTML('beforeend', excHtml({ date: '', closed: true }));
  $('exc').addEventListener('click', (ev) => { if (ev.target.closest('.rmx')) ev.target.closest('.excrow').remove(); });

  $('save').onclick = async () => {
    const weekly = {};
    document.querySelectorAll('.dayrow').forEach((r) => {
      const s = [...r.querySelectorAll('.slot')].map((x) => ({ open: x.querySelector('.o').value, close: x.querySelector('.c').value }));
      if (s.length) weekly[r.dataset.day] = s;
    });
    let badDate = false;
    const exceptions = [...document.querySelectorAll('.excrow')].map((x) => {
      const d = parseDate(x.querySelector('.d').value);
      if (!d) { badDate = true; x.querySelector('.d').classList.add('bad'); } else x.querySelector('.d').classList.remove('bad');
      return { date: d || '', closed: x.querySelector('.cl').checked, open: x.querySelector('.o').value || null, close: x.querySelector('.c').value || null, note: x.querySelector('.n').value || null };
    });
    if (badDate) { $('msg').textContent = 'اكتب تاريخ كل يوم خاص يوم/شهر/سنة (مثل 25/12/2026).'; return; }
    $('save').disabled = true; $('msg').textContent = '';
    try { const d = await api.call('PUT', `/places/${id}/hours`, { weekly, exceptions }); render(d); $('msg').textContent = d.status ? (d.status.open ? 'تم الحفظ. المكان مفتوح الآن.' : 'تم الحفظ. المكان مغلق الآن.') : 'تم الحفظ. لا توجد مواعيد، لذلك لن تظهر حالة للمكان.'; }
    catch (x) {
      const m = x.data && x.data.errors ? Object.values(x.data.errors).flat().join(' ') : '';
      $('msg').textContent = x.status === 403 ? 'هذا المكان غير مسجّل باسمك.' : /overlap/i.test(m) ? 'توجد فترتان متداخلتان. راجع المواعيد (الفترة التي تتجاوز منتصف الليل تُحسب لليوم التالي).' : /more than two/i.test(m) ? 'الحد الأقصى فترتان في اليوم.' : /same time/i.test(m) ? 'لا يمكن أن يتطابق وقت الفتح مع وقت الإغلاق.' : 'راجع الخانات. لكل فترة وقت فتح ووقت إغلاق، ولكل يوم خاص تاريخ.';
    } finally { $('save').disabled = false; }
  };

  (async () => {
    if (!api.token()) { $('gate').textContent = 'سجّل الدخول أولًا من صفحة صاحب المكان.'; $('gate').classList.remove('hidden'); return; }
    try {
      const d = (await api.call('GET', '/places/' + id)).data; $('name').textContent = 'مواعيد العمل: ' + d.name;
      render(d.hours); $('app').classList.remove('hidden');
    } catch (x) { $('gate').textContent = 'حدثت مشكلة. حاول مرة أخرى.'; $('gate').classList.remove('hidden'); }
  })();
})();
