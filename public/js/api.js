// Tiny API helper. The token lives in sessionStorage (cleared when the tab closes).
window.api = {
  token: () => sessionStorage.getItem('dalil_token'),
  async call(method, path, body) {
    const r = await fetch('/api' + path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(this.token() ? { Authorization: 'Bearer ' + this.token() } : {}) }, body: body ? JSON.stringify(body) : undefined });
    const data = await r.json().catch(() => ({}));
    if (!r.ok) throw Object.assign(new Error(data.message || 'خطأ'), { status: r.status, data });
    return data;
  },
  async login(login, password) { const d = await this.call('POST', '/auth/login', { login, password }); sessionStorage.setItem('dalil_token', d.token); return d.user; },
  logout() { sessionStorage.removeItem('dalil_token'); },
  esc: (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])),
};
