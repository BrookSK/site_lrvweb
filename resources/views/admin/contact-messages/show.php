<?php
$m = $message;
$statusBadges = [
    'sent' => ['E-mail enviado com sucesso', 'bg-green-900/30 text-green-400'],
    'failed' => ['O e-mail NÃO foi entregue', 'bg-red-900/30 text-red-400'],
    'pending' => ['E-mail pendente', 'bg-yellow-900/30 text-yellow-400'],
];
$badge = $statusBadges[$m['email_status']] ?? $statusBadges['pending'];
$phoneDigits = preg_replace('/\D/', '', (string) ($m['phone'] ?? ''));
if ($phoneDigits !== '' && strlen($phoneDigits) <= 11) $phoneDigits = '55' . $phoneDigits;
$firstName = explode(' ', trim($m['name']))[0];
$waText = rawurlencode("Olá, {$firstName}! Aqui é da LRV Web. Recebemos sua mensagem pelo site sobre \"{$m['subject']}\" e vamos te ajudar.");
?>
<div class="mb-4">
    <a href="/admin/mensagens" class="inline-flex items-center gap-1 text-sm text-gray-400 hover:text-white transition"><i data-lucide="arrow-left" class="w-4 h-4"></i> Voltar para mensagens</a>
</div>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
    <div class="lg:col-span-2 space-y-6">
        <div class="bg-white dark:bg-gray-800 rounded-xl p-6 shadow-sm border border-gray-100 dark:border-gray-700">
            <div class="flex flex-wrap items-start justify-between gap-3 mb-5">
                <div>
                    <p class="text-xs text-gray-500 uppercase tracking-wider">Assunto</p>
                    <h3 class="text-xl font-semibold text-gray-800 dark:text-white mt-1"><?= htmlspecialchars($m['subject']) ?></h3>
                    <p class="text-sm text-gray-500 mt-1">Recebida em <?= date('d/m/Y \à\s H:i', strtotime($m['created_at'])) ?></p>
                </div>
                <span class="inline-flex px-2.5 py-1 rounded-full text-xs font-medium <?= $badge[1] ?>"><?= $badge[0] ?></span>
            </div>
            <div class="p-4 rounded-lg bg-gray-50 dark:bg-gray-900/50 border border-gray-100 dark:border-gray-700">
                <p class="text-sm text-gray-700 dark:text-gray-200 leading-relaxed whitespace-pre-line"><?= htmlspecialchars($m['message']) ?></p>
            </div>
            <?php if ($m['email_status'] === 'failed' && !empty($m['email_error'])): ?>
            <div class="mt-4 p-3 rounded-lg bg-red-900/20 border border-red-900/40">
                <p class="text-xs text-red-400 font-semibold mb-1">Motivo da falha no envio do e-mail</p>
                <p class="text-xs text-red-300 font-mono break-all"><?= htmlspecialchars($m['email_error']) ?></p>
                <p class="text-xs text-gray-400 mt-2">Verifique as configurações de SMTP em <a href="/admin/configuracoes" class="text-purple-400 hover:underline">Configurações</a>.</p>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="space-y-6">
        <div class="bg-white dark:bg-gray-800 rounded-xl p-6 shadow-sm border border-gray-100 dark:border-gray-700">
            <h4 class="font-semibold text-white mb-4">Contato</h4>
            <div class="space-y-3 text-sm">
                <div><p class="text-xs text-gray-500">Nome</p><p class="text-white"><?= htmlspecialchars($m['name']) ?></p></div>
                <div><p class="text-xs text-gray-500">E-mail</p><a href="mailto:<?= htmlspecialchars($m['email']) ?>" class="text-purple-400 hover:underline break-all"><?= htmlspecialchars($m['email']) ?></a></div>
                <div><p class="text-xs text-gray-500">Telefone</p><p class="text-white"><?= htmlspecialchars($m['phone'] ?: 'Não informado') ?></p></div>
                <?php if (!empty($m['locale'])): ?>
                <div><p class="text-xs text-gray-500">Idioma do site</p><p class="text-white"><?= strtoupper(htmlspecialchars($m['locale'])) ?></p></div>
                <?php endif; ?>
                <?php if (!empty($m['ip_address'])): ?>
                <div><p class="text-xs text-gray-500">IP</p><p class="text-gray-400 font-mono text-xs"><?= htmlspecialchars($m['ip_address']) ?></p></div>
                <?php endif; ?>
            </div>

            <div class="mt-5 space-y-2">
                <?php if ($phoneDigits !== ''): ?>
                <a href="https://wa.me/<?= $phoneDigits ?>?text=<?= $waText ?>" target="_blank" rel="noopener" class="flex items-center justify-center gap-2 w-full px-4 py-2.5 bg-green-600 hover:bg-green-500 text-white text-sm font-medium rounded-lg transition">
                    <i data-lucide="message-circle" class="w-4 h-4"></i> Responder no WhatsApp
                </a>
                <?php endif; ?>
                <a href="mailto:<?= htmlspecialchars($m['email']) ?>?subject=<?= rawurlencode('Re: ' . $m['subject']) ?>" class="flex items-center justify-center gap-2 w-full px-4 py-2.5 bg-purple-600 hover:bg-purple-700 text-white text-sm font-medium rounded-lg transition">
                    <i data-lucide="reply" class="w-4 h-4"></i> Responder por e-mail
                </a>
            </div>
        </div>

        <div class="bg-white dark:bg-gray-800 rounded-xl p-4 shadow-sm border border-gray-100 dark:border-gray-700 flex gap-2">
            <form action="/admin/mensagens/<?= $m['id'] ?>/lida" method="POST" class="flex-1">
                <?= \Core\View::csrf() ?>
                <?= \Core\View::method('PUT') ?>
                <button type="submit" class="w-full px-3 py-2 text-sm border border-gray-700 text-gray-300 rounded-lg hover:bg-gray-700 transition">Marcar como não lida</button>
            </form>
            <button onclick="confirmDelete('/admin/mensagens/<?= $m['id'] ?>', 'Excluir esta mensagem?')" class="px-3 py-2 text-sm border border-red-900/50 text-red-400 rounded-lg hover:bg-red-900/20 transition" title="Excluir"><i data-lucide="trash-2" class="w-4 h-4"></i></button>
        </div>
    </div>
</div>
