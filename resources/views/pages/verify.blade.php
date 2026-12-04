@extends('layouts.app')
@section('title', 'توثيق المكان - دليل الأماكن')
@section('content')
<div class="crumbs"><a href="/owner">لصاحب مكان</a> / توثيق المكان</div>
<h1 id="name">توثيق المكان</h1>
<div id="gate" class="panel hidden"></div>

<section id="s-start" class="panel hidden">
    <h2 style="margin-top:0">اختر نوع التوثيق</h2>
    <label class="opt"><input type="radio" name="tier" value="basic" checked> أساسي: بطاقة الرقم القومي (الوجه والظهر) وسيلفي</label>
    <label class="opt"><input type="radio" name="tier" value="verified"> موثّق: الأساسي + البطاقة الضريبية والسجل التجاري، ويديك شارة التوثيق</label>
    <h3>الموافقة</h3>
    <pre id="consent-text" class="consent" dir="auto"></pre>
    <label class="opt"><input type="checkbox" id="consent"> قرأت هذا النص وأوافق</label>
    <div class="actions"><button class="btn primary" id="start" disabled>ابدأ</button></div>
    <p class="meta" id="start-msg"></p>
</section>

<section id="s-cap" class="panel hidden">
    <div class="meta" id="progress"></div>
    <h2 id="cap-title" style="margin:6px 0"></h2>
    <p class="meta" id="cap-hint" style="margin-top:0"></p>
    <div class="cam" id="cam">
        <video id="video" playsinline muted autoplay></video>
        <div class="frame" id="frame"></div>
        <img id="preview" alt="" class="hidden">
    </div>
    <div id="live" class="live meta" aria-live="polite"></div>
    <div class="actions" id="cap-actions">
        <button class="btn primary" id="shoot" disabled>صوّر</button>
        <button class="btn ghost small" id="flip">اقلب الكاميرا</button>
    </div>
    <div class="actions hidden" id="rev-actions">
        <button class="btn primary" id="keep">اعتماد ورفع</button>
        <button class="btn ghost" id="retake">صوّر مرة أخرى</button>
    </div>
    <p class="meta" id="cap-msg" role="alert"></p>
    <canvas id="work" class="hidden"></canvas>
</section>

<section id="s-form" class="panel hidden">
    <h2 style="margin-top:0">البيانات</h2>
    <p class="meta" style="margin-top:0">تتحوّل الأرقام إلى بصمة مشفّرة ولا تُخزَّن.</p>
    <label>الاسم كما هو في البطاقة</label><input id="f-name" autocomplete="off">
    <label>رقم البطاقة (14 رقم)</label><input id="f-id" inputmode="numeric" autocomplete="off" dir="ltr">
    <div id="f-biz" class="hidden">
        <label>اسم النشاط في السجل التجاري</label><input id="f-bname" autocomplete="off">
        <label>رقم السجل التجاري</label><input id="f-reg" autocomplete="off" dir="ltr">
        <label>الرقم الضريبي</label><input id="f-tax" autocomplete="off" dir="ltr">
    </div>
    <div class="actions"><button class="btn primary" id="send">أرسل للمراجعة</button></div>
    <p class="meta" id="form-msg" role="alert"></p>
</section>

<section id="s-done" class="panel hidden"><h2 style="margin-top:0">الطلب وصل</h2>
    <p>الطلب في المراجعة. سيتصل المراجع بالمكان للتأكيد، ويكون الرد في حدود 48 ساعة عمل (باستثناء الجمعة والسبت).</p>
    <p class="meta">تُحذف صور المستندات من خوادمنا بعد القرار بفترة محددة.</p></section>
@endsection
@push('head')
<style>
.opt{display:block;margin:8px 0}.opt input{width:auto;margin-inline-end:8px}
.consent{white-space:pre-wrap;background:#f6f8f7;border:1px solid var(--line);border-radius:10px;padding:12px;max-height:220px;overflow:auto;font:inherit}
.cam{position:relative;background:#111;border-radius:12px;overflow:hidden;aspect-ratio:4/3;max-width:560px;margin:10px 0}
.cam video,.cam img{width:100%;height:100%;object-fit:cover;display:block}
.cam .frame{position:absolute;inset:10% 6%;border:3px dashed rgba(255,255,255,.85);border-radius:12px;pointer-events:none}
.cam.selfie .frame{inset:8% 22%;border-radius:50%}
.live{min-height:1.4em}.live.ok{color:#047857}.live.bad{color:#b45309}
</style>
@endpush
@push('scripts')
<script src="/js/api.js"></script>
<script src="/js/capture-quality.js"></script>
<script src="/js/verify.js"></script>
@endpush
