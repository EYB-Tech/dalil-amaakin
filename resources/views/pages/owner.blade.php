@extends('layouts.app')
@section('title', 'صاحب مكان - دليل الأماكن')
@section('content')
@push('head')<style>#mine .card,#found .card{flex-direction:column;align-items:stretch}.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:8px}.stat{display:flex;flex-direction:column;align-items:center;justify-content:center;white-space:nowrap;border:1px solid var(--line);background:var(--bg);border-radius:12px;padding:6px 4px;margin:0}.stat b{font-size:18px}#mine .actions,#found .actions{display:grid;grid-template-columns:repeat(4,1fr);gap:8px}#mine .actions .btn,#found .actions .btn{justify-content:center;text-align:center;white-space:nowrap;padding-inline:4px}@media(max-width:640px){.stats,#mine .actions,#found .actions{grid-template-columns:repeat(2,1fr)}}</style>@endpush
<h1>لصاحب مكان</h1>
<section class="panel" id="auth">
    <label>البريد الإلكتروني أو رقم الهاتف</label><input id="login" autocomplete="username" dir="ltr">
    <label>كلمة المرور</label><input id="password" type="password" autocomplete="current-password" dir="ltr">
    <div class="actions"><button class="btn primary" id="do-login">دخول</button></div>
    <p class="meta" id="auth-msg"></p>
</section>
<div id="app" class="hidden">
    <section class="panel"><h2 style="margin-top:0">أماكني</h2><div id="mine"></div></section>
    <section class="panel hidden" id="inv-panel"><h2 style="margin-top:0">فواتيري</h2><div id="inv"></div></section>
    <section class="panel hidden" id="sub-panel"><h2 style="margin-top:0">اشتراك مميز</h2>
        <p class="meta" style="margin-top:0">اطلب اشتراك «مميز» لمكانك. إن كان معك كود خصم اكتبه هنا. الإدارة تراجع الطلب وتصدر الفاتورة، ولا يتغير شيء قبل ذلك.</p>
        <label>المكان</label><select id="sub-place"></select>
        <label>كود الخصم (اختياري)</label><input id="sub-code" dir="ltr" maxlength="40" autocomplete="off">
        <div class="actions"><button class="btn primary" id="sub-send">إرسال الطلب</button></div><p class="meta" id="sub-msg"></p>
        <div id="sub-list"></div></section>
    <section class="panel"><h2 style="margin-top:0">هذا مكاني</h2>
        <p class="meta" style="margin-top:0">ابحث عن اسم مكانك. بعد طلب الملكية، سيتصل المراجع بالرقم المنشور للمكان للتأكيد قبل الاعتماد.</p>
        <input id="q" placeholder="اسم المكان"><div id="found" style="margin-top:10px"></div></section>
    <div class="actions"><button class="btn ghost small" id="logout">خروج</button></div>
</div>
@endsection
@push('scripts')
<script src="/js/api.js"></script>
<script>
const $=(i)=>document.getElementById(i),e=api.esc;
async function load(){
  try{const d=await api.call('GET','/me/places');$('auth').classList.add('hidden');$('app').classList.remove('hidden');
    $('mine').innerHTML=(d.places.map(p=>`<div class="card"><div><h3>${e(p.name)}</h3><div class="meta">${p.location_status==='pinned'?'الموقع مثبّت':p.location_status==='needs_review'?'الموقع في المراجعة':'الموقع غير مثبّت بعد'}</div>${p.featured&&p.featured.active?`<div class="meta">مميز حتى ${new Date(p.featured.ends_at).toLocaleDateString('en-GB')}${p.featured.renewal_due?'. تنتهي المدة قريبًا، تواصل مع الإدارة للتجديد.':''}</div>`:''}${p.featured_stats&&p.featured_stats.impressions>0?`<div class="meta">إعلان «مميز» آخر 30 يومًا: ظهر ${p.featured_stats.impressions} مرة، ونُقر عليه ${p.featured_stats.clicks} مرة${p.featured_stats.ctr_percent!==null?' ('+p.featured_stats.ctr_percent+'%)':''}.</div>`:''}${p.gold_renewal_due?'<div class="meta">توثيق الذهبي يقترب من الانتهاء، ابدأ التجديد من «وثّق المكان».</div>':''}<div class="meta" style="white-space:nowrap">آخر 30 يوم:</div><div class="stats"><span class="stat"><b>${p.stats.view.last_30_days}</b>مشاهدات</span><span class="stat"><b>${p.stats.call.last_30_days}</b>اتصالات</span><span class="stat"><b>${p.stats.whatsapp.last_30_days}</b>واتساب</span><span class="stat"><b>${p.stats.directions.last_30_days}</b>اتجاهات</span></div>${(p.gold_features||[]).includes('stats')?`<div class="meta"><a href="/owner/stats/${p.id}">الإحصائيات وكلمات البحث</a></div>`:''}<div class="meta cmp" data-p="${p.id}"></div></div><div class="actions" style="margin:0"><a class="btn primary small" href="/owner/pin/${p.id}">ثبّت الموقع</a><a class="btn ghost small" href="/owner/hours/${p.id}">مواعيد العمل</a><a class="btn ghost small" href="/owner/reviews/${p.id}">التقييمات</a><a class="btn ghost small" href="/owner/verify/${p.id}">وثّق المكان</a></div></div>`).join('')
      +d.claims.filter(c=>c.status==='pending').map(c=>`<div class="card"><div><h3>${e(c.place_name)}</h3><div class="meta">طلب الملكية في انتظار مكالمة التأكيد</div></div></div>`).join(''))||'<div class="meta">لا توجد أماكن لديك بعد.</div>';
    loadInvoices();loadComparisons();loadSubs(d.places);
  }catch(x){if(x.status===401||x.status===403){api.logout();$('auth').classList.remove('hidden');$('app').classList.add('hidden');}}
}
async function loadComparisons(){for(const el of document.querySelectorAll('.cmp[data-p]')){try{const c=await api.call('GET',`/me/places/${el.dataset.p}/comparison`);
  const scope=c.scope==='area'?'نفس التصنيف والمنطقة':'نفس التصنيف والمحافظة';
  if(!c.available){el.textContent=`المقارنة تظهر عند وجود ${c.min_peers} أماكن أخرى على الأقل في ${scope}.`;continue;}
  const r=c.rating,v=c.views_30_days;
  el.innerHTML=`مقارنة بـ${c.peers} مكانًا في ${scope}: مشاهداتك ${v.mine} والوسط ${v.peer_median}، وتتفوق على ${v.ahead_of_percent}% منها. ${r.mine===null||r.peer_average===null?'التقييم يظهر عند وجود تقييمات لمكانك وللأماكن الأخرى.':'التقييم: '+r.mine+' مقابل متوسط '+r.peer_average+'.'}`;}catch(x){}}}
