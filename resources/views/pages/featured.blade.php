@extends('layouts.app')
@section('title', 'المميز - دليل الأماكن')
@section('content')
<h1>المميز</h1>
<section class="panel" id="auth">
    <label>البريد الإلكتروني</label><input id="login" dir="ltr"><label>كلمة المرور</label><input id="password" type="password" dir="ltr">
    <div class="actions"><button class="btn primary" id="do-login">دخول</button></div><p class="meta" id="auth-msg"></p>
</section>
<div id="app" class="hidden">
    <p class="meta">المميز مساحة إعلانية بوسم «مميز». لا يغيّر ترتيب النتائج ولا ترتيب «الأقرب لك». يتوقف فورًا عند انتهاء المدة أو الإلغاء أو سقوط الشارة.</p>
    <section class="panel"><h2 style="margin-top:0">الإعدادات</h2>
        <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" id="s-enabled" style="width:auto"> تشغيل المميز</label>
        <label>السعر الشهري بالجنيه</label><input id="s-price" inputmode="decimal" dir="ltr">
        <label>مدة الاشتراك المدفوع بالأيام</label><input id="s-duration" inputmode="numeric" dir="ltr">
        <label>مدة التجربة الافتراضية بالأيام</label><input id="s-trial" inputmode="numeric" dir="ltr">
        <label>الحد الأقصى في صفحة التصنيف</label><input id="s-maxcat" inputmode="numeric" dir="ltr">
        <label>الحد الأقصى في «الأقرب لك»</label><input id="s-maxnear" inputmode="numeric" dir="ltr">
        <label>التنبيه بالتجديد قبل الانتهاء بالأيام</label><input id="s-renew" inputmode="numeric" dir="ltr">
        <div class="actions"><button class="btn primary" id="save-settings">حفظ الإعدادات</button></div><p class="meta" id="s-msg"></p>
    </section>
    <section class="panel"><h2 style="margin-top:0">تفعيل لمكان</h2>
        <label>رقم المكان</label><input id="g-place" inputmode="numeric" dir="ltr">
        <label>النوع</label><select id="g-kind"><option value="trial">تجربة</option><option value="paid">مدفوع (بفاتورة مدفوعة)</option></select>
        <label>عدد الأيام (اختياري، وإلا فالافتراضي)</label><input id="g-days" inputmode="numeric" dir="ltr">
        <div id="g-inv-wrap" class="hidden"><label>رقم الفاتورة المدفوعة</label><input id="g-invoice" inputmode="numeric" dir="ltr"></div>
        <div class="actions"><button class="btn primary" id="grant">تفعيل</button></div><p class="meta" id="g-msg"></p>
    </section>
    <section class="panel"><h2 style="margin-top:0">الاشتراكات</h2><div id="list"></div></section>
</div>
@endsection
@push('scripts')
<script src="/js/api.js"></script>
<script src="/js/admin-errors.js"></script>
<script>
const $=(i)=>document.getElementById(i),e=api.esc;
const ST={active:'يعمل الآن',scheduled:'مجدول',expired:'منتهٍ',canceled:'ملغى'},KD={trial:'تجربة',paid:'مدفوع'};
const dt=(s)=>{const d=new Date(s);return String(d.getDate()).padStart(2,'0')+'/'+String(d.getMonth()+1).padStart(2,'0')+'/'+d.getFullYear();};
const err=window.adminErr;
async function load(){try{const s=await api.call('GET','/admin/featured/settings');$('auth').classList.add('hidden');$('app').classList.remove('hidden');fill(s.data);await list();
 }catch(x){if(x.status===401||x.status===403){api.logout();$('auth').classList.remove('hidden');$('auth-msg').textContent=x.status===403?'هذا الحساب ليس حساب أدمن.':'';}}}
