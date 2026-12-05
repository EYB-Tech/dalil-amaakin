@extends('layouts.app')
@section('title', 'طلبات الاشتراك - دليل الأماكن')
@section('content')
<h1>طلبات الاشتراك</h1>
<section class="panel" id="auth">
    <label>البريد الإلكتروني</label><input id="login" dir="ltr"><label>كلمة المرور</label><input id="password" type="password" dir="ltr">
    <div class="actions"><button class="btn primary" id="do-login">دخول</button></div><p class="meta" id="auth-msg"></p>
</section>
<div id="app" class="hidden">
    <p class="meta">طلب من مالك مكان لاشتراك «مميز». عند الاعتماد يُستخدم الكوبون إن وُجد، وتصدر الفاتورة. لا يتغير شيء قبل اعتمادك.</p>
    <select id="filter"><option value="pending">بانتظار القرار</option><option value="">كل الحالات</option><option value="approved">معتمدة</option><option value="rejected">مرفوضة</option><option value="canceled">ملغاة</option></select>
    <div id="list" style="margin-top:10px"></div>
</div>
@endsection
@push('scripts')
<script src="/js/api.js"></script>
<script src="/js/admin-errors.js"></script>
<script>
const $=(i)=>document.getElementById(i),e=api.esc;
const ST={pending:'بانتظار القرار',approved:'معتمد',rejected:'مرفوض',canceled:'ألغاه المالك'};
async function load(){try{await list();$('auth').classList.add('hidden');$('app').classList.remove('hidden');}
 catch(x){if(x.status===401||x.status===403){api.logout();$('auth').classList.remove('hidden');$('auth-msg').textContent=x.status===403?'هذا الحساب ليس حساب أدمن.':'';}}}
async function list(){const s=$('filter').value;const d=await api.call('GET','/admin/subscription-requests'+(s?'?status='+s:''));
 $('list').innerHTML=d.data.map(r=>`<div class="panel" data-id="${r.id}"><strong>${e(r.place_name||'')}</strong> · ${e(r.display_name||'')}
  <div class="meta">${ST[r.status]} · ${new Date(r.created_at).toLocaleDateString('en-GB')}${r.coupon_code?' · كوبون: <span class="ltr">'+e(r.coupon_code)+'</span>':' · بدون كوبون'}</div>
  ${r.coupon_dropped?'<div class="meta">اعتُمد بسعر القائمة بدون الكوبون.</div>':''}
  ${r.reject_reason?`<div class="meta">سبب الرفض: ${e(r.reject_reason)}</div>`:''}
  ${r.status==='pending'?`<label>سبب الرفض (عند الرفض)</label><input class="why">
  <div class="actions"><button class="btn primary small" data-a="approve">اعتماد</button>${r.coupon_code?'<button class="btn ghost small" data-a="drop">اعتماد بدون الكوبون</button>':''}<button class="btn ghost small" data-a="reject">رفض</button></div>`:''}</div>`).join('')||'<div class="notice">لا توجد طلبات.</div>';}
$('do-login').onclick=async()=>{try{await api.login($('login').value,$('password').value);await load();}catch(x){$('auth-msg').textContent='البيانات غير صحيحة.';}};
$('filter').onchange=list;
$('list').onclick=async(ev)=>{const b=ev.target.closest('[data-a]');if(!b)return;const p=b.closest('[data-id]'),id=p.dataset.id,a=b.dataset.a;
 try{if(a==='reject')await api.call('POST',`/admin/subscription-requests/${id}/reject`,{reason:p.querySelector('.why').value});
  else await api.call('POST',`/admin/subscription-requests/${id}/approve`,{drop_coupon:a==='drop'});await list();}
 catch(x){alert(adminErr(x));}};
if(api.token())load();
</script>
@endpush
