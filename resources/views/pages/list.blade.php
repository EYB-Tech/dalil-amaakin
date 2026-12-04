@extends('layouts.app')
@section('title', $title.' - دليل الأماكن')
@section('description', $description)
@section('content')
<div class="crumbs"><a href="/">الرئيسية</a>@isset($crumb) / {{ $crumb }}@endisset</div>
<h1>{{ $title }}</h1>
@isset($filters)<div class="chips" style="margin-bottom:14px">@foreach($filters as $f)<a class="chip {{ $f['on'] ? 'on' : '' }}" href="{{ $f['url'] }}">{{ $f['label'] }}</a>@endforeach</div>@endisset
@forelse($places as $p)
    @include('pages._place_card', ['p' => $p])
@empty
    <div class="notice">لا توجد أماكن منشورة هنا بعد.</div>
@endforelse
@endsection
