<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * About Us still showed "Lorem ipsum", and the homepage button called a WhatsApp chat a
 * channel. Each text is replaced only while it is still the old one, so words staff have
 * written since are kept.
 *
 * The homepage's own WhatsApp number is hidden from the form (never unregistered: a CMS page
 * save drops any column missing from cms_pages). The storefront now uses the site-wide number
 * of Fixed settings; this column is an integer, too small for a number with its country code.
 */
return new class extends Migration
{
    private const ABOUT = [
        'en' => [
            'old' => '%Lorem ipsum%',
            'new' => '<p>Bechaalany Connect is a Lebanese online store for digital products. We sell mobile recharges and data bundles, game top-ups, prepaid cards, and subscriptions for streaming and software.</p>'
                . '<p>You pay from a credits balance on your account. Add credits with one of our payment methods and upload the receipt. Once our team has checked it, the amount is in your balance and ready to spend.</p>'
                . '<p>We check the identity of every new customer before the first order, to protect you and us from fraud. After that, you can follow each order from your dashboard, and any order we reject is refunded to your balance.</p>'
                . '<p>If something goes wrong, you can talk to our team: message us on WhatsApp, or call one of our branches below.</p>',
        ],
        'ar' => [
            'old' => '%إننا لا نسمح إلا بالحد الأدنى من النشاط%',
            'new' => '<p>بشعلاني كونكت متجر لبناني إلكتروني للمنتجات الرقمية. نبيع شحن الخطوط وباقات الإنترنت، وشحن الألعاب، والبطاقات مسبقة الدفع، واشتراكات البث والبرامج.</p>'
                . '<p>تدفع من رصيد حسابك. أضف رصيداً بإحدى طرق الدفع المتاحة وحمّل الإيصال، وبعد أن يتحقق منه فريقنا يصبح المبلغ في رصيدك وجاهزاً للاستخدام.</p>'
                . '<p>نتحقق من هوية كل عميل جديد قبل طلبه الأول، لحمايتك وحمايتنا من الاحتيال. بعد ذلك يمكنك متابعة كل طلب من حسابك، وأي طلب نرفضه يعود ثمنه إلى رصيدك.</p>'
                . '<p>إذا واجهت مشكلة، يمكنك التحدث إلى فريقنا: راسلنا على واتساب أو اتصل بأحد فروعنا أدناه.</p>',
        ],
    ];

    private const WHATSAPP = [
        'en' => [
            'whatsapp_text' => [
                'Join Our WhatsApp Community to Stay Updated with the Latest Offers on Our Website!',
                'Questions about a product or an order? Message us on WhatsApp.',
            ],
            'whatsapp_channel_button_text' => ['Whatsapp Channel', 'Chat on WhatsApp'],
        ],
        'ar' => [
            'whatsapp_text' => [
                'انضم إلى مجتمع WhatsApp الخاص بنا للبقاء على اطلاع بأحدث العروض على موقعنا!',
                'هل لديك سؤال عن منتج أو طلب؟ راسلنا على واتساب.',
            ],
            'whatsapp_channel_button_text' => ['قناة واتس اب', 'راسلنا على واتساب'],
        ],
    ];

    public function up(): void
    {
        foreach (self::ABOUT as $locale => $text) {
            DB::table('about_page_settings_translations')
                ->where('locale', $locale)
                ->where('description', 'like', $text['old'])
                ->update(['description' => $text['new'], 'updated_at' => now()]);
        }

        $this->swapWhatsAppTexts(0, 1);
        $this->setNumberHidden(1);
    }

    /** The placeholder About Us text is not brought back. */
    public function down(): void
    {
        $this->swapWhatsAppTexts(1, 0);
        $this->setNumberHidden(0);
    }

    private function swapWhatsAppTexts(int $from, int $to): void
    {
        foreach (self::WHATSAPP as $locale => $columns) {
            foreach ($columns as $column => $texts) {
                DB::table('homepage_settings_translations')
                    ->where('locale', $locale)
                    ->where($column, $texts[$from])
                    ->update([$column => $texts[$to], 'updated_at' => now()]);
            }
        }
    }

    private function setNumberHidden(int $hidden): void
    {
        $page = DB::table('cms_pages')->where('route', 'homepage-settings')->first();
        if (!$page) {
            return;
        }

        $fields = json_decode($page->fields, true);
        foreach ($fields as $i => $field) {
            if ($field['name'] === 'whatsapp_number') {
                $fields[$i]['hide_index'] = $hidden;
                $fields[$i]['hide_edit'] = $hidden;
                $fields[$i]['hide_create'] = $hidden;
            }
        }

        DB::table('cms_pages')->where('id', $page->id)->update(['fields' => json_encode($fields)]);
    }
};
