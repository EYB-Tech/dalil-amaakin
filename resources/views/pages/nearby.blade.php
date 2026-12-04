@extends('layouts.app')
@section('title', 'الأقرب ليا - دليل الأماكن')
@section('content')
<h1>الأقرب ليا</h1>
<div class="panel" id="start">
    <p style="margin-top:0">هنطلب إذن الموقع مرة واحدة. موقعك بيتستخدم للبحث بس، ومش بنخزّنه.</p>
    <button class="btn primary" id="go">حدّد موقعي</button>
    <label class="opt" style="margin-top:14px"><input type="checkbox" id="open" style="width:auto;margin-inline-end:8px"> مفتوح دلوقتي بس</label>
    <div class="chips" style="margin-top:14px" id="cats">
        <button class="chip on" data-cat="">الكل</button>
        @foreach($categories as $c)<button class="chip" data-cat="{{ $c->id }}">{{ $c->name_ar }}</button>@endforeach
    </div>
</div>

{{-- Mandatory fallback: rendered by the server so it works even if scripts fail. JS reveals it the moment location is denied, times out or is too coarse. --}}
<section class="panel hidden" id="fallback">
    <h2 style="margin-top:0" id="fb-title">اختار منطقتك</h2>
    <p class="meta" id="fb-why" style="margin-top:0"></p>
    @forelse($governorates as $g)
        <div style="margin-bottom:10px"><strong>{{ $g->name_ar }}</strong></div>
        <div class="chips" style="margin-bottom:14px">
            @foreach($g->areas as $a)<a class="chip" href="/g/{{ $g->slug }}/{{ $a->slug }}">{{ $a->name_ar }}</a>@endforeach
            <a class="chip" href="/g/{{ $g->slug }}">كل {{ $g->name_ar }}</a>
        </div>
    @empty
        <div class="notice">لا توجد محافظة مفعّلة بعد.</div>
    @endforelse
</section>
<noscript><div class="notice">فعّل JavaScript لاستخدام تحديد الموقع، أو اختار منطقتك من <a href="/">الرئيسية</a>.</div></noscript>

<div id="status" class="notice hidden"></div>
<div id="results"></div>
@endsection
@push('scripts')<script src="/js/nearby.js"></script>@endpush
