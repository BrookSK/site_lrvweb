<?php
/**
 * Botão "Chamar no WhatsApp".
 *
 * Parâmetros opcionais:
 *   $message - texto pré-preenchido da conversa (padrão: saudação do idioma atual)
 *   $label   - texto do botão (padrão: wa_btn)
 *   $class   - classes extras (ex.: "w-full", "text-base px-8")
 */
?>
<a href="<?= htmlspecialchars(\Core\View::whatsappUrl($message ?? null)) ?>" target="_blank" rel="noopener"
   class="btn-whatsapp <?= htmlspecialchars($class ?? '') ?>" data-wa-cta>
    <?= \Core\View::component('site/whatsapp-icon', ['class' => 'w-5 h-5']) ?>
    <span><?= htmlspecialchars($label ?? \Core\I18n::get('wa_btn')) ?></span>
</a>
