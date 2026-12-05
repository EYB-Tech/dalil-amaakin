@extends('layouts.app')
@section('title', 'الإعدادات - دليل الأماكن')
@section('content')
<h1>الإعدادات</h1>
<section class="panel" id="auth">
    <label>البريد الإلكتروني</label><input id="login" dir="ltr"><label>كلمة المرور</label><input id="password" type="password" dir="ltr">
    <div class="actions"><button class="btn primary" id="do-login">دخول</button></div><p class="meta" id="auth-msg"></p>
</section>
<div id="app" class="hidden">
    <section class="panel"><h2 style="margin-top:0">مستوى الخدمة</h2>
        <p class="meta" style="margin-top:0">هذه الأرقام يقرؤها العميل في صفحة «مستوى الخدمة» وتُستخدم في مواعيد مراجعة التوثيق. التغيير يسري على الطلبات الجديدة فقط.</p>
        <label>جاهزية الخدمة (نسبة مئوية، من 90 إلى 100)</label><input id="uptime" inputmode="decimal" dir="ltr">
        <label>الرد على الدعم (ساعات عمل)</label><input id="support" inputmode="numeric" dir="ltr">
        <label>مراجعة التوثيق والبلاغات (ساعات عمل)</label><input id="review" inputmode="numeric" dir="ltr">
        <div class="actions"><button class="btn primary" id="save">حفظ</button></div><p class="meta" id="msg"></p>
    </section>
    <section class="panel"><h2 style="margin-top:0">ميزات الباقة الذهبية</h2>
        <p class="meta" style="margin-top:0">كل ميزة لها مفتاحها. إيقاف ميزة يخفيها ويمنع استخدامها، ولا يؤثر على غيرها. «المميز» إعلان منفصل وليس من هذه القائمة.</p>
        <div id="gold"></div><div class="actions"><button class="btn primary" id="save-gold">حفظ الميزات</button></div><p class="meta" id="gold-msg"></p>
    <section class="panel"><h2 style="margin-top:0">النصوص القانونية</h2>
        <p class="meta" style="margin-top:0">ثمانية قرارات مفتوحة. يبقى كل مستند مسودة: لا يظهر للزوار، ولا في محركات البحث، ولا في تذييل الموقع، حتى تتحدد كل قراراته ويُفتح نشره.</p>
        <div id="legal-decisions"></div>
        <div id="legal-docs" style="margin-top:12px"></div>
        <div class="actions"><button class="btn primary" id="save-legal">حفظ النصوص القانونية</button></div><p class="meta" id="legal-msg"></p>
    </section>
</div>
@endsection
@push('scripts')
<script src="/js/api.js"></script>
<script src="/js/admin-errors.js"></script>
<script>
const $=(i)=>document.getElementById(i);
const GF={photos_extra:'صور أكثر للمكان (حتى 15)',menu:'قائمة منتجات أو منيو بالأسعار',offers:'عروض وخصومات على صفحة المكان',special_hours:'مواعيد استثنائية وإجازات',branches:'فروع متعددة تحت حساب واحد',team:'فريق بصلاحيات',stats:'إحصائيات (مشاهدات، اتصالات، اتجاهات، كلمات البحث)',review_priority:'أولوية المراجعة ورد رسمي على التقييمات',contact_buttons:'زر واتساب مباشر ورابط حجز'};
async function loadGold(){const d=(await api.call('GET','/admin/settings/gold-features')).data;$('gold').innerHTML=Object.keys(GF).filter(k=>k in d).map(k=>`<label style="display:flex;gap:8px;align-items:center"><input type="checkbox" data-k="${k}" ${d[k]?'checked':''} style="width:auto"> ${GF[k]}</label>`).join('');}
$('save-gold').onclick=async()=>{const b={};document.querySelectorAll('#gold [data-k]').forEach(c=>b[c.dataset.k]=c.checked);try{await api.call('PUT','/admin/settings/gold-features',b);$('gold-msg').textContent='تم الحفظ.';}catch(x){$('gold-msg').textContent=adminErr(x);}};
async function loadLegal(){const d=(await api.call('GET','/admin/settings/legal')).data;
  $('legal-decisions').innerHTML=Object.entries(d.decisions).map(([k,v])=>`<label>${v.label}</label><input data-d="${k}" value="${v.value?String(v.value).replace(/"/g,'&quot;'):''}">`).join('');
  $('legal-docs').innerHTML=d.documents.map(x=>`<label style="display:flex;gap:8px;align-items:center"><input type="checkbox" data-p="${x.key}" ${x.published?'checked':''} style="width:auto"> نشر «${x.title}»${x.unresolved.length?' — باقي '+x.unresolved.length+' قرار':''}</label><a class="meta" href="${x.preview_url}" target="_blank" rel="noopener">معاينة المسودة</a>`).join('');}
$('save-legal').onclick=async()=>{const dec={},pub={};document.querySelectorAll('#legal-decisions [data-d]').forEach(i=>dec[i.dataset.d]=i.value);document.querySelectorAll('#legal-docs [data-p]').forEach(c=>pub[c.dataset.p]=c.checked);
  try{await api.call('PUT','/admin/settings/legal',{decisions:dec,published:pub});$('legal-msg').textContent='تم الحفظ.';await loadLegal();}catch(x){$('legal-msg').textContent=adminErr(x);}};
async function load(){try{const d=(await api.call('GET','/admin/settings/sla')).data;$('auth').classList.add('hidden');$('app').classList.remove('hidden');
  $('uptime').value=d.uptime_percent;$('support').value=d.support_reply_hours;$('review').value=d.review_hours;await loadGold();await loadLegal();
 }catch(x){if(x.status===401||x.status===403){api.logout();$('auth').classList.remove('hidden');$('auth-msg').textContent=x.status===403?'هذا الحساب ليس حساب أدمن.':'';}}}
$('do-login').onclick=async()=>{try{await api.login($('login').value,$('password').value);await load();}catch(x){$('auth-msg').textContent='البيانات غير صحيحة.';}};
$('save').onclick=async()=>{try{await api.call('PUT','/admin/settings/sla',{uptime_percent:+$('uptime').value,support_reply_hours:+$('support').value,review_hours:+$('review').value});$('msg').textContent='تم الحفظ.';}catch(x){$('msg').textContent=adminErr(x);}};
if(api.token())load();
</script>
@endpush
