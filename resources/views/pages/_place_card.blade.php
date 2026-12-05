<a class="card" href="/places/{{ $p->id }}"@if(! empty($isFeatured)) data-fc="{{ $p->id }}"@endif style="color:inherit;text-decoration:none">
    <div>
        <h3>{{ $p->name }}@if(! empty($isFeatured))<span class="tag ad">مميز</span>@endif @if($p->hasBadge())<x-verified-badge :tier="$p->badgeLevel()" />@endif</h3>
        <div class="meta">{{ $p->category->name_ar }}@if($p->area) · {{ $p->area->name_ar }}@endif @if($p->address_text) · {{ $p->address_text }}@endif</div>
    </div>
    @if($p->phone)<span class="meta ltr">{{ $p->phone }}</span>@endif
</a>
