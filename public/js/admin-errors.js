// Admin pages show Arabic only. The API answers in English, so known messages are mapped here and anything
// unknown becomes a plain Arabic sentence, never raw English.
window.adminErr = (x) => {
  const raw = Object.values(x.data?.errors || {})[0]?.[0] || x.data?.message || '';
  const map = [
    ['Unknown coupon code', 'الكود غير موجود.'],
    ['already used on this place', 'استُخدم هذا الكوبون على هذا المكان من قبل.'],
    ['no uses left', 'انتهى عدد مرات استخدام هذا الكوبون.'],
    ['switched off', 'هذا الكوبون موقوف.'],
    ['coupon has expired', 'انتهى تاريخ هذا الكوبون.'],
    ['cannot be used right now', 'لا يمكن استخدام هذا الكوبون الآن.'],
    ['discount must be above zero', 'يجب أن يكون الخصم أكبر من صفر وأقل من مبلغ الفاتورة. للإعفاء الكامل استخدم كوبون اشتراك مجاني.'],
    ['needs a place with an owner account', 'الفاتورة تحتاج مكانًا له حساب مالك.'],
    ['A code is 4 to 20', 'الكود من 4 إلى 20 خانة: حروف كبيرة وأرقامًا، بدون I وO و0 و1.'],
    ['code already exists', 'هذا الكود موجود من قبل.'],
    ['percent coupon is 1 to 99', 'نسبة الخصم من 1 إلى 99.'],
    ['free period is 365', 'أقصى مدة مجانية 365 يومًا.'],
    ['must be published, pinned', 'المكان يجب أن يكون منشورًا وموقعه مثبّتًا في محافظة مفعّلة.'],
    ['needs a valid verified badge', 'المكان يحتاج شارة توثيق سارية.'],
    ['already featured', 'هذا المكان مميز بالفعل.'],
    ['already had its trial', 'هذا المكان أخذ تجربته من قبل.'],
    ['needs a paid invoice', 'الاشتراك المدفوع يحتاج فاتورة مدفوعة.'],
    ['invoice is not paid', 'الفاتورة غير مدفوعة.'],
    ['another account or place', 'الفاتورة تخص حسابًا أو مكانًا آخر.'],
    ['already bought a grant', 'هذه الفاتورة اشترت اشتراكًا من قبل.'],
    ['already paid for a featured grant', 'هذه الفاتورة دفعت اشتراكًا مميزًا من قبل.'],
    ['canceled grant cannot be renewed', 'اشتراك ملغى لا يتجدد. ابدأ اشتراكًا جديدًا.'],
    ['running or scheduled grant can renew automatically', 'التجديد التلقائي للاشتراك الجاري أو المجدول فقط.'],
    ['trial is 90 days', 'أقصى مدة للتجربة 90 يومًا.'],
    ['Only a running or scheduled', 'يمكن إلغاء الاشتراك الجاري أو المجدول فقط.'],
    ['marked paid', 'يمكن تسجيل الدفع للفاتورة الصادرة فقط.'],
    ['can be voided', 'يمكن إلغاء الفاتورة الصادرة فقط. الفاتورة المدفوعة تبقى في السجل.'],
    ['does not belong to this account', 'المكان لا يتبع هذا الحساب.'],
    ['gold feature', 'هذه ميزة للباقة الذهبية وغير متاحة لهذا المكان.'],
    ['already decided', 'تم البت في هذا الطلب من قبل.'],
    ['no longer belongs', 'المكان لم يعد تابعًا لهذا الحساب.'],
    ['Nothing to change', 'لا يوجد ما يتغير.'],
    ['Site ownership applies to gold', 'التحقق من ملكية الموقع للطلبات الذهبية فقط.'],
    ['lists no website or social page', 'المكان ليس له موقع أو صفحة مسجلة، فلا يوجد ما يُثبت.'],
    ['cannot be checked', 'هذا الطلب مغلق، فلا يمكن فحصه.'],
    ['not an http or https address', 'الموقع المسجل ليس عنوانًا صحيحًا يبدأ بـhttp أو https.'],
    ['no verification token', 'لا يوجد كود تحقق لهذا الطلب.'],
    ['was not found in the domain DNS records or on the page', 'لم يُعثر على الكود في سجلات النطاق ولا في الصفحة.'],
    ['request is closed', 'هذا الطلب مغلق، فلا يمكن تعديله.'],
  ];
  for (const [needle, ar] of map) if (raw.includes(needle)) return ar;
  if (x.status === 429) return 'محاولات كثيرة. انتظر دقيقة.';
  return 'تعذر تنفيذ الإجراء. راجع القيم المدخلة.';
};
