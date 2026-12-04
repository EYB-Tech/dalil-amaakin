// KYC capture. Camera only (no file input anywhere). Each frame is drawn on a canvas, checked on the device
// (sharpness, glare, size) and sent as a JSON data URL. Nothing here stores or sends the visitor's location.
(() => {
  const $ = (i) => document.getElementById(i), Q = window.CaptureQuality;
  const placeId = Number(location.pathname.split('/').pop());
  const LABELS = {
    id_front: ['وش البطاقة', 'حط البطاقة جوّه الإطار والكلام كله واضح.'],
    id_back: ['ضهر البطاقة', 'اقلب البطاقة وصوّر الضهر.'],
    selfie: ['سيلفي', 'وشك كله ظاهر وإضاءة كويسة، من غير نضارة شمس.'],
    tax_card: ['البطاقة الضريبية', 'الصفحة كلها جوّه الإطار.'],
    commercial_register: ['السجل التجاري', 'الصفحة كلها جوّه الإطار.'],
  };
  const ORDER = { basic: ['id_front', 'id_back', 'selfie'], verified: ['id_front', 'id_back', 'selfie', 'tax_card', 'commercial_register'] };
  let cfg, consentVersion, tier = 'basic', sub, queue = [], idx = 0, stream = null, facing = 'environment', timer = null, shot = null;
  const show = (id) => ['s-start', 's-cap', 's-form', 's-done', 'gate'].forEach((s) => $(s).classList.toggle('hidden', s !== id));
  const gate = (msg) => { show('gate'); $('gate').textContent = msg; };

  function stopCam() { clearInterval(timer); if (stream) stream.getTracks().forEach((t) => t.stop()); stream = null; }
  addEventListener('pagehide', stopCam);

  async function init() {
    if (!api.token()) return gate('سجّل دخول الأول من صفحة صاحب المكان.');
    try { $('name').textContent = 'توثيق: ' + (await (await fetch('/api/places/' + placeId)).json()).data.name; } catch (e) {}
    try { const c = await api.call('GET', '/kyc/submissions/consent'); cfg = c.capture; consentVersion = c.version; $('consent-text').textContent = c.text; show('s-start'); }
    catch (x) { gate(x.status === 503 ? 'التوثيق غير متاح بعد. سيفتح عند اعتماد نص الموافقة.' : x.status === 401 || x.status === 403 ? 'سجّل دخول بحساب صاحب مكان.' : 'حدثت مشكلة. حاول مرة أخرى.'); }
  }
  $('consent').onchange = () => { $('start').disabled = !$('consent').checked; };
  $('start').onclick = async () => {
    tier = document.querySelector('input[name=tier]:checked').value; $('start').disabled = true;
    try { sub = await api.call('POST', '/kyc/submissions', { place_id: placeId, tier, consent: true, consent_version: consentVersion }); queue = ORDER[tier]; idx = 0; await step(); }
    catch (x) { $('start').disabled = false; $('start-msg').textContent = x.status === 409 ? 'عندك طلب توثيق مفتوح للمكان ده.' : x.status === 403 || x.status === 404 ? 'المكان ده مش مسجّل باسمك.' : x.status === 422 ? 'نص الموافقة اتحدّث. حدّث الصفحة.' : 'حصلت مشكلة.'; }
  };

  async function step() {
    if (idx >= queue.length) { stopCam(); $('f-biz').classList.toggle('hidden', tier !== 'verified'); return show('s-form'); }
    const k = queue[idx]; show('s-cap'); shot = null;
    $('progress').textContent = `الخطوة ${idx + 1} من ${queue.length}`; $('cap-title').textContent = LABELS[k][0]; $('cap-hint').textContent = LABELS[k][1];
    $('cam').classList.toggle('selfie', k === 'selfie'); facing = k === 'selfie' ? 'user' : 'environment'; $('cap-msg').textContent = '';
    await openCam();
  }
  async function openCam() {
    stopCam(); $('preview').classList.add('hidden'); $('video').classList.remove('hidden'); $('rev-actions').classList.add('hidden'); $('cap-actions').classList.remove('hidden'); $('shoot').disabled = true;
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { $('live').textContent = 'المتصفح ده مش بيدعم الكاميرا. افتح الصفحة من موبايل حديث.'; return; }
    try { stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: facing, width: { ideal: 1600 }, height: { ideal: 1200 } }, audio: false }); }
    catch (e) { $('live').className = 'live bad'; $('live').textContent = 'محتاجين إذن الكاميرا. فعّله من إعدادات المتصفح وحدّث الصفحة.'; return; }
    $('video').srcObject = stream; await $('video').play().catch(() => {});
    clearInterval(timer); timer = setInterval(measureLive, 450);
  }
  $('flip').onclick = () => { facing = facing === 'user' ? 'environment' : 'user'; openCam(); };

  // Draw the current frame at its real resolution, capped at 1600 on the long side (the server cap is bytes, not pixels).
  function grab() {
    const v = $('video'), vw = v.videoWidth, vh = v.videoHeight; if (!vw) return null;
    const s = Math.min(1, 1600 / Math.max(vw, vh)), c = $('work'); c.width = Math.round(vw * s); c.height = Math.round(vh * s);
    const x = c.getContext('2d', { willReadFrequently: true }); x.drawImage(v, 0, 0, c.width, c.height); return { c, x };
  }
  function measure(g) {
    const d = g.x.getImageData(0, 0, g.c.width, g.c.height).data, w = g.c.width, h = g.c.height;
    return { w, h, sharp: Q.sharpness(d, w, h), glare: queue[idx] !== 'selfie' && Q.hasGlare(d, w, h) };
  }
  function verdict(m) {
    if (Math.min(m.w, m.h) < cfg.min_height || Math.max(m.w, m.h) < cfg.min_width) return ['bad', 'الصورة صغيرة. قرّب أو جرّب كاميرا تانية.'];
    if (m.glare) return ['bad', 'في لمعة على المستند. ميّل شوية بعيد عن النور المباشر.'];
    if (m.sharp < cfg.min_sharpness) return ['bad', 'الصورة مش واضحة. ثبّت إيدك وقرّب شوية.'];
    return ['ok', 'الصورة واضحة. تقدر تصوّر.'];
  }
  function measureLive() { const g = grab(); if (!g) return; const [cls, msg] = verdict(measure(g)); $('live').className = 'live ' + cls; $('live').textContent = msg; $('shoot').disabled = cls !== 'ok'; }

  $('shoot').onclick = () => {
    const g = grab(); if (!g) return; const m = measure(g), [cls, msg] = verdict(m);
    if (cls !== 'ok') { $('cap-msg').textContent = msg; return; }
    const url = g.c.toDataURL('image/jpeg', 0.85), b64 = url.slice(url.indexOf(',') + 1);
    const bytes = Math.floor(b64.length * 3 / 4) - (b64.endsWith('==') ? 2 : b64.endsWith('=') ? 1 : 0);
    if (bytes > cfg.max_bytes) { $('cap-msg').textContent = 'الصورة تقيلة. قرّب من المستند وجرّب تاني.'; return; }
    shot = { url, meta: { width: m.w, height: m.h, bytes, sharpness: m.sharp, glare: m.glare } };
    clearInterval(timer); $('preview').src = url; $('preview').classList.remove('hidden'); $('video').classList.add('hidden');
    $('cap-actions').classList.add('hidden'); $('rev-actions').classList.remove('hidden'); $('cap-msg').textContent = '';
  };
  $('retake').onclick = () => { shot = null; openCam(); };
  $('keep').onclick = async () => {
    $('keep').disabled = true; $('cap-msg').textContent = 'بنرفع الصورة...';
    try { sub = await api.call('POST', `/kyc/submissions/${sub.id}/files`, { kind: queue[idx], image: shot.url, capture_meta: shot.meta }); idx++; $('keep').disabled = false; await step(); }
    catch (x) {
      $('keep').disabled = false; const e = x.data && x.data.errors;
      $('cap-msg').textContent = x.status === 429 ? 'محاولات كتير. استنى دقيقة.' : e && e.image ? 'الصورة اترفضت (' + (/blurry/.test(e.image[0]) ? 'مش واضحة' : /glare/.test(e.image[0]) ? 'لمعة' : /two different/.test(e.image[0]) ? 'نفس الصورة لمستندين' : 'مش مطابقة للشروط') + '). صوّر تاني.' : 'حصلت مشكلة في الرفع. جرّب تاني.';
      if (e) { shot = null; }
    }
  };

  $('send').onclick = async () => {
    const body = { owner_id_number: $('f-id').value.trim(), owner_name_on_id: $('f-name').value.trim() };
    if (tier === 'verified') Object.assign(body, { register_no: $('f-reg').value.trim(), tax_no: $('f-tax').value.trim(), business_name_on_register: $('f-bname').value.trim() });
    $('send').disabled = true;
    try { await api.call('POST', `/kyc/submissions/${sub.id}/submit`, body); show('s-done'); }
    catch (x) { $('send').disabled = false; const e = (x.data && x.data.errors) || {}; $('form-msg').textContent = e.owner_id_number ? 'رقم البطاقة لازم 14 رقم.' : x.status === 422 ? 'راجع البيانات. كل الخانات مطلوبة.' : 'حصلت مشكلة.'; }
  };
  init();
})();
