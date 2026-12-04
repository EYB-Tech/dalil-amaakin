@extends('layouts.app')
@section('title', 'الكوبونات - دليل الأماكن')
@section('content')
<h1>الكوبونات</h1>
<section class="panel" id="auth">
    <label>البريد الإلكتروني</label><input id="login" dir="ltr"><label>كلمة المرور</label><input id="password" type="password" dir="ltr">
    <div class="actions"><button class="btn primary" id="do-login">دخول</button></div><p class="meta" id="auth-msg"></p>
</section>
<div id="app" class="hidden">
    <p class="meta">الكوبون لا يُعدَّل بعد إنشائه. إن كان فيه خطأ فأوقفه وأنشئ كوبونًا جديدًا. لا يُطبَّق الكوبون مرتين على المكان نفسه، ويُغلق وحده عند انتهاء عدد مرات الاستخدام أو التاريخ.</p>
    <section class="panel"><h2 style="margin-top:0">كوبون جديد</h2>
        <label>الكود (اتركه فارغًا ليُولَّد تلقائيًا)</label><input id="c-code" dir="ltr" maxlength="20" placeholder="حروف كبيرة وأرقام، بدون I وO و0 و1">
        <label>النوع</label><select id="c-type"><option value="free_period">اشتراك مميز مجاني لمدة</option><option value="percent">خصم بنسبة مئوية</option><option value="fixed">خصم بمبلغ ثابت</option></select>
        <label id="c-value-label">عدد الأيام</label><input id="c-value" inputmode="decimal" dir="ltr">
        <label>الحد الأقصى لمرات الاستخدام</label><input id="c-max" inputmode="numeric" dir="ltr" value="10">
        <label>تاريخ الانتهاء (اختياري)</label><input id="c-exp" type="date">
        <div class="actions"><button class="btn primary" id="create">إنشاء الكوبون</button></div><p class="meta" id="c-msg"></p>
    </section>
    <section class="panel"><h2 style="margin-top:0">تطبيق كوبون على مكان</h2>
        <label>الكود</label><input id="r-code" dir="ltr">
        <label>رقم المكان</label><input id="r-place" inputmode="numeric" dir="ltr">
        <label>مبلغ الفاتورة قبل الخصم بالجنيه (اختياري، وإلا فسعر المميز الحالي)</label><input id="r-list" inputmode="decimal" dir="ltr">
        <div class="actions"><button class="btn primary" id="redeem">تطبيق الكوبون</button></div><p class="meta" id="r-msg"></p>
    </section>
    <section class="panel"><h2 style="margin-top:0">الكوبونات</h2><div id="list"></div></section>
</div>
@endsection
@push('scripts')
<script src="/js/api.js"></script>
<script src="/js/admin-errors.js"></script>
<script>
const $=(i)=>document.getElementById(i),e=api.esc;
const ST={active:'يعمل',disabled:'موقوف',expired:'منتهٍ',exhausted:'انتهى عدد الاستخدام'};
const TY={free_period:(v)=>`اشتراك مميز مجاني ${v} يومًا`,percent:(v)=>`خصم ${v}%`,fixed:(v)=>`خصم ${(v/100).toFixed(2)} جنيه`};
const dt=(s)=>{const d=new Date(s);return String(d.getDate()).padStart(2,'0')+'/'+String(d.getMonth()+1).padStart(2,'0')+'/'+d.getFullYear();};
const err=window.adminErr;
async function load(){try{await list();$('auth').classList.add('hidden');$('app').classList.remove('hidden');
 }catch(x){if(x.status===401||x.status===403){api.logout();$('auth').classList.remove('hidden');$('auth-msg').textContent=x.status===403?'هذا الحساب ليس حساب أدمن.':'';}}}
async function list(){const d=await api.call('GET','/admin/coupons');
 $('list').innerHTML=d.data.map(c=>`<div class="panel" data-id="${c.id}" style="padding:10px 14px;margin:8px 0">
  <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px">
   <div><strong class="ltr">${e(c.code)}</strong> · ${TY[c.type](c.value)}<div class="meta" style="margin:0">${ST[c.state]} · الاستخدام ${c.uses_count} من ${c.max_total_uses}${c.expires_at?' · ينتهي '+dt(c.expires_at):''}</div></div>
   <div class="actions" style="margin:0"><button class="btn ghost small" data-log>السجل</button>${c.enabled?'<button class="btn ghost small" data-off>إيقاف</button>':'<button class="btn ghost small" data-on>تشغيل</button>'}</div></div><div class="log"></div></div>`).join('')||'<div class="notice">لا توجد كوبونات.</div>';}
$('do-login').onclick=async()=>{try{await api.login($('login').value,$('password').value);await load();}catch(x){$('auth-msg').textContent='البيانات غير صحيحة.';}};
$('c-type').onchange=()=>{$('c-value-label').textContent={free_period:'عدد الأيام',percent:'النسبة المئوية (من 1 إلى 99)',fixed:'المبلغ بالجنيه'}[$('c-type').value];};
$('create').onclick=async()=>{try{const t=$('c-type').value;let v=parseFloat(String($('c-value').value).replace(',','.'));if(t==='fixed')v=Math.round(v*100);
 const body={type:t,value:v,max_total_uses:+$('c-max').value,expires_on:$('c-exp').value||null};if($('c-code').value.trim())body.code=$('c-code').value.trim();
 const c=await api.call('POST','/admin/coupons',body);$('c-msg').textContent='تم إنشاء الكوبون: '+c.code;$('c-code').value='';await list();}catch(x){$('c-msg').textContent=err(x);}};
$('redeem').onclick=async()=>{try{const body={code:$('r-code').value,place_id:+$('r-place').value};const l=parseFloat(String($('r-list').value).replace(',','.'));if(l>0)body.list_amount_minor=Math.round(l*100);
 const r=await api.call('POST','/admin/coupons/redeem',body);
 $('r-msg').innerHTML=r.invoice?`تم تطبيق الكوبون. الفاتورة <span class="ltr">${e(r.invoice.number)}</span>: المبلغ قبل الخصم ${(r.invoice.list_amount_minor/100).toFixed(2)}، الخصم ${(r.invoice.discount_minor/100).toFixed(2)}، المطلوب ${r.invoice.amount} جنيه.`:`تم تطبيق الكوبون: اشتراك مميز مجاني حتى ${dt(r.featured_grant.ends_at)}.`;
 await list();}catch(x){$('r-msg').textContent=err(x);}};
$('list').onclick=async(ev)=>{const p=ev.target.closest('[data-id]');if(!p)return;const id=p.dataset.id;
 try{if(ev.target.closest('[data-off]')){await api.call('POST',`/admin/coupons/${id}/disable`);await list();}
 else if(ev.target.closest('[data-on]')){await api.call('POST',`/admin/coupons/${id}/enable`);await list();}
 else if(ev.target.closest('[data-log]')){const d=await api.call('GET',`/admin/coupons/${id}/redemptions`);
  p.querySelector('.log').innerHTML=d.data.map(r=>`<div class="meta">${dt(r.redeemed_at)} · المكان <span class="ltr">#${r.place_id}</span> · بواسطة <span class="ltr">#${r.redeemed_by}</span>${r.invoice_id?' · الفاتورة <span class="ltr">#'+r.invoice_id+'</span>':' · اشتراك مجاني'}${r.discount_minor?' · الخصم '+(r.discount_minor/100).toFixed(2):''}</div>`).join('')||'<div class="meta">لم يُستخدم بعد.</div>';}
 }catch(x){alert(err(x));}};
if(api.token())load();
</script>
@endpush
