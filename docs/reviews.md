# Reviews, owner replies and reports

PRD section 16. A registered user posts one review per place. Reviews wait in the manual
queue before they show. The owner replies or reports but never deletes.

## API

- `POST /api/places/{place}/reviews` (signed-in, any role; throttled 5/hour per user and
  15/hour per IP): `{rating: 1..5, body?: <=1000}` → 201 `{id, status: "pending"}`.
  404 unless the place is published. 403 when the owner reviews their own place.
  422 for a second review by the same user, a link in the body, or a blocked word.
- `GET /api/places/{place}/reviews` (owner of the place): every review, any status.
- `PUT /api/places/{place}/reviews/{review}/reply` (owner): `{reply: <=1000}` sets or
  edits `owner_reply` + `owner_reply_at`. There is no delete route for owners.
- `POST /api/reviews/{review}/report` (anyone, even visitors; throttled 20/hour per IP):
  `{reason: <=500}` → a report row with `review_id`, shown in the same queue.
- `GET /api/admin/queue` (reviewer/admin): claims, edits, KYC (reviewer only), pending
  reviews and open reports, oldest first.
- `POST /api/admin/reviews/{review}/decision` `{decision: approve|reject, reason?}`:
  approve publishes, reject needs a reason and hides the review.
- `POST /api/admin/reports/{report}/decision` `{decision: actioned|dismissed, reason?}`:
  actioned removes the reported review (status `removed`), dismissed keeps it.
  A reviewer cannot moderate content on a place they own (403).

`review.created`, `review.moderated`, `review.replied`, `review.reported` and
`report.decided` are audited with actor, before/after and IP.

## Spam filter

Links (`http://`, `https://`, `www.`) are always refused. A configurable word list
(`REVIEW_SPAM_WORDS`, comma separated, case-insensitive) refuses matching bodies before
the queue. The manual queue is the real control; the list stays short on purpose.

## Display

The place page and `GET /api/places/{place}` show only published reviews with
`rating_avg` and `rating_count`, newest first, with the author name and the owner reply.
The owner screen `/owner/reviews/{place}` lists every status with a reply box and a
report button. The reviewer queue page `/admin/queue` renders reviews and reports with
approve/reject and actioned/dismissed.
