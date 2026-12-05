@extends('layouts.app')
@section('title', 'طابور المراجعة - دليل الأماكن')
@section('content')
<h1>طابور المراجعة</h1>
<section class="panel" id="auth">
    <label>البريد الإلكتروني</label><input id="login" dir="ltr"><label>كلمة المرور</label><input id="password" type="password" dir="ltr">
    <div class="actions"><button class="btn primary" id="do-login">دخول</button></div><p class="meta" id="auth-msg"></p>
</section>
<div id="app" class="hidden"><p class="meta">الأقدم الأول. اعتماد طلب الملكية يحتاج مكالمة تأكيد على الرقم المنشور للمكان وتتسجّل هنا.</p><div id="items"></div></div>
@endsection
@push('scripts')
<script src="/js/admin-errors.js"></script>
<script src="/js/api.js"></script>
<script>
const $=(i)=>document.getElementById(i),e=api.esc;
const FIELD={name:'الاسم',phone:'الرقم',location:'الموقع'};
const SITE_ERR={not_found:'لم يُعثر على الكود في سجلات النطاق ولا في الصفحة.',bad_url:'الموقع المسجل ليس عنوانًا صحيحًا.',fetch_failed:'تعذر الوصول إلى الموقع للفحص. حاول مرة أخرى.',no_token:'لا يوجد كود تحقق لهذا الطلب.'};
async function load(){try{const d=await api.call('GET','/admin/queue');$('auth').classList.add('hidden');$('app').classList.remove('hidden');
 const item=(i)=>{
  if(i.type==='claim')return `<div class="panel" data-type="claim" data-id="${i.id}"><strong>طلب ملكية</strong> · ${e(i.place_name)}${i.place_verified?verifiedBadge(i.place_badge):''}
  <div class="meta">من: ${e(i.display_name)} · الرقم المنشور للمكان: <span class="ltr">${e(i.place_phone||'لا يوجد')}</span></div>
  <label>نتيجة مكالمة التأكيد</label><select class="cb"><option value="not_done">لم أتصل بعد</option><option value="reached_confirmed">اتصلت وأكّد</option><option value="no_answer">لا يوجد رد</option><option value="denied">أنكر</option></select>
  <label>السبب (للرفض)</label><input class="why"><div class="actions"><button class="btn primary small" data-d="approve">اعتماد</button><button class="btn ghost small" data-d="reject">رفض</button></div></div>`;
  if(i.type==='edit')return `<div class="panel" data-type="edit" data-id="${i.id}"><strong>تعديل ${FIELD[i.field]||e(i.field)}</strong> · ${e(i.place_name)}${i.place_verified?verifiedBadge(i.place_badge):''}
  <div class="meta">من: <span class="ltr">${e(i.old_value||'-')}</span> إلى: <span class="ltr">${e(i.new_value||'-')}</span></div>${i.place_verified?'<div class="meta">المكان موثّق: اعتماد التعديل سيعلّق الشارة حتى مراجعة مستندات جديدة.</div>':''}
  <label>السبب (للرفض)</label><input class="why"><div class="actions"><button class="btn primary small" data-d="approve">اعتماد</button><button class="btn ghost small" data-d="reject">رفض</button></div></div>`;
  if(i.type==='photo')return `<div class="panel" data-type="photo" data-id="${i.id}"><strong>صورة ${i.source==='owner'?'من المالك':'من زائر'}</strong> · ${e(i.place_name)}${i.place_verified?verifiedBadge(i.place_badge):''}
  <div><a href="/storage/${e(i.storage_key)}" target="_blank" rel="noopener"><img src="/storage/${e(i.storage_key)}" alt="" style="max-width:100%;max-height:240px;border-radius:8px"></a></div>
  <label>السبب (للرفض)</label><input class="why"><div class="actions"><button class="btn primary small" data-d="approve">اعتماد</button><button class="btn ghost small" data-d="reject">رفض</button></div></div>`;
  if(i.type==='review')return `<div class="panel" data-type="review" data-id="${i.id}"><strong>تقييم ${'★'.repeat(i.rating||0)}</strong> · ${e(i.place_name)}${i.place_verified?verifiedBadge(i.place_badge):''}${i.priority?'<span style="margin-inline-start:6px;border:1px solid #b45309;color:#b45309;border-radius:999px;padding:0 8px;font-size:12px;font-weight:600">أولوية ذهبية</span>':''}
  <div class="meta">من: ${e(i.author||'مستخدم')}</div>${i.body?`<div class="meta">${e(i.body)}</div>`:''}
  <label>السبب (للرفض)</label><input class="why"><div class="actions"><button class="btn primary small" data-d="approve">اعتماد</button><button class="btn ghost small" data-d="reject">رفض</button></div></div>`;
  if(i.type==='kyc'){const gold=i.tier==='gold',tierName=gold?'ذهبي':(i.tier==='verified'?'أزرق':'أساسي');
   return `<div class="panel" data-type="kyc" data-id="${i.id}"><strong>توثيق ${tierName}</strong> · ${e(i.place_name)}${i.place_verified?verifiedBadge(i.place_badge):''}
   <div class="meta">من: ${e(i.display_name)} · ${i.sla_minutes_left<0?'تأخرت '+Math.abs(i.sla_minutes_left)+' دقيقة':'المتبقي '+i.sla_minutes_left+' دقيقة'}</div>
   ${i.duplicate_alert?'<div class="notice">تنبيه: نفس الهوية أو السجل التجاري مستخدم في حساب آخر.</div>':''}
   <div class="actions"><button class="btn ghost small" data-open>عرض المستندات</button></div><div class="files"></div>
   <div class="checks"></div>
   <label>رقم الهوية المقروء من الصورة</label><input class="idno" dir="ltr">
   ${gold?'<label>إثبات المقر ساري حتى (اختياري)</label><input class="prem" type="date">':''}
   <label>نتيجة مكالمة التأكيد</label><select class="cb"><option value="not_done">لم أتصل بعد</option><option value="reached_confirmed">اتصلت وأكّد</option><option value="no_answer">لا يوجد رد</option><option value="denied">أنكر</option></select>
   <label>سبب الرفض (عند الرفض)</label><select class="why"><option value="">-</option><option value="documents_incomplete">مستندات ناقصة</option><option value="documents_expired">مستندات منتهية</option><option value="blurry_image">صورة غير واضحة</option><option value="name_mismatch">اسم غير مطابق</option><option value="business_mismatch">اسم النشاط غير مطابق</option><option value="duplicate_identity">هوية مكررة</option><option value="callback_denied">المكالمة أنكرت</option><option value="callback_no_answer">لا يوجد رد على المكالمة</option><option value="other">أخرى</option></select>
   <div class="actions"><button class="btn primary small" data-d="approved">اعتماد</button><button class="btn ghost small" data-d="needs_more">مستندات إضافية</button><button class="btn ghost small" data-d="rejected">رفض</button></div></div>`;}
  return `<div class="panel" data-type="report" data-id="${i.id}"><strong>بلاغ${i.review_id?' عن تقييم':' عن مكان'}</strong> · ${e(i.place_name)}${i.place_verified?verifiedBadge(i.place_badge):''}${i.priority?'<span style="margin-inline-start:6px;border:1px solid #b45309;color:#b45309;border-radius:999px;padding:0 8px;font-size:12px;font-weight:600">أولوية ذهبية</span>':''}
  <div class="meta">السبب: ${e(i.reason)}</div>${i.review_body?`<div class="meta">التقييم: ${'★'.repeat(i.review_rating||0)} ${e(i.review_body)}</div>`:''}${i.sla_due_at?`<div class="meta">المدة القصوى للمراجعة: ${new Date(i.sla_due_at).toLocaleDateString('en-GB')} ${new Date(i.sla_due_at).toLocaleTimeString('en-GB',{hour:'2-digit',minute:'2-digit'})}${i.sla_overdue?' — متأخر':''}</div>`:''}
  <label>ملاحظة (اختياري)</label><input class="why"><div class="actions"><button class="btn primary small" data-d="actioned">اتخذ إجراء</button><button class="btn ghost small" data-d="dismissed">تجاهل</button></div></div>`;
 };
 $('items').innerHTML=d.data.map(item).join('')||'<div class="notice">الطابور فارغ.</div>';
 }catch(x){if(x.status===401||x.status===403){api.logout();$('auth').classList.remove('hidden');$('auth-msg').textContent=x.status===403?'هذا الحساب ليس حساب مراجع.':'';}}}
