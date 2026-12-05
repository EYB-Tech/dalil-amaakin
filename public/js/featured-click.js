// Counts a tap on a «مميز» card. Sends only the place id. Nothing about the visitor is stored.
document.addEventListener('click', (ev) => {
  const el = ev.target.closest('[data-fc]');
  if (!el) return;
  try { navigator.sendBeacon('/api/places/' + el.dataset.fc + '/featured-click', new Blob(['{}'], { type: 'application/json' })); } catch (x) {}
});
