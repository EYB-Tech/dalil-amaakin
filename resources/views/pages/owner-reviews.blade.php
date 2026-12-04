@extends('layouts.app')
@section('title', 'التقييمات - دليل الأماكن')
@section('content')
<div class="crumbs"><a href="/owner">لصاحب مكان</a> / التقييمات</div>
<h1 id="name">التقييمات</h1>
<div id="gate" class="notice hidden"></div>
<div id="app" class="hidden">
    <div class="notice">تقدر ترد على أي تقييم أو تبلّغ عنه. حذف التقييمات بيتم عن طريق المراجعة بس.</div>
    <div id="list"></div>
    <p class="meta" id="msg" role="alert"></p>
</div>
@endsection
@push('head')<style>.review{border-top:1px solid var(--line);padding:10px 0}.review p{margin:6px 0}.review .reply{background:var(--bg);border-radius:8px;padding:8px}.stars{color:#b45309;letter-spacing:2px}.review textarea{width:100%;min-height:60px;margin:6px 0}</style>@endpush
@push('scripts')
<script src="/js/api.js"></script>
<script src="/js/owner-reviews.js"></script>
@endpush
