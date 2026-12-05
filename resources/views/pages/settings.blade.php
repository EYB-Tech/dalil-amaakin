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
</div>
@endsection
@push('scripts')
<script src="/js/api.js"></script>
<script src="/js/admin-errors.js"></script>
<script>
const $=(i)=>document.getElementById(i);
async function load(){try{const d=(await api.call('GET','/admin/settings/sla')).data;$('auth').classList.add('hidden');$('app').classList.remove('hidden');
  $('uptime').value=d.uptime_percent;$('support').value=d.support_reply_hours;$('review').value=d.review_hours;
 }catch(x){if(x.status===401||x.status===403){api.logout();$('auth').classList.remove('hidden');$('auth-msg').textContent=x.status===403?'هذا الحساب ليس حساب أدمن.':'';}}}
$('do-login').onclick=async()=>{try{await api.login($('login').value,$('password').value);await load();}catch(x){$('auth-msg').textContent='البيانات غير صحيحة.';}};
$('save').onclick=async()=>{try{await api.call('PUT','/admin/settings/sla',{uptime_percent:+$('uptime').value,support_reply_hours:+$('support').value,review_hours:+$('review').value});$('msg').textContent='تم الحفظ.';}catch(x){$('msg').textContent=adminErr(x);}};
if(api.token())load();
</script>
@endpush