$('do-login').onclick=async()=>{try{await api.login($('login').value,$('password').value);await load();}catch(x){$('auth-msg').textContent='البيانات غير صحيحة.';}};
$('items').onclick=async(ev)=>{const op=ev.target.closest('[data-open]');
 if(op){const p=op.closest('[data-id]');const d=await api.call('GET','/admin/kyc/'+p.dataset.id);const g=d.gold;
  const T={face_matches:'الوجه مطابق للهوية',id_valid:'الهوية سارية',no_tampering:'لا يوجد تعديل في الصور',names_match:'الأسماء متطابقة',place_matches:'بيانات المكان متطابقة',commercial_register:'سجل تجاري حديث واسم النشاط مطابق',premises_proof:'إثبات مقر على عنوان المكان',blue_valid:'الشارة الزرقاء سارية',seasoning_clean:'لا بلاغ متخذ إجراء خلال آخر 180 يومًا',second_callback:'تأكيد تليفوني ثانٍ',site_ownership:'ملكية الموقع متأكدة'};
  const need=d.required_checklist.concat(g?Object.keys(g.reviewer_items).filter(k=>g.reviewer_items[k]):[]);
  p.querySelector('.checks').innerHTML=need.map(k=>`<label style="display:block;margin:4px 0"><input type="checkbox" class="ck" data-k="${k}" style="width:auto"> ${T[k]||k}</label>`).join('');
  const crit=g?Object.entries(g.criteria).map(([k,v])=>`<div class="meta">${v.ok?'✔':'✘'} ${T[k]||k}</div>`).join(''):'';
  const site=g&&g.site?g.site:null;
  const siteHtml=!site||!site.website?'':`<div class="meta">الموقع المسجل: <span class="ltr">${e(site.website)}</span></div>
   <div class="meta">كود التحقق: <span class="ltr">${e(site.dns_value||site.token||'-')}</span> — يوضع في سجل TXT للنطاق أو في بايو الصفحة.</div>
   <div class="meta">آخر فحص: ${site.checked_at?new Date(site.checked_at).toLocaleString('en-GB'):'لم يُفحص بعد'}${site.ok===true?' — ✔ مثبتة':(site.ok===false?' — ✘ لم تثبت':'')}</div>
   ${site.ok===false?`<div class="meta">${e(SITE_ERR[site.error]||'لم تكتمل عملية الفحص.')}</div>`:''}
   <div class="actions"><button class="btn ghost small" data-site="${p.dataset.id}">تحقق من الموقع</button></div>`;
  const box=p.querySelector('.files');
  box.innerHTML=(g?`<div class="meta">شروط الذهبي الآلية:</div>${crit}${siteHtml}`:'')+'<div class="imgs"></div>';
  // The signed links need the reviewer token, which an img tag cannot send: fetch each one, then show it as a blob.
  const imgs=box.querySelector('.imgs');
  for(const f of d.files){if(f.deleted)continue;
   const r=await fetch(f.url,{headers:{Authorization:'Bearer '+api.token()}});
   if(!r.ok){imgs.insertAdjacentHTML('beforeend','<div class="meta">تعذر فتح صورة.</div>');continue;}
   const b=await r.blob();imgs.insertAdjacentHTML('beforeend',`<img src="${URL.createObjectURL(b)}" alt="" style="max-width:160px;border-radius:8px;margin:4px">`);}
  return;}
 const sb=ev.target.closest('[data-site]');
 if(sb){sb.disabled=true;try{const r=await api.call('POST','/admin/kyc/'+sb.dataset.site+'/site-check');
  const p=sb.closest('[data-id]');p.querySelector('[data-open]').click();
  if(r&&r.ok===false)alert('لم يُعثر على الكود في سجلات النطاق ولا في الصفحة.');}catch(x){sb.disabled=false;alert(adminErr(x));}return;}
 const b=ev.target.closest('[data-d]');if(!b)return;const p=b.closest('[data-id]');
 if(p.dataset.type==='kyc'){const ck={};p.querySelectorAll('.ck').forEach(c=>ck[c.dataset.k]=c.checked);
  const prem=p.querySelector('.prem');
  const body={decision:b.dataset.d,callback_result:p.querySelector('.cb').value,observed_id_number:p.querySelector('.idno').value||undefined,checklist:ck,reason_code:p.querySelector('.why').value||undefined,premises_valid_until:prem&&prem.value?prem.value:undefined};
  try{await api.call('POST','/admin/kyc/'+p.dataset.id+'/decision',body);load();}catch(x){alert(adminErr(x));}return;}
 const body={decision:b.dataset.d,reason:p.querySelector('.why').value||undefined};
 if(p.dataset.type==='claim')body.callback_result=p.querySelector('.cb').value;
 const path={claim:'claims',edit:'edits',review:'reviews',photo:'photos',report:'reports'}[p.dataset.type];
 try{await api.call('POST',`/admin/${path}/${p.dataset.id}/decision`,body);load();}catch(x){alert(adminErr(x));}};
if(api.token())load();
</script>
@endpush
