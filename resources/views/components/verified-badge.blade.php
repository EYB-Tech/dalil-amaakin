@props(['tier' => 'verified'])
@if($tier === 'gold')
<span class="vbadge vbadge--gold" role="img" aria-label="موثّق ذهبي - Gold verified" title="موثّق ذهبي"><svg viewBox="0 0 24 24" width="1em" height="1em" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="12" fill="currentColor"/><circle cx="12" cy="12" r="9.2" fill="none" stroke="#fff" stroke-width="1.3"/><path d="M7.3 12.6l3.1 3.1 6.3-6.6" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
@else
<span class="vbadge" role="img" aria-label="موثّق - Verified" title="موثّق"><svg viewBox="0 0 24 24" width="1em" height="1em" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="12" fill="currentColor"/><path d="M7 12.5l3.3 3.3L17 9" fill="none" stroke="#fff" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
@endif
