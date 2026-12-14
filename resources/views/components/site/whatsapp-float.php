<!-- WhatsApp Flutuante -->
<a href="<?= htmlspecialchars(\Core\View::whatsappUrl($wa_message ?? null)) ?>" target="_blank" rel="noopener"
   id="whatsapp-float"
   class="fixed bottom-6 left-6 md:bottom-8 md:left-8 z-50 flex items-center gap-3 group"
   aria-label="<?= htmlspecialchars(\Core\I18n::get('wa_talk_now')) ?>">
    <!-- Botão principal -->
    <div class="w-14 h-14 md:w-16 md:h-16 bg-green-500 hover:bg-green-400 rounded-full flex items-center justify-center shadow-lg shadow-green-500/30 hover:shadow-green-500/50 transition-all duration-300 hover:scale-110 relative">
        <!-- Pulse ring -->
        <span class="absolute inset-0 rounded-full bg-green-500/40 animate-ping"></span>
        <?= \Core\View::component('site/whatsapp-icon', ['class' => 'w-7 h-7 md:w-8 md:h-8 text-white relative z-10']) ?>
        <!-- Indicador de online -->
        <span class="absolute top-0 right-0 w-4 h-4 bg-red-500 border-2 border-black rounded-full z-10"></span>
    </div>
    <!-- Rótulo sempre visível no desktop -->
    <span class="hidden md:flex flex-col bg-white text-gray-900 px-4 py-2 rounded-xl shadow-xl whitespace-nowrap group-hover:bg-green-50 transition-colors">
        <span class="text-sm font-semibold"><?= \Core\I18n::get('wa_talk_now') ?></span>
        <span class="text-[11px] text-green-600 flex items-center gap-1"><span class="w-1.5 h-1.5 bg-green-500 rounded-full"></span><?= \Core\I18n::get('wa_online') ?></span>
    </span>
</a>

<style>
#whatsapp-float { animation: fadeInUp 0.5s ease 1s both; }
</style>
