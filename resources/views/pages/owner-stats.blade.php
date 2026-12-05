@extends('layouts.app')
@section('title', 'الإحصائيات - دليل الأماكن')
@section('content')
<div class="crumbs"><a href="/owner">لصاحب مكان</a> / الإحصائيات</div>
<h1 id="name">الإحصائيات</h1>
<div id="gate" class="notice hidden"></div>
<div id="app" class="hidden">
    <div class="notice">آخر 30 يومًا. الأرقام مجمّعة، ولا تُظهر أي بيانات عن الزائر.</div>
    <div class="stats" id="counters"></div>
    <h2>أكثر كلمات البحث</h2>
    <div id="terms"></div>
    <p class="meta" id="msg" role="alert"></p>
</div>
@endsection
@push('head')<style>.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin:10px 0}.stat{display:flex;flex-direction:column;align-items:center;justify-content:center;white-space:nowrap;border:1px solid var(--line);background:var(--bg);border-radius:12px;padding:8px 4px;margin:0}.stat b{font-size:18px}.term{display:flex;justify-content:space-between;gap:10px;border-top:1px solid var(--line);padding:8px 0}.term b{color:var(--muted)}@media(max-width:640px){.stats{grid-template-columns:repeat(2,1fr)}}</style>@endpush
@push('scripts')
<script src="/js/api.js"></script>
<script src="/js/owner-stats.js"></script>
@endpush
