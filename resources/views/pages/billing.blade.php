@extends('layouts.app')
@section('title', 'الفواتير - دليل الأماكن')
@section('content')
<h1>الفواتير</h1>
<section class="panel" id="auth">
    <label>البريد الإلكتروني</label><input id="login" dir="ltr"><label>كلمة المرور</label><input id="password" type="password" dir="ltr">
    <div class="actions"><button class="btn primary" id="do-login">دخول</button></div><p class="meta" id="auth-msg"></p>
</section>
<div id="app" class="hidden">
    <p class="meta">التحصيل يدوي. أصدر الفاتورة، ثم سجّل الدفع بعد وصول التحويل أو استلام المبلغ. تسجيل الدفع لا يغيّر الشارة ولا مستوى الحساب. لا تكتب رقم بطاقة في أي خانة.</p>
    <section class="panel"><h2 style="margin-top:0">فاتورة جديدة</h2>
        <label>الحساب</label><select id="acct"></select>
        <label>المكان (اختياري)</label><select id="place"><option value="">بدون مكان محدد</option></select>
        <label>المبلغ بالجنيه المصري</label><input id="amount" inputmode="decimal" dir="ltr" placeholder="0.00">
        <label>الوصف</label><input id="desc" maxlength="255">
        <label>تاريخ الاستحقاق (اختياري)</label><input id="due" type="date">
        <div class="actions"><button class="btn ghost small" id="fill-price" type="button">تعبئة سعر المميز</button></div>
        <div class="actions"><button class="btn primary" id="issue">إصدار الفاتورة</button></div><p class="meta" id="msg"></p>
    </section>
    <section class="panel"><h2 style="margin-top:0">الفواتير</h2>
        <select id="filter"><option value="">كل الحالات</option><option value="issued">صادرة</option><option value="paid">مدفوعة</option><option value="void">ملغاة</option></select>
        <div id="list" style="margin-top:10px"></div></section>
</div>
@endsection
@push('scripts')
<script src="/js/api.js"></script>
<script>
const $=(i)=>document.getElementById(i),e=api.esc;
const ST={issued:'صادرة',paid:'مدفوعة',void:'ملغاة'},PM={bank_transfer:'تحويل بنكي',cash:'نقدًا',other:'طريقة أخرى'};
let accounts=[];
async function load(){try{const a=await api.call('GET','/admin/billing/accounts');accounts=a.data;$('auth').classList.add('hidden');$('app').classList.remove('hidden');
  $('acct').innerHTML=accounts.map(x=>`<option value="${x.id}">${e(x.display_name)}</option>`).join('');fillPlaces();await list();
 }catch(x){if(x.status===401||x.status===403){api.logout();$('auth').classList.remove('hidden');$('auth-msg').textContent=x.status===403?'هذا الحساب ليس حساب أدمن.':'';}}}
function fillPlaces(){const a=accounts.find(x=>String(x.id)===$('acct').value);$('place').innerHTML='<option value="">بدون مكان محدد</option>'+((a&&a.places)||[]).map(p=>`<option value="${p.id}">${e(p.name)}</option>`).join('');}
async function list(){const s=$('filter').value;const d=await api.call('GET','/admin/invoices'+(s?'?status='+s:''));
 $('list').innerHTML=d.data.map(i=>`<div class="panel" data-id="${i.id}"><strong class="ltr">${e(i.number)}</strong> · ${e(i.display_name||'')}
  <div class="meta">${e(i.description)}</div><div class="meta">المبلغ: <span class="ltr">${e(i.amount)}</span> ج.م · الحالة: ${ST[i.status]}${i.due_date?' · الاستحقاق: '+i.due_date.split('-').reverse().join('/'):''}</div>
  ${i.status==='paid'?`<div class="meta">${PM[i.payment_method]||''}${i.payment_reference?' · المرجع: <span class="ltr">'+e(i.payment_reference)+'</span>':''}</div>`:''}
  ${i.status==='void'?`<div class="meta">سبب الإلغاء: ${e(i.void_reason)}</div>`:''}
  ${i.status==='issued'?`<label>طريقة الدفع</label><select class="pm"><option value="bank_transfer">تحويل بنكي</option><option value="cash">نقدًا</option><option value="other">طريقة أخرى</option></select>
  <label>رقم التحويل أو الإيصال (اختياري)</label><input class="ref" dir="ltr" maxlength="120">
  <label>سبب الإلغاء (عند الإلغاء)</label><input class="why">
  <div class="actions"><button class="btn primary small" data-a="paid">تسجيل الدفع</button><button class="btn ghost small" data-a="void">إلغاء الفاتورة</button></div>`:''}</div>`).join('')||'<div class="notice">لا توجد فواتير.</div>';}
$('do-login').onclick=async()=>{try{await api.login($('login').value,$('password').value);await load();}catch(x){$('auth-msg').textContent='البيانات غير صحيحة.';}};
$('fill-price').onclick=async()=>{const d=await api.call('GET','/admin/featured/settings');$('amount').value=(d.data.price_minor/100).toFixed(2);if(!$('desc').value)$('desc').value='اشتراك مميز لمدة '+d.data.duration_days+' يومًا';};
$('acct').onchange=fillPlaces;$('filter').onchange=list;
$('issue').onclick=async()=>{const n=Math.round(parseFloat(String($('amount').value).replace(',','.'))*100);
 if(!(n>0)){$('msg').textContent='اكتب مبلغًا صحيحًا.';return;}
 try{await api.call('POST','/admin/invoices',{business_account_id:+$('acct').value,place_id:$('place').value?+$('place').value:null,amount_minor:n,description:$('desc').value,due_date:$('due').value||null});
  $('msg').textContent='تم إصدار الفاتورة.';$('amount').value='';$('desc').value='';await list();}catch(x){$('msg').textContent=Object.values(x.data?.errors||{})[0]?.[0]||x.data?.message||'تعذر إصدار الفاتورة.';}};
$('list').onclick=async(ev)=>{const b=ev.target.closest('[data-a]');if(!b)return;const p=b.closest('[data-id]'),id=p.dataset.id;
 try{if(b.dataset.a==='paid')await api.call('POST',`/admin/invoices/${id}/paid`,{payment_method:p.querySelector('.pm').value,payment_reference:p.querySelector('.ref').value||null});
  else await api.call('POST',`/admin/invoices/${id}/void`,{reason:p.querySelector('.why').value});await list();}
 catch(x){alert(Object.values(x.data?.errors||{})[0]?.[0]||x.data?.message||'تعذر تنفيذ الإجراء.');}};
if(api.token())load();
</script>
@endpush
