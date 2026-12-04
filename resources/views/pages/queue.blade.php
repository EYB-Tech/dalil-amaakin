@extends('layouts.app')
@section('title', 'طابور المراجعة - دليل الأماكن')
@section('content')
<h1>طابور المراجعة</h1>
<section class="panel" id="auth">
    <label>الإيميل</label><input id="login" dir="ltr"><label>كلمة السر</label><input id="password" type="password" dir="ltr">
    <div class="actions"><button class="btn primary" id="do-login">دخول</button></div><p class="meta" id="auth-msg"></p>
</section>
<div id="app" class="hidden"><p class="meta">الأقدم الأول. اعتماد طلب الملكية يحتاج مكالمة تأكيد على الرقم المنشور للمكان وتتسجّل هنا.</p><div id="items"></div></div>
@endsection
@push('scripts')
<script src="/js/api.js"></script>
<script>
const $=(i)=>document.getElementById(i),e=api.esc;
const FIELD={name:'الاسم',phone:'الرقم',location:'الموقع'};
async function load(){try{const d=await api.call('GET','/admin/queue');$('auth').classList.add('hidden');$('app').classList.remove('hidden');
 $('items').innerHTML=d.data.map(i=>i.type==='claim'?`<div class="panel" data-type="claim" data-id="${i.id}"><strong>طلب ملكية</strong> · ${e(i.place_name)}${i.place_verified?verifiedBadge(i.place_badge):''}
  <div class="meta">من: ${e(i.display_name)} · الرقم المنشور للمكان: <span class="ltr">${e(i.place_phone||'مفيش')}</span></div>
  <label>نتيجة مكالمة التأكيد</label><select class="cb"><option value="not_done">لسه ماتصلتش</option><option value="reached_confirmed">اتصلت وأكّد</option><option value="no_answer">مفيش رد</option><option value="denied">أنكر</option></select>
  <label>السبب (للرفض)</label><input class="why"><div class="actions"><button class="btn primary small" data-d="approve">اعتماد</button><button class="btn ghost small" data-d="reject">رفض</button></div></div>`
  :`<div class="panel" data-type="edit" data-id="${i.id}"><strong>تعديل ${FIELD[i.field]||e(i.field)}</strong> · ${e(i.place_name)}${i.place_verified?verifiedBadge(i.place_badge):''}
  <div class="meta">من: <span class="ltr">${e(i.old_value||'-')}</span> إلى: <span class="ltr">${e(i.new_value||'-')}</span></div>${i.place_verified?'<div class="meta">المكان موثّق: اعتماد التعديل هيعلّق الشارة لحد مراجعة مستندات جديدة.</div>':''}
  <label>السبب (للرفض)</label><input class="why"><div class="actions"><button class="btn primary small" data-d="approve">اعتماد</button><button class="btn ghost small" data-d="reject">رفض</button></div></div>`).join('')||'<div class="notice">الطابور فاضي.</div>';
 }catch(x){if(x.status===401||x.status===403){api.logout();$('auth').classList.remove('hidden');$('auth-msg').textContent=x.status===403?'الحساب ده مش مراجع.':'';}}}
$('do-login').onclick=async()=>{try{await api.login($('login').value,$('password').value);await load();}catch(x){$('auth-msg').textContent='البيانات غلط.';}};
$('items').onclick=async(ev)=>{const b=ev.target.closest('[data-d]');if(!b)return;const p=b.closest('[data-id]');const body={decision:b.dataset.d,reason:p.querySelector('.why').value||undefined};
 if(p.dataset.type==='claim')body.callback_result=p.querySelector('.cb').value;
 try{await api.call('POST',`/admin/${p.dataset.type==='claim'?'claims':'edits'}/${p.dataset.id}/decision`,body);load();}catch(x){alert(x.data?.message||x.message);}};
if(api.token())load();
</script>
@endpush
