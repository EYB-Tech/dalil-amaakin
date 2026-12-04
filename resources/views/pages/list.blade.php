@extends('layouts.app')
@section('title', $title.' - دليل الأماكن')
@section('description', $description)
@section('content')
<div class="crumbs"><a href="/">الرئيسية</a>@isset($crumb) / {{ $crumb }}@endisset</div>
<h1>{{ $title }}</h1>
@isset($filters)<div class="chips" style="margin-bottom:14px">@foreach($filters as $f)<a class="chip {{ $f['on'] ? 'on' : '' }}" href="{{ $f['url'] }}">{{ $f['label'] }}</a>@endforeach</div>@endisset
@if(isset($featured) && $featured->isNotEmpty())
<section class="featured-strip" aria-label="مميز">
    <div class="meta">مميز: مساحة إعلانية، ولا تغيّر ترتيب النتائج أدناه.</div>
    @foreach($featured as $p)
        @include('pages._place_card', ['p' => $p, 'isFeatured' => true])
    @endforeach
</section>
@endif
@forelse($places as $p)
    @include('pages._place_card', ['p' => $p])
@empty
    <div class="notice">لا توجد أماكن منشورة هنا بعد.</div>
@endforelse
@endsection
