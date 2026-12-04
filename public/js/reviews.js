// Place page: post a review (registered users) and report a review (anyone). Reviews wait for the manual queue.
(() => {
  const $ = (i) => document.getElementById(i), e = api.esc;
  const place = document.currentScript.dataset.place;
  const msg = $('review-msg');
  const STATUS = { pending: 'في المراجعة', published: 'منشور', rejected: 'مرفوض', removed: 'محذوف' };
  $('rv-send').onclick = async () => {
    msg.textContent = '';
    try {
      await api.call('POST', `/places/${place}/reviews`, { rating: Number($('rv-rating').value), body: $('rv-body').value || null });
      $('rv-body').value = '';
      msg.textContent = 'تم الإرسال. يظهر التقييم بعد المراجعة.';
    } catch (x) {
      const m = x.data && (x.data.message || (x.data.errors ? Object.values(x.data.errors).flat().join(' ') : '')) || '';
      msg.textContent = x.status === 401 ? 'سجّل دخولك أولًا.' : /already reviewed/i.test(m) ? 'لقد كتبت تقييمًا لهذا المكان من قبل.' : /Links are not allowed/i.test(m) ? 'الروابط غير مسموحة في التقييمات.' : /blocked words/i.test(m) ? 'التقييم يحتوي على كلمات ممنوعة.' : /own place/i.test(m) ? 'لا يمكنك تقييم مكانك.' : 'راجع التقييم: نجوم من 1 إلى 5.';
    }
  };
  $('review-list').addEventListener('click', async (ev) => {
    const b = ev.target.closest('.rv-report'); if (!b) return;
    const reason = prompt('اكتب سبب البلاغ:'); if (!reason) return;
    try { await api.call('POST', `/reviews/${b.dataset.id}/report`, { reason }); msg.textContent = 'تم إرسال البلاغ، شكرًا.'; }
    catch (x) { msg.textContent = 'تعذّر إرسال البلاغ.'; }
  });
  // Logged-in users with a review see their review and its status instead of the form.
  (async () => {
    if (!api.token()) { $('review-login').classList.remove('hidden'); return; }
    let mine = null;
    try { mine = (await api.call('GET', `/places/${place}/reviews/mine`)).review; } catch (x) { /* fall through to the form */ }
    if (mine) {
      // A published review already shows in the list; remove that duplicate so the count matches what is visible.
      if (mine.status === 'published') { const li = document.querySelector(`.rv-report[data-id="${mine.id}"]`); if (li) li.closest('.review').remove(); }
      $('review-form').outerHTML = `<div class="review"><strong class="stars">${'★'.repeat(mine.rating)}${'☆'.repeat(5 - mine.rating)}</strong> <span class="muted">تقييمك · ${STATUS[mine.status] || e(mine.status)}</span>${mine.body ? `<p>${e(mine.body)}</p>` : ''}${mine.status === 'pending' ? '<p class="meta">سيظهر بعد المراجعة.</p>' : ''}</div>`;
    } else $('review-form').classList.remove('hidden');
  })();
})();
