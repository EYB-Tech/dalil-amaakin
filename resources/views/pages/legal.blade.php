@extends('layouts.app')
@section('title', $document['title'].' - دليل الأماكن')
@if($document['is_draft'])
@push('head')<meta name="robots" content="noindex,nofollow">@endpush
@endif
@section('content')
<article class="legal">
    <h1>{{ $document['title'] }}</h1>
    <p class="meta">النسخة {{ $document['version'] }}</p>

    @if($document['is_draft'])
        <div class="legal-draft" role="status">
            <strong>مسودة غير منشورة.</strong>
            <p style="margin:6px 0 0">هذا النص معروض للمراجعة فقط ولا يُحتسب إعلانًا للعميل، ولا يظهر في محركات البحث ولا في تذييل الموقع.</p>
            @if($document['unresolved'] !== [])
                <p style="margin:10px 0 0"><strong>قرارات مطلوبة قبل النشر:</strong></p>
                <ul style="margin:6px 0 0">
                    @foreach($document['unresolved'] as $key => $label)
                        <li>{{ $label }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    <div class="legal-body">
        {!! $document['html'] !!}
    </div>

    @if($otherDocuments !== [])
        <nav class="legal-nav">
            @foreach($otherDocuments as $other)
                @if($other['key'] !== $document['key'])
                    <a href="{{ $other['route'] }}">{{ $other['title'] }}</a>
                @endif
            @endforeach
        </nav>
    @endif
</article>
@endsection
