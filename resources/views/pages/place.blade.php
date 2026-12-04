@extends('layouts.app')
@section('title', $place->name.' - '.$place->category->name_ar.' - دليل الأماكن')
@section('description', $place->name.($place->area ? ' في '.$place->area->name_ar : '').'. '.($place->address_text ?? ''))
@push('head')
<script type="application/ld+json">{!! json_encode(array_filter([
    '@context' => 'https://schema.org', '@type' => 'LocalBusiness', 'name' => $place->name,
    'address' => $place->address_text, 'telephone' => $place->phone, 'url' => $place->website,
    'geo' => $pinned ? ['@type' => 'GeoCoordinates', 'latitude' => (float) $place->latitude, 'longitude' => (float) $place->longitude] : null,
]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
@endpush
@section('content')
<div class="crumbs"><a href="/">الرئيسية</a> / <a href="/c/{{ $place->category->slug }}">{{ $place->category->name_ar }}</a>@if($place->area) / <a href="/g/{{ $place->governorate->slug }}/{{ $place->area->slug }}">{{ $place->area->name_ar }}</a>@endif</div>
<div class="panel">
    <h1 style="margin-top:0">{{ $place->name }}@if($place->hasBadge())<x-verified-badge :tier="$place->badgeLevel()" />@endif</h1>
    @if($place->hasBadge())<p class="muted" style="margin-top:0">{{ $place->badgeLevel() === 'gold' ? 'توثيق ذهبي (معيار أعلى) · ' : '' }}نشاط موثّق الهوية والسجل · اتوثّق في {{ $place->verified_at?->timezone(config('dalil.timezone'))->format('Y/m/d') }}</p>@endif
    <dl>
        <dt>التصنيف</dt><dd>{{ $place->category->name_ar }}</dd>
        @if($place->area)<dt>المنطقة</dt><dd>{{ $place->area->name_ar }}, {{ $place->governorate->name_ar }}</dd>@endif
        @if($place->address_text)<dt>العنوان</dt><dd>{{ $place->address_text }}</dd>@endif
        @if($place->phone)<dt>التليفون</dt><dd class="ltr">{{ $place->phone }}</dd>@endif
        @if($place->website)<dt>الموقع</dt><dd><a href="{{ $place->website }}" rel="nofollow noopener">{{ $place->website }}</a></dd>@endif
    </dl>
    @if($openStatus)
        <p class="open-now {{ $openStatus['open'] ? 'is-open' : 'is-closed' }}"><strong>{{ $openStatus['open'] ? 'مفتوح دلوقتي' : 'مقفول دلوقتي' }}</strong>@if($openStatus['open']) · لحد {{ \Carbon\Carbon::createFromFormat('H:i', $openStatus['until'])->format('g:i') }} {{ $openStatus['until'] < '12:00' ? 'ص' : 'م' }}@endif</p>
        @php($names = [6 => 'السبت', 7 => 'الأحد', 1 => 'الاتنين', 2 => 'التلات', 3 => 'الأربع', 4 => 'الخميس', 5 => 'الجمعة'])
        <details class="hours"><summary>مواعيد العمل</summary><dl>
            @foreach($names as $d => $n)<dt>{{ $n }}</dt><dd>@if(empty($hours['weekly'][$d]))مقفول@else{{ collect($hours['weekly'][$d])->map(fn ($s) => 'من '.$s['open'].' إلى '.$s['close'])->implode(' ، ') }}@endif</dd>@endforeach
            @foreach($hours['exceptions'] as $e)<dt>{{ $e['date'] }}</dt><dd>{{ $e['closed'] ? 'مقفول' : 'من '.$e['open'].' إلى '.$e['close'] }}@if($e['note']) · {{ $e['note'] }}@endif</dd>@endforeach
        </dl></details>
    @endif
    @unless($pinned)<div class="notice">المكان ده لسه ملوش موقع مثبّت على الخريطة، فمش بيظهر في «الأقرب ليا».</div>@endunless
    <div class="actions">
        @if($place->phone)<a class="btn primary small" href="tel:{{ $place->phone }}">اتصل</a>@endif
        @if($place->whatsapp)<a class="btn ghost small" href="https://wa.me/{{ ltrim($place->whatsapp, '+') }}" rel="noopener">واتساب</a>@endif
        @if($pinned)<a class="btn ghost small" href="https://www.openstreetmap.org/directions?to={{ $place->latitude }},{{ $place->longitude }}" rel="noopener">اتجاهات</a>@endif
        <button class="btn ghost small" id="report">إبلاغ عن المكان</button>
    </div>
</div>
@if($pinned)<div id="map" data-lat="{{ $place->latitude }}" data-lng="{{ $place->longitude }}"></div>@endif
@endsection
@push('head')<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">@endpush
@push('scripts')
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
const m=document.getElementById('map');
if(m&&window.L){const lat=+m.dataset.lat,lng=+m.dataset.lng,map=L.map('map',{scrollWheelZoom:false}).setView([lat,lng],16);
L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'© OpenStreetMap'}).addTo(map);L.marker([lat,lng]).addTo(map);}
document.getElementById('report').onclick=async()=>{const reason=prompt('إيه المشكلة في المكان ده؟');if(!reason)return;
const r=await fetch('/api/places/{{ $place->id }}/reports',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({reason})});
alert(r.ok?'وصلنا البلاغ، شكرًا.':'مقدرناش نبعت البلاغ.');};
</script>
@endpush
