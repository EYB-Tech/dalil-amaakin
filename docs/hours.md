# Working hours and "open now" (phase 3a)

Tables `place_hours` and `place_hour_exceptions` (phase 0 schema). Weekday is ISO (1 = Monday ... 7 = Sunday), times are Africa/Cairo wall clock, up to two slots a day.

- A slot that closes earlier than it opens runs past midnight. The tail counts for the next morning, so 10:00 to 02:00 on Sunday is open at 01:30 on Monday. The DB refuses equal times, so an all-day slot is `00:00` to `23:59` and the service reads `23:59` as midnight.
- An exception row for a date replaces that day's weekly slots (closed, or one special slot). A closed holiday also stops the overnight tail of the day before it from carrying into it.
- `OpeningHours::status()` is computed on the server. A place with no hours has status `null`: no label, and it never matches the open filter.
- `PUT /api/places/{id}/hours` (owner of the place) replaces the schedule in one transaction and writes `place.hours_updated` to the audit log with counts only. Hours are the owner's own data and are not reviewed, unlike name, phone and pin.
- `GET /api/places/nearby?open_now=1` fetches up to 300 candidates by distance, keeps the open ones, then cuts to the limit. Each result carries `open_now` and `open_until`.
- Not built yet: the owner screen for editing hours (the API exists), photos, reviews, dashboard counters, Featured, manual billing.
