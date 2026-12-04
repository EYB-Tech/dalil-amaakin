@extends('layouts.app')
@section('title', 'غير مسموح - دليل الأماكن')
@section('description', 'ليس لديك إذن للوصول إلى هذه الصفحة.')
@section('content')
<div class="panel"><h1>غير مسموح بالوصول</h1><p>هذه الصفحة تتطلب إذنًا خاصًا. سجّل الدخول بحساب صاحب المكان إذا كان المكان يخصك.</p><div class="actions"><a class="btn primary" href="/">العودة إلى الرئيسية</a><a class="btn ghost" href="/owner">دخول أصحاب الأماكن</a></div></div>
@endsection
