# KYC and the verified badge (phase 2, backend)

The capture screen is `/owner/verify/{place}` (camera only, no file input anywhere). The rest is API and scheduled jobs.

## Flow

1. Owner (role `owner`, approved claim on the place) `POST /api/kyc/submissions` with `place_id`, `tier` (`basic` or `verified`), `consent` and `consent_version`. Consent version, time and IP are stored.
2. `POST /api/kyc/submissions/{id}/files` once per capture: JSON `{kind, image (data URL), capture_meta{width,height,bytes,sharpness,glare}}`. Multipart is refused with 415 on every KYC route. The server re-checks type, size, dimensions, that the reported size matches the bytes, sharpness and glare, and that one image is not used for two documents.
3. `POST /api/kyc/submissions/{id}/submit` with the ID number, name on the ID and, for `verified`, register number, tax number and business name. Numbers are normalised, hashed (HMAC-SHA256, purpose-prefixed) and dropped. They are never stored or logged.
4. Reviewer (role `reviewer` only) works the queue: `GET /api/admin/queue`, `GET /api/admin/kyc/{id}`, `POST /api/admin/kyc/{id}/decision`, `POST /api/admin/kyc/{id}/revoke`.

Required captures: `basic` = id_front, id_back, selfie. `verified` adds tax_card and commercial_register. `business_owner_id` is optional for `verified`.

## Consent is fail-closed

`KYC_CONSENT_VERSION` must name a consent text approved by a lawyer. While it is empty the API answers 503 and nothing is collected. The text itself is not in this repository.

## Duplicate prevention

Same ID hash or same register hash on another live submission (under_review, needs_more, verified):

- different business account: shown to the reviewer and blocks approval (checklist item 7, automatic);
- same business account (one person, two places): shown, does not block.

The database also refuses the same ID or register number twice in flight on one place. Image reuse across accounts (same SHA-256) is shown as an alert.

## Approval rules (server side)

Needs: face_matches, id_valid, no_tampering = yes; no duplicate block; all captures present; the reviewer typed the ID number they read off the card and it hashes to the owner's entry (then it is dropped); the reviewer opened every current image. `verified` tier also needs names_match, place_matches and a callback recorded as `reached_confirmed`. Rejection and needs_more need a reason code from `App\Enums\KycReasonCode`. Every decision is a row in `review_decisions` with all checklist items, append-only.

## Images

Private disk `kyc` (`KYC_DISK`, `KYC_STORAGE_ROOT`), AES-256 encrypted with the app key before writing, random storage keys, no public URL. Reviewer links are signed, expire in 5 minutes, and are bound to the reviewer and the login token that requested them. Each open writes `file_access_log` before any byte is sent. The admin role has no route to images.

## Retention

`kyc:purge-files` (hourly) deletes images at `files_delete_after`: 30 days after a decision, 7 days after an unfinished draft was started. It keeps the decision, checklist, reviewer and hashes. It exits non-zero and logs critical when anything fails. `kyc:purge-files --check` (daily 06:00) fails when a deletion is more than 24 hours late. Point your monitor at the exit code of both. `kyc:expire` (daily) marks past-validity verifications as expired. The scheduler needs `* * * * * php artisan schedule:run` in cPanel cron.

Not covered: backups. Make sure backups of the `kyc` storage directory expire on a short, known schedule.

## Badge

`places.hasBadge()` is true only while `verified_until` is in the future and `badge_suspended_at` is empty. It is computed from timestamps, so expiry needs no job. Granted on approval of a `verified` request (365 days). Suspended when an approved edit changes name, phone or location, or when the address changes; the place stays published. A newly approved `verified` request restores it and replaces the earlier approval. A reviewer can revoke it with a reason code. Not built: removal after a confirmed report (no report decision flow exists yet).

## SLA

The review time is the `review_hours` service level (default 48, edited in `/admin/settings`, see `docs/service-levels.md`) and counts working hours; Friday and Saturday are skipped (Africa/Cairo). The queue shows `sla_due_at`, minutes left, and `ok`, `due_soon` (12 h) or `breached`.

## Decisions taken here (change by config or say so)

Retention 30 days, validity 365 days, SLA 48 working hours: the PRD's proposals, all in `config/dalil.php`.

## Capture screen (phase 2b)

`public/js/verify.js` + `public/js/capture-quality.js`. Flow: tier and consent (text served by `GET /api/kyc/submissions/consent` from `KYC_CONSENT_FILE`, version from `KYC_CONSENT_VERSION`; either missing is a 503 and the page says verification is not open) -> one live camera step per document -> numbers form -> done.

On the device, before anything is sent: `getUserMedia` (rear camera for documents, front for the selfie), a live check every 450 ms (variance of the Laplacian on luma downscaled to 640 px, near-white pixel share as glare, minimum size). The shoot button stays off until the frame passes. The frame is drawn on a canvas, capped at 1600 px on the long side, sent as a JPEG data URL with the measured `capture_meta`. Limits come from the server (`capture` in the consent response), so there is one source. Glare is not checked on the selfie. The server still re-checks size, type and sharpness, and rejects the same image for two documents. The page never reads the visitor's location. If the camera is denied there is no file fallback by design.

`node --test tests/js/capture-quality.test.cjs` covers the measurement functions.

## Gold tier

Proposal only, see `docs/gold-tier.md`. The icon and `badge_tier` exist; requests for gold are refused.
