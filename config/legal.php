<?php

/*
|--------------------------------------------------------------------------
| Legal documents
|--------------------------------------------------------------------------
|
| Stable identity of the four legal texts. The bodies live in the
| legal_documents table so an admin can edit them without a deploy.
|
| Nothing here is legal advice. The texts are drafts until the owner and an
| Egyptian lawyer settle the open decisions below.
|
*/

return [

    'documents' => [
        'terms' => ['title' => 'الشروط والأحكام', 'route' => '/terms'],
        'privacy' => ['title' => 'سياسة الخصوصية', 'route' => '/privacy'],
        'consent' => ['title' => 'نص الموافقة على التوثيق', 'route' => '/kyc-consent'],
        'sla' => ['title' => 'وصف مستوى الخدمة', 'route' => '/sla'],
    ],

    /*
    | Open decisions: one place to edit. Fill `value` and the marker
    | disappears from every page that uses the key. While a document has an
    | unresolved decision it is served as a visible draft with noindex and is
    | not linked in the site footer.
    */
    'decisions' => [

        'entity_name' => [
            'label' => 'اسم الجهة المشغلة وبياناتها وعنوانها',
            'documents' => ['terms', 'privacy', 'consent'],
            'value' => null,
        ],

        'refund_policy' => [
            'label' => 'سياسة الاسترداد للإعلانات والاشتراكات',
            'documents' => ['terms'],
            'value' => null,
        ],

        'taxes' => [
            'label' => 'الضرائب والفاتورة الضريبية',
            'documents' => ['terms'],
            'value' => null,
        ],

        'backups' => [
            'label' => 'النسخ الاحتياطي ومدة الاحتفاظ',
            'documents' => ['privacy'],
            'value' => null,
        ],

        'data_transfer' => [
            'label' => 'نقل البيانات خارج مصر',
            'documents' => ['privacy'],
            'value' => null,
        ],

        'sla_compensation' => [
            'label' => 'التعويض عند الإخلال بمستوى الخدمة',
            'documents' => ['sla'],
            'value' => null,
        ],

        'jurisdiction' => [
            'label' => 'القانون الواجب التطبيق والاختصاص القضائي',
            'documents' => ['terms'],
            'value' => null,
        ],

        'min_age' => [
            'label' => 'السن الأدنى لإنشاء حساب',
            'documents' => ['terms'],
            'value' => null,
        ],

    ],

    // Values that come from admin settings, never hard-coded in a text.
    'setting_placeholders' => [
        '{{uptime_percent}}' => 'sla.uptime_percent',
        '{{support_reply_hours}}' => 'sla.support_reply_hours',
        '{{review_hours}}' => 'sla.review_hours',
    ],

];
