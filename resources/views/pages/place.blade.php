@extends('layouts.app')
@section('title', $place->name.' - '.$place->category->name_ar.' - دليل الأماكن')
@section('description', $place->name.($place->area ? ' في '.$place->area->name_ar : '').'. '.($place->address_text ?? ''))
@push('head')<style>.file-drop{display:flex;align-items:center;gap:10px;border:1px dashed var(--line);border-radius:12px;padding:10px 14px;cursor:pointer;position:relative;margin:6px 0}.file-drop input[type=file]{position:absolute;inset:0;opacity:0;cursor:pointer;width:100%}</style>
<script type="application/ld+json">{!! json_encode(array_filter([
    '@context' => 'https://schema.org', '@type' => 'LocalBusiness', 'name' => $place->name,
    'address' => $place->address_text, 'telephone' => $place->phone, 'url' => $place->website,
    'geo' => $pinned ? ['@type' => 'GeoCoordinates', 'latitude' => (float) $place->latitude, 'longitude' => (float) $place->longitude] : null,
]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
@endpush
@section('content')
<div class="crumbs"><a href="/">الرئيسية</a> / <a href="/c/{{ $place->category->slug }}">{{ $place->category->name_ar }}</a>@if($place->area) / <a href="/g/{{ $place->governorate->slug }}/{{ $place->area->slug }}">{{ $place->area->name_ar }}</a>@endif</div>
<div class="panel">
    <h1 style="margin-top:0">{{ $place->name }}@if(! empty($featured))<span class="tag ad">مميز</span>@endif @if($place->hasBadge())<x-verified-badge :tier="$place->badgeLevel()" />@endif</h1>
    @if($place->hasBadge())<p class="muted" style="margin-top:0">{{ $place->badgeLevel() === 'gold' ? 'توثيق ذهبي (معيار أعلى) · ' : '' }}نشاط موثّق الهوية والسجل · اتوثّق في {{ $place->verified_at?->timezone(config('dalil.timezone'))->format('d/m/Y') }}</p>@endif
    <dl>
        <dt>التصنيف</dt><dd>{{ $place->category->name_ar }}</dd>
        @if($place->area)<dt>المنطقة</dt><dd>{{ $place->area->name_ar }}, {{ $place->governorate->name_ar }}</dd>@endif
        @if($place->address_text)<dt>العنوان</dt><dd>{{ $place->address_text }}</dd>@endif
        @if($place->phone)<dt>الهاتف</dt><dd><span class="ltr">{{ $place->phone }}</span></dd>@endif
        @if($place->website)<dt>الموقع</dt><dd><a href="{{ $place->website }}" rel="nofollow noopener">{{ $place->website }}</a></dd>@endif
    </dl>
    @if($openStatus)
        <p class="open-now {{ $openStatus['open'] ? 'is-open' : 'is-closed' }}"><strong>{{ $openStatus['open'] ? 'مفتوح الآن' : 'مغلق الآن' }}</strong>@if($openStatus['open']) · حتى {{ \Carbon\Carbon::createFromFormat('H:i', $openStatus['until'])->format('g:i') }} {{ $openStatus['until'] < '12:00' ? 'ص' : 'م' }}@endif</p>
        @php($names = [6 => 'السبت', 7 => 'الأحد', 1 => 'الاثنين', 2 => 'الثلاثاء', 3 => 'الأربعاء', 4 => 'الخميس', 5 => 'الجمعة'])
        <details class="hours"><summary>مواعيد العمل</summary><dl>
            @foreach($names as $d => $n)<dt>{{ $n }}</dt><dd>@if(empty($hours['weekly'][$d]))مغلق@else{{ collect($hours['weekly'][$d])->map(fn ($s) => 'من '.$s['open'].' إلى '.$s['close'])->implode(' ، ') }}@endif</dd>@endforeach
            @foreach($hours['exceptions'] as $e)<dt>{{ \Carbon\Carbon::parse($e['date'])->format('d/m/Y') }}</dt><dd>{{ $e['closed'] ? 'مغلق' : 'من '.$e['open'].' إلى '.$e['close'] }}@if($e['note']) · {{ $e['note'] }}@endif</dd>@endforeach
        </dl></details>
    @endif
    @unless($pinned)<div class="notice">هذا المكان ليس له موقع مثبّت على الخريطة بعد، لذلك لا يظهر في «الأقرب لي».</div>@endunless
    <div class="actions">
        @if($place->phone)<a class="btn primary small" href="tel:{{ $place->phone }}">اتصل</a>@endif
        @php($goldButtons = app(\App\Services\GoldFeatures::class)->placeHas($place, 'contact_buttons'))
        @if($place->whatsapp)<a class="btn {{ $goldButtons ? 'primary' : 'ghost' }} small" href="https://wa.me/{{ ltrim($place->whatsapp, '+') }}" rel="noopener">واتساب</a>@endif
        @if($goldButtons && $place->booking_url)<a class="btn primary small" href="{{ $place->booking_url }}" rel="nofollow noopener" target="_blank">احجز</a>@endif
        @if($pinned)<a class="btn ghost small" href="https://www.openstreetmap.org/directions?to={{ $place->latitude }},{{ $place->longitude }}" rel="noopener">اتجاهات</a>@endif
        <button class="btn ghost small" id="report">إبلاغ عن المكان</button>
    </div>
</div>
@if($menu->count())
<div class="panel" id="menu"><h2 style="margin-top:0">القائمة والأسعار</h2>
    @foreach($menu as $m)<div style="display:flex;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid var(--line)"><div><strong>{{ $m->name }}</strong>@if($m->description)<div class="muted">{{ $m->description }}</div>@endif</div>@if($m->price_minor !== null)<div>{{ rtrim(rtrim(number_format($m->price_minor / 100, 2, '.', ''), '0'), '.') }} ج.م</div>@endif</div>@endforeach
</div>
@endif
@if($offers->count())
<div class="panel" id="offers"><h2 style="margin-top:0">العروض والخصومات</h2>
    @foreach($offers as $o)<div style="padding:8px 0;border-bottom:1px solid var(--line)"><strong>{{ $o->title }}</strong>@if($o->description)<div class="muted">{{ $o->description }}</div>@endif @if($o->starts_on || $o->ends_on)<div class="muted">@if($o->starts_on)من {{ $o->starts_on->format('d/m/Y') }}@endif @if($o->ends_on)حتى {{ $o->ends_on->format('d/m/Y') }}@endif</div>@endif</div>@endforeach
</div>
@endif
@if($branches->count())
<div class="panel" id="branches"><h2 style="margin-top:0">الفروع</h2>
    @foreach($branches as $b)<div style="padding:8px 0;border-bottom:1px solid var(--line)"><a href="/places/{{ $b->id }}"><strong>{{ $b->name }}</strong></a>@if($b->area)<div class="muted">{{ $b->area->name_ar }}@if($b->governorate)، {{ $b->governorate->name_ar }}@endif</div>@endif</div>@endforeach
</div>
@endif
@if($photos->count())
<div class="panel"><h2 style="margin-top:0">الصور</h2><div id="gallery">
    @foreach($photos as $ph)<a href="/storage/{{ $ph->storage_key }}" target="_blank" rel="noopener"><img src="/storage/{{ $ph->storage_key }}" alt="{{ $place->name }}" loading="lazy"></a>@endforeach
</div></div>
@endif
<div class="panel" id="reviews">
    <h2 style="margin-top:0">التقييمات @if($ratingCount)<span class="muted">({{ $ratingAvg }} من 5 · {{ $ratingCount }} تقييم)</span>@endif</h2>
    <div id="review-list">
    @forelse($reviews as $r)
        <div class="review">
            <div><strong class="stars">{{ str_repeat('★', $r->rating) }}{{ str_repeat('☆', 5 - $r->rating) }}</strong> <span class="muted">{{ $r->user?->name ?? 'مستخدم' }} · {{ $r->created_at->format('d/m/Y') }}</span></div>
            @if($r->body)<p>{{ $r->body }}</p>@endif
            @if($r->owner_reply)<p class="reply {{ ($officialReply ?? false) ? 'official' : '' }}"><strong>{{ ($officialReply ?? false) ? 'رد رسمي من صاحب المكان' : 'رد صاحب المكان' }}:</strong> {{ $r->owner_reply }}</p>@endif
            <button class="btn ghost small rv-report" data-id="{{ $r->id }}">إبلاغ</button>
        </div>
    @empty
        <p class="muted">لا توجد تقييمات بعد. كن أول من يقيّم.</p>
    @endforelse
    </div>
    <div id="review-form" class="hidden" style="margin-top:10px;border-top:1px solid var(--line);padding-top:10px">
        <div class="actions" style="margin-top:0">
            <select id="rv-rating" aria-label="التقييم">
                <option value="5">5 نجوم</option><option value="4">4 نجوم</option><option value="3">3 نجوم</option><option value="2">نجمتين</option><option value="1">نجمة</option>
            </select>
        </div>
        <textarea id="rv-body" maxlength="1000" placeholder="اكتب تقييمك"></textarea>
        <div class="actions"><button class="btn primary small" id="rv-send">أرسل التقييم</button></div>
        <p class="meta">يظهر التقييم بعد المراجعة. تقييم واحد لكل مستخدم لكل مكان.</p>
    </div>
    <p class="meta" id="review-msg" role="alert"></p>
    <p id="review-login" class="muted hidden"><a href="/owner">سجّل دخولك</a> حتى تكتب تقييمًا.</p>
    <div id="photo-form" class="hidden" style="margin-top:10px;border-top:1px solid var(--line);padding-top:10px">
        <strong>أضِف صورة للمكان</strong>
        <label class="file-drop" id="ph-drop">
            <input type="file" id="ph-file" accept="image/jpeg,image/png,image/webp" capture="environment">
            <span class="btn ghost small">اختر صورة</span>
            <span class="meta" id="ph-name">لم تُختَر صورة</span>
        </label>
        <label style="display:block;margin:6px 0"><input type="checkbox" id="ph-consent" style="width:auto"> أوافق على نشر الصورة على صفحة المكان</label>
        <div class="actions" style="margin:0"><button class="btn ghost small" id="ph-send">أرسل الصورة</button></div>
        <p class="meta">الصورة تظهر بعد المراجعة.</p>
        <p class="meta" id="photo-msg" role="alert"></p>
    </div>
</div>
@if($pinned)<div id="map" data-lat="{{ $place->latitude }}" data-lng="{{ $place->longitude }}"></div>@endif
@endsection
@push('head')<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<style>#gallery{display:flex;gap:8px;flex-wrap:wrap}#gallery img{width:110px;height:110px;object-fit:cover;border-radius:8px}.review{border-top:1px solid var(--line);padding:10px 0}.review p{margin:6px 0}.review .reply{background:var(--bg);border-radius:8px;padding:8px}.review .reply.official{background:var(--bg);border-inline-start:3px solid #0f766e;padding-inline-start:8px}.review .reply.official strong{color:#0f766e}.stars{color:#b45309;letter-spacing:2px}#rv-body{width:100%;min-height:80px;margin:6px 0}</style>@endpush
@push('scripts')
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="/js/api.js"></script>
<script src="/js/reviews.js" data-place="{{ $place->id }}"></script>
<script src="/js/photos.js" data-place="{{ $place->id }}"></script>
<script>
const m=document.getElementById('map');
if(m&&window.L){const lat=+m.dataset.lat,lng=+m.dataset.lng,map=L.map('map',{scrollWheelZoom:false}).setView([lat,lng],16);
L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'© OpenStreetMap'}).addTo(map);L.marker([lat,lng]).addTo(map);}
document.querySelectorAll('.actions a').forEach(a=>{
 const k=a.href.startsWith('tel:')?'call':a.href.includes('wa.me')?'whatsapp':a.href.includes('directions')?'directions':null;
 if(k)a.addEventListener('click',()=>{try{navigator.sendBeacon('/api/places/{{ $place->id }}/events',new Blob([JSON.stringify({kind:k})],{type:'application/json'}));}catch(x){}});
});
document.getElementById('report').onclick=async()=>{const reason=prompt('ما المشكلة في هذا المكان؟');if(!reason)return;
const r=await fetch('/api/places/{{ $place->id }}/reports',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({reason})});
alert(r.ok?'تم إرسال البلاغ، شكرًا.':'تعذّر إرسال البلاغ.');};
</script>
@endpush
