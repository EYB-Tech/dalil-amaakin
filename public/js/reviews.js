// Place page: post a review (registered users) and report a review (anyone). Reviews wait for the manual queue.
(() => {
  const $ = (i) => document.getElementById(i), e = api.esc;
  const place = document.currentScript.dataset.place;
  const msg = $('review-msg');
  $('rv-send').onclick = async () => {
    msg.textContent = '';
    try {
      await api.call('POST', `/places/${place}/reviews`, { rating: Number($('rv-rating').value), body: $('rv-body').value || null });
      $('rv-body').value = '';
      msg.textContent = 'اتبعت. التقييم بيظهر بعد المراجعة.';
    } catch (x) {
      const m = x.data && (x.data.message || (x.data.errors ? Object.values(x.data.errors).flat().join(' ') : '')) || '';
      msg.textContent = x.status === 401 ? 'سجّل دخولك الأول.' : /already reviewed/i.test(m) ? 'كتبت تقييم للمكان ده قبل كده.' : /Links are not allowed/i.test(m) ? 'الروابط مش مسموحة في التقييمات.' : /blocked words/i.test(m) ? 'التقييم فيه كلمات ممنوعة.' : /own place/i.test(m) ? 'مينفعش تقيّم مكانك.' : 'راجع التقييم: نجوم من 1 لـ 5.';
    }
  };
  $('review-list').addEventListener('click', async (ev) => {
    const b = ev.target.closest('.rv-report'); if (!b) return;
    const reason = prompt('اكتب سبب البلاغ:'); if (!reason) return;
    try { await api.call('POST', `/reviews/${b.dataset.id}/report`, { reason }); msg.textContent = 'اتبعت البلاغ، شكرًا.'; }
    catch (x) { msg.textContent = 'مقدرناش نبعت البلاغ.'; }
  });
})();
