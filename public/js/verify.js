// KYC capture. Camera only (no file input anywhere). Each frame is drawn on a canvas, checked on the device
// (sharpness, glare, size) and sent as a JSON data URL. Nothing here stores or sends the visitor's location.
(() => {
  const $ = (i) => document.getElementById(i), Q = window.CaptureQuality;
  const placeId = Number(location.pathname.split('/').pop());
  const LABELS = {
    id_front: ['وجه البطاقة', 'ضَع البطاقة داخل الإطار بحيث تكون البيانات كلها واضحة.'],
    id_back: ['ظهر البطاقة', 'اقلب البطاقة وصوّر الظهر.'],
    selfie: ['سيلفي', 'وجهك بالكامل واضح والإضاءة جيدة، بدون نظارة شمس.'],
    tax_card: ['البطاقة الضريبية', 'الصفحة كلها داخل الإطار.'],
    commercial_register: ['السجل التجاري', 'الصفحة كلها داخل الإطار.'],
  };
  const ORDER = { basic: ['id_front', 'id_back', 'selfie'], verified: ['id_front', 'id_back', 'selfie', 'tax_card', 'commercial_register'] };
  let cfg, consentVersion, tier = 'basic', sub, queue = [], idx = 0, stream = null, facing = 'environment', timer = null, shot = null;
  const show = (id) => ['s-start', 's-cap', 's-form', 's-done', 'gate'].forEach((s) => $(s).classList.toggle('hidden', s !== id));
  const gate = (msg) => { show('gate'); $('gate').textContent = msg; };

  function stopCam() { clearInterval(timer); if (stream) stream.getTracks().forEach((t) => t.stop()); stream = null; }
  addEventListener('pagehide', stopCam);

  async function init() {
    if (!api.token()) return gate('سجّل الدخول أولًا من صفحة صاحب المكان.');
    try { $('name').textContent = 'توثيق: ' + (await (await fetch('/api/places/' + placeId)).json()).data.name; } catch (e) {}
    try { const c = await api.call('GET', '/kyc/submissions/consent'); cfg = c.capture; consentVersion = c.version; $('consent-text').textContent = c.text; show('s-start'); }
    catch (x) { gate(x.status === 503 ? 'التوثيق غير متاح بعد. سيفتح عند اعتماد نص الموافقة.' : x.status === 401 || x.status === 403 ? 'سجّل دخول بحساب صاحب مكان.' : 'حدثت مشكلة. حاول مرة أخرى.'); }
  }
  $('consent').onchange = () => { $('start').disabled = !$('consent').checked; };
  $('start').onclick = async () => {
    tier = document.querySelector('input[name=tier]:checked').value; $('start').disabled = true;
    try { sub = await api.call('POST', '/kyc/submissions', { place_id: placeId, tier, consent: true, consent_version: consentVersion }); queue = ORDER[tier]; idx = 0; await step(); }
    catch (x) { $('start').disabled = false; $('start-msg').textContent = x.status === 409 ? 'لديك طلب توثيق مفتوح لهذا المكان.' : x.status === 403 || x.status === 404 ? 'هذا المكان غير مسجّل باسمك.' : x.status === 422 ? 'نص الموافقة تغيّر. حدّث الصفحة.' : 'حدثت مشكلة.'; }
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
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { $('live').textContent = 'هذا المتصفح لا يدعم الكاميرا. افتح الصفحة من هاتف حديث.'; return; }
    try { stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: facing, width: { ideal: 1600 }, height: { ideal: 1200 } }, audio: false }); }
    catch (e) { $('live').className = 'live bad'; $('live').textContent = 'نحتاج إذن الكاميرا. فعّله من إعدادات المتصفح وحدّث الصفحة.'; return; }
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
    if (Math.min(m.w, m.h) < cfg.min_height || Math.max(m.w, m.h) < cfg.min_width) return ['bad', 'الصورة صغيرة. اقترب أكثر أو استخدم كاميرا أخرى.'];
    if (m.glare) return ['bad', 'يوجد وهج على المستند. مِل قليلًا بعيدًا عن الضوء المباشر.'];
    if (m.sharp < cfg.min_sharpness) return ['bad', 'الصورة غير واضحة. ثبّت يدك واقترب قليلًا.'];
    return ['ok', 'الصورة واضحة. يمكنك التصوير الآن.'];
  }
  function measureLive() { const g = grab(); if (!g) return; const [cls, msg] = verdict(measure(g)); $('live').className = 'live ' + cls; $('live').textContent = msg; $('shoot').disabled = cls !== 'ok'; }

  $('shoot').onclick = () => {
    const g = grab(); if (!g) return; const m = measure(g), [cls, msg] = verdict(m);
    if (cls !== 'ok') { $('cap-msg').textContent = msg; return; }
    const url = g.c.toDataURL('image/jpeg', 0.85), b64 = url.slice(url.indexOf(',') + 1);
    const bytes = Math.floor(b64.length * 3 / 4) - (b64.endsWith('==') ? 2 : b64.endsWith('=') ? 1 : 0);
    if (bytes > cfg.max_bytes) { $('cap-msg').textContent = 'حجم الصورة كبير. اقترب من المستند وحاول مرة أخرى.'; return; }
    shot = { url, meta: { width: m.w, height: m.h, bytes, sharpness: m.sharp, glare: m.glare } };
    clearInterval(timer); $('preview').src = url; $('preview').classList.remove('hidden'); $('video').classList.add('hidden');
    $('cap-actions').classList.add('hidden'); $('rev-actions').classList.remove('hidden'); $('cap-msg').textContent = '';
  };
  $('retake').onclick = () => { shot = null; openCam(); };
  $('keep').onclick = async () => {
    $('keep').disabled = true; $('cap-msg').textContent = 'يجري رفع الصورة...';
    try { sub = await api.call('POST', `/kyc/submissions/${sub.id}/files`, { kind: queue[idx], image: shot.url, capture_meta: shot.meta }); idx++; $('keep').disabled = false; await step(); }
    catch (x) {
      $('keep').disabled = false; const e = x.data && x.data.errors;
      $('cap-msg').textContent = x.status === 429 ? 'محاولات كثيرة. انتظر دقيقة.' : e && e.image ? 'رُفضت الصورة (' + (/blurry/.test(e.image[0]) ? 'غير واضحة' : /glare/.test(e.image[0]) ? 'انعكاس ضوء' : /two different/.test(e.image[0]) ? 'الصورة نفسها لمستندين' : 'غير مطابقة للشروط') + '). صوّر مرة أخرى.' : 'حدثت مشكلة في الرفع. حاول مرة أخرى.';
      if (e) { shot = null; }
    }
  };

  $('send').onclick = async () => {
    const body = { owner_id_number: $('f-id').value.trim(), owner_name_on_id: $('f-name').value.trim() };
    if (tier === 'verified') Object.assign(body, { register_no: $('f-reg').value.trim(), tax_no: $('f-tax').value.trim(), business_name_on_register: $('f-bname').value.trim() });
    $('send').disabled = true;
    try { await api.call('POST', `/kyc/submissions/${sub.id}/submit`, body); show('s-done'); }
    catch (x) { $('send').disabled = false; const e = (x.data && x.data.errors) || {}; $('form-msg').textContent = e.owner_id_number ? 'رقم البطاقة يجب أن يتكون من 14 رقمًا.' : x.status === 422 ? 'راجع البيانات. كل الخانات مطلوبة.' : 'حدثت مشكلة.'; }
  };
  init();
})();
