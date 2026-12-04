<a class="card" href="/places/{{ $p->id }}" style="color:inherit;text-decoration:none">
    <div>
        <h3>{{ $p->name }}@if($p->verified_until && $p->verified_until->isFuture())<span class="badge">موثّق</span>@endif</h3>
        <div class="meta">{{ $p->category->name_ar }}@if($p->area) · {{ $p->area->name_ar }}@endif @if($p->address_text) · {{ $p->address_text }}@endif</div>
    </div>
    @if($p->phone)<span class="meta ltr">{{ $p->phone }}</span>@endif
</a>
