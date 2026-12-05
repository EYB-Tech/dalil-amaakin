@extends('layouts.app')
@section('title', 'مستوى الخدمة - دليل الأماكن')
@section('content')
<h1>مستوى الخدمة</h1>
<section class="panel">
    <p>هذه هي أهداف الخدمة الحالية. تُحدَّث من لوحة الإدارة، والأرقام هنا هي المعمول بها الآن.</p>
    <div class="card"><div><h3>جاهزية الخدمة</h3><div class="meta">نسبة الوقت الذي تعمل فيه الخدمة كل شهر.</div></div><strong>{{ rtrim(rtrim(number_format($sla['uptime_percent'], 2, '.', ''), '0'), '.') }}%</strong></div>
    <div class="card"><div><h3>الرد على الدعم</h3><div class="meta">المدة القصوى للرد على رسالتك، بساعات العمل.</div></div><strong>{{ $sla['support_reply_hours'] }} ساعة عمل</strong></div>
    <div class="card"><div><h3>مراجعة التوثيق والبلاغات</h3><div class="meta">المدة القصوى لمراجعة طلب توثيق أو بلاغ، بساعات العمل.</div></div><strong>{{ $sla['review_hours'] }} ساعة عمل</strong></div>
    <p class="meta">ساعات العمل لا تشمل الجمعة والسبت.</p>
</section>
@endsection
