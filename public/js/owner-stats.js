// Owner screen for statistics (gold feature "stats"): the 30-day counters and the search words that led to the place.
(() => {
  const $ = (i) => document.getElementById(i), e = api.esc;
  const id = Number(location.pathname.split('/').pop());
  const LABELS = [['view', 'مشاهدات'], ['call', 'اتصالات'], ['whatsapp', 'واتساب'], ['directions', 'اتجاهات']];
  (async () => {
    try {
      if (!api.token()) { $('gate').textContent = 'سجّل الدخول أولًا من صفحة صاحب المكان.'; $('gate').classList.remove('hidden'); return; }
      const d = await api.call('GET', `/me/places/${id}/stats`);
      const c = d.counters || {};
      $('counters').innerHTML = LABELS.map(([k, l]) => `<span class="stat"><b>${(c[k] && c[k].last_30_days) || 0}</b>${l}</span>`).join('');
      const terms = (d.search_terms && d.search_terms.top) || [];
      $('terms').innerHTML = terms.length
        ? terms.map((t) => `<div class="term"><span>${e(t.term)}</span><b>${t.hits}</b></div>`).join('')
        : '<p class="muted">لا توجد كلمات بحث بعد.</p>';
      $('msg').textContent = d.search_terms && d.search_terms.distinct ? `عدد الكلمات المختلفة: ${d.search_terms.distinct}` : '';
      $('app').classList.remove('hidden');
    } catch (x) {
      const raw = JSON.stringify(x.data || {});
      $('gate').textContent = x.status === 403 && /gold feature/i.test(raw)
        ? 'الإحصائيات ميزة للباقة الذهبية.'
        : x.status === 403 ? 'هذا المكان غير مسجّل باسمك.' : 'حدثت مشكلة. حاول مرة أخرى.';
      $('gate').classList.remove('hidden');
    }
  })();
})();
