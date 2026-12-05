# Photos

PRD section 16. Owner photos and visitor photos both wait in the manual queue
before they show. Visitor photos need an explicit publish consent.

## API

- `POST /api/places/{place}/photos` (signed-in; throttled 20/hour per user and
  60/hour per IP): multipart `photo` (JPEG/PNG/WebP, max 5 MB). `consent` is
  required and must be accepted for visitors; owners need none. The source is
  detected server-side (owner vs visitor), never from the request.
  404 unless the place is published. New photos are `pending`.
- `GET /api/admin/queue`: pending photos show as type `photo` with the image
  and the source, oldest first.
- `POST /api/admin/photos/{photo}/decision` `{decision: approve|reject, reason?}`:
  approve publishes, reject needs a reason and deletes the file.
  A reviewer cannot moderate photos on a place they own (403).

`photo.uploaded` and `photo.moderated` are audited. Files live on the public
disk under `photos/{place_id}/`; only published photos render on the place
page and in `GET /api/places/{place}`.