function fill(d){$('s-enabled').checked=!!d.enabled;$('s-price').value=(d.price_minor/100).toFixed(2);$('s-duration').value=d.duration_days;$('s-trial').value=d.trial_days;$('s-maxcat').value=d.max_category;$('s-maxnear').value=d.max_nearby;$('s-renew').value=d.renewal_notice_days;}
async function list(){const d=await api.call('GET','/admin/featured');
 $('list').innerHTML=d.data.map(g=>`<div class="panel" data-id="${g.id}"><strong>${e(g.place_name||'')}</strong> <span class="meta ltr">#${g.place_id}</span>
  <div class="meta">${KD[g.kind]} · ${ST[g.state]} · من ${dt(g.starts_at)} إلى ${dt(g.ends_at)}${g.invoice_id?' · فاتورة '+g.invoice_id:''}</div>
  ${g.state==='canceled'?`<div class="meta">سبب الإلغاء: ${e(g.cancel_reason)}</div>`:''}
  ${(g.state==='active'||g.state==='scheduled')?`<div class="meta"><label style="display:flex;gap:8px;align-items:center"><input type="checkbox" class="auto" style="width:auto" ${g.auto_renew?'checked':''}> تجديد تلقائي (تصدر فاتورة قبل الانتهاء)</label></div>${g.renewal_invoice_id?`<div class="meta">فاتورة التجديد: <span class="ltr">#${g.renewal_invoice_id}</span></div>`:''}<label>رقم الفاتورة المدفوعة للتجديد</label><input class="inv" inputmode="numeric" dir="ltr"><div class="actions"><button class="btn primary small" data-renew>جدّد</button></div>`:''}
  ${(g.state==='active'||g.state==='scheduled')?`<label>سبب الإلغاء</label><input class="why"><div class="actions"><button class="btn ghost small" data-cancel>إلغاء الآن</button></div>`:''}</div>`).join('')||'<div class="notice">لا توجد اشتراكات.</div>';}
$('do-login').onclick=async()=>{try{await api.login($('login').value,$('password').value);await load();}catch(x){$('auth-msg').textContent='البيانات غير صحيحة.';}};
$('save-settings').onclick=async()=>{try{const n=Math.round(parseFloat(String($('s-price').value).replace(',','.'))*100);
 const d=await api.call('PUT','/admin/featured/settings',{enabled:$('s-enabled').checked,price_minor:n,duration_days:+$('s-duration').value,trial_days:+$('s-trial').value,max_category:+$('s-maxcat').value,max_nearby:+$('s-maxnear').value,renewal_notice_days:+$('s-renew').value});
 fill(d.data);$('s-msg').textContent='تم حفظ الإعدادات.';}catch(x){$('s-msg').textContent=err(x);}};
$('g-kind').onchange=()=>$('g-inv-wrap').classList.toggle('hidden',$('g-kind').value!=='paid');
$('grant').onclick=async()=>{try{await api.call('POST','/admin/featured',{place_id:+$('g-place').value,kind:$('g-kind').value,days:$('g-days').value?+$('g-days').value:null,invoice_id:$('g-kind').value==='paid'&&$('g-invoice').value?+$('g-invoice').value:null});
 $('g-msg').textContent='تم التفعيل.';await list();}catch(x){$('g-msg').textContent=err(x);}};
$('list').onclick=async(ev)=>{const b=ev.target.closest('[data-cancel]');if(!b)return;const p=b.closest('[data-id]');
 try{await api.call('POST',`/admin/featured/${p.dataset.id}/cancel`,{reason:p.querySelector('.why').value});await list();}catch(x){alert(err(x));}};
// Renewal: a paid invoice starts the next grant where the current one ends. Nothing is charged from here.
$('list').addEventListener('click',async(ev)=>{const b=ev.target.closest('[data-renew]');if(!b)return;const p=b.closest('[data-id]');
 try{await api.call('POST',`/admin/featured/${p.dataset.id}/renew`,{invoice_id:+p.querySelector('.inv').value});await list();}catch(x){alert(err(x));}});
// Auto-renew: only decides whether the daily job issues a renewal invoice.
$('list').addEventListener('change',async(ev)=>{if(!ev.target.classList.contains('auto'))return;const p=ev.target.closest('[data-id]');
 try{await api.call('POST',`/admin/featured/${p.dataset.id}/auto-renew`,{auto_renew:ev.target.checked});await list();}catch(x){ev.target.checked=!ev.target.checked;alert(err(x));}});
if(api.token())load();
</script>
@endpush
