<!-- Faixa de chamada para o WhatsApp (exibida em todas as páginas, antes do rodapé) -->
<section class="relative py-14 overflow-hidden border-t border-white/5" style="background: linear-gradient(135deg, #052e1a 0%, #0b1f14 45%, #000 100%);">
    <div class="absolute -top-24 -right-24 w-72 h-72 bg-green-500/10 rounded-full blur-3xl pointer-events-none"></div>
    <div class="absolute -bottom-24 -left-24 w-72 h-72 bg-green-500/10 rounded-full blur-3xl pointer-events-none"></div>
    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 relative z-10">
        <div class="flex flex-col md:flex-row items-center gap-8 text-center md:text-left">
            <div class="w-20 h-20 flex-shrink-0 bg-green-500 rounded-2xl flex items-center justify-center shadow-xl shadow-green-500/30 rotate-3">
                <?= \Core\View::component('site/whatsapp-icon', ['class' => 'w-11 h-11 text-white']) ?>
            </div>
            <div class="flex-1">
                <span class="inline-flex items-center gap-2 text-green-400 text-xs font-semibold uppercase tracking-wider">
                    <span class="relative flex w-2 h-2"><span class="absolute inline-flex w-full h-full rounded-full bg-green-400 opacity-75 animate-ping"></span><span class="relative inline-flex w-2 h-2 rounded-full bg-green-400"></span></span>
                    <?= \Core\I18n::get('wa_banner_badge') ?> · <?= \Core\I18n::get('wa_online') ?>
                </span>
                <h2 class="text-2xl md:text-3xl font-bold text-white mt-2"><?= \Core\I18n::get('wa_banner_title') ?></h2>
                <p class="text-gray-300 mt-2"><?= \Core\I18n::get('wa_banner_desc') ?></p>
            </div>
            <div class="flex-shrink-0">
                <?= \Core\View::component('site/whatsapp-button', ['message' => $wa_message ?? null,'class' => 'text-base px-8']) ?>
            </div>
        </div>
    </div>
</section>
