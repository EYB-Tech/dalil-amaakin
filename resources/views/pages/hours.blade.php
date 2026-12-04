@extends('layouts.app')
@section('title', 'مواعيد العمل - دليل الأماكن')
@section('content')
<div class="crumbs"><a href="/owner">لصاحب مكان</a> / مواعيد العمل</div>
<h1 id="name">مواعيد العمل</h1>
<div id="gate" class="notice hidden"></div>
<div id="app" class="hidden">
    <div class="notice">تُحفظ المواعيد فورًا. إذا كان المكان يُغلق بعد منتصف الليل، اكتب وقت الإغلاق الأصغر (مثلًا من 18:00 إلى 02:00). 24 ساعة: من 00:00 إلى 23:59.</div>
    <section class="panel"><div id="days"></div></section>
    <section class="panel"><h2 style="margin-top:0">إجازات وأيام خاصة</h2>
        <div id="exc"></div>
        <div class="actions"><button class="btn ghost small" id="add-exc">أضف يوم</button></div></section>
    <div class="actions"><button class="btn primary" id="save">حفظ</button></div>
    <p class="meta" id="msg" role="alert"></p>
</div>
@endsection
@push('head')<style>.dayrow{display:grid;grid-template-columns:70px 1fr;gap:8px;align-items:start;padding:8px 0;border-bottom:1px solid var(--line)}.slots{display:flex;flex-direction:column;gap:6px}.slot{display:flex;gap:6px;align-items:center;flex-wrap:wrap}.slot input[type=time],.excrow input{width:auto}.excrow{display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-bottom:8px}.excrow .d.bad{border-color:#b91c1c;background:#fef2f2}</style>@endpush
@push('scripts')
<script src="/js/api.js"></script>
<script src="/js/hours.js"></script>
@endpush