const SUB={pending:'بانتظار القرار',approved:'تم اعتماده، ستصلك الفاتورة',rejected:'مرفوض',canceled:'ملغى'};
async function loadSubs(places){$('sub-panel').classList.toggle('hidden',!places.length);
  $('sub-place').innerHTML=places.map(p=>`<option value="${p.id}">${e(p.name)}</option>`).join('');
  try{const d=await api.call('GET','/me/subscription-requests');
   $('sub-list').innerHTML=d.data.map(r=>`<div class="card"><div><h3>${e(r.place_name||'')}</h3><div class="meta">${SUB[r.status]||''} · ${new Date(r.created_at).toLocaleDateString('en-GB')}${r.reject_reason?' · '+e(r.reject_reason):''}</div></div>${r.status==='pending'?`<button class="btn ghost small" data-cancel="${r.id}">إلغاء الطلب</button>`:''}</div>`).join('');}catch(x){}}
$('sub-send').onclick=async()=>{$('sub-msg').textContent='';try{await api.call('POST',`/places/${$('sub-place').value}/subscription-requests`,{coupon_code:$('sub-code').value||null});
  $('sub-code').value='';$('sub-msg').textContent='تم إرسال الطلب.';load();}
  catch(x){const k=Object.keys(x.data?.errors||{})[0];$('sub-msg').textContent=x.status===429?'محاولات كثيرة. حاول لاحقًا.':k==='coupon_code'?'هذا الكود غير صالح.':k==='place'?'لهذا المكان طلب قيد المراجعة بالفعل.':'تعذر إرسال الطلب.';}};
$('sub-list').onclick=async(ev)=>{const b=ev.target.closest('[data-cancel]');if(!b)return;try{await api.call('POST',`/subscription-requests/${b.dataset.cancel}/cancel`,{});load();}catch(x){}};
const INV={issued:'صادرة، بانتظار الدفع',paid:'مدفوعة',void:'ملغاة'};
async function loadInvoices(){try{const d=await api.call('GET','/me/invoices');
  $('inv-panel').classList.toggle('hidden',!d.data.length);
  $('inv').innerHTML=d.data.map(i=>`<div class="card"><div><h3><span class="ltr">${e(i.number)}</span></h3><div class="meta">${e(i.description)}</div><div class="meta">${INV[i.status]||''}${i.paid_at?' · '+new Date(i.paid_at).toLocaleDateString('en-GB'):''}</div></div><strong><span class="ltr">${e(i.amount)}</span> ج.م</strong></div>`).join('');}catch(x){}}
$('do-login').onclick=async()=>{try{await api.login($('login').value,$('password').value);await load();}catch(x){$('auth-msg').textContent=x.status===429?'محاولات كثيرة. انتظر دقيقة.':'البيانات غير صحيحة.';}};
$('logout').onclick=()=>{api.logout();location.reload();};
let t;$('q').oninput=()=>{clearTimeout(t);t=setTimeout(async()=>{const q=$('q').value.trim();if(q.length<2){$('found').innerHTML='';return;}
  const d=await api.call('GET','/places?q='+encodeURIComponent(q));
  $('found').innerHTML=d.data.map(p=>`<div class="card"><div><h3>${e(p.name)}</h3><div class="meta">${e(p.address_text||'')}</div></div>${p.claimed?'<span class="meta">له مالك</span>':`<button class="btn primary small" data-claim="${p.id}">هذا مكاني</button>`}</div>`).join('')||'<div class="meta">لا توجد نتائج. يمكنك إضافة المكان من لوحة المالك لاحقًا.</div>';},300);};
$('found').onclick=async(ev)=>{const b=ev.target.closest('[data-claim]');if(!b)return;try{await api.call('POST',`/places/${b.dataset.claim}/claims`,{});b.outerHTML='<span class="meta">تم إرسال الطلب</span>';load();}catch(x){alert(x.data?.errors?.place?.[0]||x.message);}};
if(api.token())load();
</script>
@endpush
