@extends('layouts.app')
@section('content')
<section class="hero">
    <h1>اعرف أقرب مكان ليك</h1>
    <p>مطاعم، صيدليات، خدمات. بالمسافة والعنوان ورقم التليفون.</p>
    <a class="btn" href="/nearby">الأقرب ليا</a>
</section>
@if($governorates->isEmpty())
    <div class="notice">لسه مفيش محافظة متفعّلة. الدليل هيفتح بمحافظة واحدة الأول.</div>
@endif
<h2>التصنيفات</h2>
<div class="grid">
    @foreach($categories as $c)<a class="tile" href="/c/{{ $c->slug }}">{{ $c->name_ar }}</a>@endforeach
</div>
@foreach($governorates as $g)
    <h2>{{ $g->name_ar }}</h2>
    <div class="chips">
        @foreach($g->areas as $a)<a class="chip" href="/g/{{ $g->slug }}/{{ $a->slug }}">{{ $a->name_ar }}</a>@endforeach
        <a class="chip" href="/g/{{ $g->slug }}">كل {{ $g->name_ar }}</a>
    </div>
@endforeach
@endsection
