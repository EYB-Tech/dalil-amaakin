<?php

return [
    // Business-facing timezone (opening hours, "open now"). Storage and app.timezone stay UTC.
    'timezone' => 'Africa/Cairo',

    // First governorate switched on by the seeder (owner decision, 5 Dec 2026). Others: `php artisan dalil:governorate <slug>`.
    'launch_governorate' => 'aswan',

    'review' => [
        // Words that reject a review before the manual queue (case-insensitive). Kept empty by default:
        // links are always refused and the manual queue is the real control (PRD section 16).
        'spam_words' => array_filter(array_map('trim', explode(',', (string) env('REVIEW_SPAM_WORDS', '')))),
    ],

    // Gold tier (higher than blue). Every criterion and every feature is its own switch, so one can change without
    // touching the rest. Nothing paid, priced or search-ranked lives here: Featured stays a separate, unapproved item.
    'gold' => [
        'open' => env('GOLD_OPEN', false),
        'validity_months' => 12,
        'seasoning_days' => 90,
        'clean_report_days' => 180,
        'criteria' => [
            'blue_valid' => true,
            'seasoning_clean' => true,
            'commercial_register' => true,
            'premises_proof' => true,
            'second_callback' => true,
            'site_ownership' => true,
        ],
        // Drop rules. Each one is its own switch: an upheld report ends gold, and gold is announced for renewal this
        // many days before gold_until. Blue is never touched by either.
        'rules' => [
            'report_ends_gold' => true,
            'renewal_notice_days' => 30,
        ],
        // The nine approved gold features (owner decision, 5 Dec 2026). Each one is its own switch. These are the defaults;
        // an admin flips the live values in /admin/settings (settings table, `gold.feature.<key>`). Turning one off
        // hides it and rejects its endpoints; nothing else depends on it. Featured is NOT one of them.
        'features' => [
            'photos_extra' => true,     // up to `photos_gold_max` photos instead of the normal limit
            'menu' => true,             // menu or product list with prices
            'offers' => true,           // offers and discounts on the place page
            'special_hours' => true,    // exceptional hours and holidays beyond the normal limit
            'branches' => true,         // several places under one account, with a branch group
            'team' => true,             // team members with roles
            'stats' => true,            // views, call taps, direction taps, search words
            'review_priority' => true,  // reviews and reports of gold places go first, plus an official owner reply
            'contact_buttons' => true,  // direct WhatsApp button and a booking link
        ],
        'limits' => ['photos_free_max' => 5, 'photos_gold_max' => 15, 'special_hours_free_max' => 5],
    ],

    'kyc' => [
        // Secret for salted HMAC-SHA256 of ID / register / tax numbers (PRD section 10).
        // Keep it in a secrets manager or a separate env var, never in the database or the repo.
        'hmac_key' => env('KYC_HMAC_KEY'),
        'hmac_key_version' => (int) env('KYC_HMAC_KEY_VERSION', 1),

        // Version label of the consent text the owner saw. The text itself is written and approved by a lawyer, never
        // here. While this is empty the API refuses to open submissions (fails closed), so nothing is collected
        // without an approved consent version. See docs/kyc.md.
        'consent_version' => env('KYC_CONSENT_VERSION'),

        // Path of the approved consent text (plain text, kept outside the repository and written by a lawyer). The capture
        // page shows it as is. Empty or unreadable means the consent endpoint answers 503 like the rest of the API.
        'consent_file' => env('KYC_CONSENT_FILE'),

        // Private disk for captured images. Files are encrypted with the application key before they are written.
        'disk' => env('KYC_DISK', 'kyc'),

        // The review time itself is the `review_hours` service level (SlaSettings, edited in /admin/settings).
        // Egypt's weekend is Friday and Saturday.
        'sla_due_soon_hours' => 12,
        'weekend_days' => [5, 6], // Carbon dayOfWeek: 5 = Friday, 6 = Saturday

        'validity_days' => 365,       // badge lifetime from the decision (PRD section 11, proposal)
        'expiry_notice_days' => 30,   // owner sees "renewal due" this many days before the end
        'retention_days' => 30,       // images deleted this long after the decision (PRD section 12, needs a lawyer)
        'draft_ttl_days' => 7,        // images of a submission nobody finished are deleted too

        'url_ttl_minutes' => 5,       // reviewer image links
        'max_image_bytes' => 3_000_000,
        'min_width' => 640,
        'min_height' => 400,
        'min_sharpness' => (float) env('KYC_MIN_SHARPNESS', 60),
    ],

    // Featured placement (approved by the owner on 5 Dec 2026). A labelled ad slot, never a change to organic order.
    // These are only the DEFAULTS. Admins change them from the admin panel (settings table), no deploy needed.
    // Service levels (owner decision, 5 Dec 2026). These are only the defaults: an admin edits the live values in the
    // settings table (/admin/settings). Hours are working hours (Friday and Saturday do not count).
    'sla' => [
        'defaults' => ['uptime_percent' => 99, 'support_reply_hours' => 24, 'review_hours' => 48],
    ],

    'featured' => [
        'defaults' => [
            'enabled' => true,
            // Monthly price in piasters. A placeholder for the Egyptian market until the owner sets the real number.
            'price_minor' => 50000,
            'duration_days' => 30,
            'trial_days' => 14,
            'max_category' => 2,
            'max_nearby' => 1,
            'renewal_notice_days' => 7,
        ],
    ],
];
