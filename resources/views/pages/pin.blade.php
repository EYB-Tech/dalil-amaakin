@extends('layouts.app')
@section('title', 'تثبيت موقع المكان - دليل الأماكن')
@push('head')<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">@endpush
@section('content')
<div class="crumbs"><a href="/owner">لصاحب مكان</a> / تثبيت الموقع</div>
<h1 id="name">تثبيت موقع المكان</h1>
<div class="notice">قد يبتعد الـGPS داخل المباني بمقدار 30 إلى 50 مترًا. قِف في المكان، اضغط «اقترح من الـGPS»، ثم حرّك الدبوس بيدك إلى مدخل المكان وأكّد.</div>
<div id="map"></div>
<div class="panel"><div id="coords" class="meta">اضغط على الخريطة أو اسحب الدبوس.</div>
<div class="actions"><button class="btn ghost small" id="gps">اقترح من الـGPS</button><button class="btn primary small" id="confirm" disabled>أكّد الموقع</button></div>
<p id="msg" class="meta"></p></div>
@endsection
@push('scripts')
<script src="/js/api.js"></script>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
const id={{ (int) request()->route('place') }},$=(i)=>document.getElementById(i);
const map=L.map('map').setView([30.0444,31.2357],14);L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'© OpenStreetMap'}).addTo(map);
let marker=null;
function put(lat,lng){if(!marker){marker=L.marker([lat,lng],{draggable:true}).addTo(map);marker.on('dragend',()=>put(marker.getLatLng().lat,marker.getLatLng().lng));}else marker.setLatLng([lat,lng]);
 $('coords').textContent=`الموقع المختار: ${lat.toFixed(6)}, ${lng.toFixed(6)}`;$('confirm').disabled=false;}
map.on('click',(e)=>put(e.latlng.lat,e.latlng.lng));
$('gps').onclick=()=>navigator.geolocation?navigator.geolocation.getCurrentPosition((p)=>{map.setView([p.coords.latitude,p.coords.longitude],18);put(p.coords.latitude,p.coords.longitude);},()=>{$('msg').textContent='لا يوجد إذن للموقع. اضغط على الخريطة لتحديد مكان المحل.';},{enableHighAccuracy:true,timeout:8000}):0;
$('confirm').onclick=async()=>{const {lat,lng}=marker.getLatLng();try{const d=await api.call('PUT',`/places/${id}/location`,{latitude:lat,longitude:lng});
 $('msg').textContent=d.needs_review?`الفرق عن الموقع المسجّل ${d.drift_m} متر، لذلك سيذهب التعديل للمراجعة ولن يظهر المكان مؤقتًا في «الأقرب».`:'تم الإرسال للمراجعة. سيظهر في «الأقرب» بعد الاعتماد.';$('confirm').disabled=true;}
 catch(x){$('msg').textContent=x.status===403?'هذا المكان غير مسجّل باسمك.':x.status===401?'سجّل الدخول أولًا من صفحة صاحب المكان.':'حدثت مشكلة.';}};
(async()=>{try{const d=await (await fetch('/api/places/'+id)).json();if(d.data){$('name').textContent='تثبيت موقع: '+d.data.name;if(d.data.latitude){map.setView([d.data.latitude,d.data.longitude],16);L.circleMarker([d.data.latitude,d.data.longitude],{radius:8,color:'#b45309'}).addTo(map).bindTooltip('الموقع المسجّل حاليًا');}}}catch(e){}})();
</script>
@endpush
