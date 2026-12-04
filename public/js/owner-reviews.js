// Owner screen for reviews: list every review of the place, reply (no delete), report.
(() => {
  const $ = (i) => document.getElementById(i), e = api.esc;
  const id = Number(location.pathname.split('/').pop());
  const STATUS = { pending: 'في المراجعة', published: 'منشور', rejected: 'مرفوض', removed: 'محذوف' };
  const fmtDate = (d) => { const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(d || ''); return m ? `${m[3]}/${m[2]}/${m[1]}` : (d || ''); };
  const row = (r) => `<div class="review" data-id="${r.id}">
    <div><strong class="stars">${'★'.repeat(r.rating)}${'☆'.repeat(5 - r.rating)}</strong> <span class="muted">${e(r.author || 'مستخدم')} · ${fmtDate(r.created_at)} · ${STATUS[r.status] || e(r.status)}</span></div>
    ${r.body ? `<p>${e(r.body)}</p>` : ''}
    <p class="reply ${r.owner_reply ? '' : 'hidden'}"><strong>ردك:</strong> <span class="rtext">${e(r.owner_reply || '')}</span></p>
    <textarea maxlength="1000" placeholder="اكتب ردك">${e(r.owner_reply || '')}</textarea>
    <div class="actions" style="margin:0"><button class="btn primary small save">احفظ الرد</button><button class="btn ghost small rep">إبلاغ</button></div>
  </div>`;
  async function load() {
    const d = await api.call('GET', `/places/${id}/reviews`);
    $('list').innerHTML = d.data.map(row).join('') || '<p class="muted">لا توجد تقييمات لهذا المكان بعد.</p>';
  }
  $('list').addEventListener('click', async (ev) => {
    const box = ev.target.closest('.review'); if (!box) return;
    $('msg').textContent = '';
    if (ev.target.closest('.save')) {
      const reply = box.querySelector('textarea').value.trim();
      if (!reply) { $('msg').textContent = 'اكتب الرد أولًا.'; return; }
      try { await api.call('PUT', `/places/${id}/reviews/${box.dataset.id}/reply`, { reply }); box.querySelector('.rtext').textContent = reply; box.querySelector('.reply').classList.remove('hidden'); $('msg').textContent = 'تم حفظ الرد.'; }
      catch (x) { $('msg').textContent = x.status === 403 ? 'هذا المكان غير مسجّل باسمك.' : 'تعذّر حفظ الرد.'; }
    }
    if (ev.target.closest('.rep')) {
      const reason = prompt('اكتب سبب البلاغ:'); if (!reason) return;
      try { await api.call('POST', `/reviews/${box.dataset.id}/report`, { reason }); $('msg').textContent = 'تم إرسال البلاغ، شكرًا.'; }
      catch (x) { $('msg').textContent = 'تعذّر إرسال البلاغ.'; }
    }
  });
  (async () => {
    try {
      if (!api.token()) { $('gate').textContent = 'سجّل الدخول أولًا من صفحة صاحب المكان.'; $('gate').classList.remove('hidden'); return; }
      const d = await api.call('GET', `/places/${id}`);
      $('name').textContent = 'التقييمات: ' + d.data.name;
      await load(); $('app').classList.remove('hidden');
    } catch (x) { $('gate').textContent = 'حدثت مشكلة. حاول مرة أخرى.'; $('gate').classList.remove('hidden'); }
  })();
})();
