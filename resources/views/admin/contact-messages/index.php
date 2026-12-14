<?php
$statusBadges = [
    'sent' => ['E-mail enviado', 'bg-green-900/30 text-green-400'],
    'failed' => ['E-mail falhou', 'bg-red-900/30 text-red-400'],
    'pending' => ['E-mail pendente', 'bg-yellow-900/30 text-yellow-400'],
];
$filters = ['todas' => 'Todas', 'nao-lidas' => 'Não lidas', 'falhas' => 'Falha no e-mail'];
$buildUrl = function (array $override = []) use ($filter, $search, $page): string {
    $query = array_filter(array_merge(['filtro' => $filter, 'busca' => $search, 'pagina' => $page], $override), fn($v) => $v !== '' && $v !== null && $v !== 'todas' && $v !== 1);
    return '/admin/mensagens' . ($query ? '?' . http_build_query($query) : '');
};
?>
<div class="flex flex-col md:flex-row md:items-center justify-between gap-4 mb-6">
    <div>
        <h3 class="text-lg font-semibold text-white">Mensagens do Site</h3>
        <p class="text-sm text-gray-500">Tudo o que foi enviado pelo formulário de contato, mesmo quando o e-mail não tiver chegado.</p>
    </div>
    <?php if ((int) $stats['unread'] > 0): ?>
    <form action="/admin/mensagens/marcar-todas-lidas" method="POST">
        <?= \Core\View::csrf() ?>
        <?= \Core\View::method('PUT') ?>
        <button type="submit" class="inline-flex items-center gap-2 px-4 py-2 text-sm border border-gray-200 dark:border-gray-700 text-gray-300 rounded-lg hover:bg-gray-700 transition">
            <i data-lucide="check-check" class="w-4 h-4"></i> Marcar todas como lidas
        </button>
    </form>
    <?php endif; ?>
</div>

<!-- Resumo -->
<div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-6">
    <div class="bg-white dark:bg-gray-800 rounded-xl p-4 border border-gray-100 dark:border-gray-700">
        <p class="text-xs text-gray-500 uppercase">Total recebido</p>
        <p class="text-2xl font-bold text-white mt-1"><?= (int) $stats['total'] ?></p>
    </div>
    <div class="bg-white dark:bg-gray-800 rounded-xl p-4 border border-gray-100 dark:border-gray-700">
        <p class="text-xs text-gray-500 uppercase">Não lidas</p>
        <p class="text-2xl font-bold text-purple-400 mt-1"><?= (int) $stats['unread'] ?></p>
    </div>
    <div class="bg-white dark:bg-gray-800 rounded-xl p-4 border border-gray-100 dark:border-gray-700">
        <p class="text-xs text-gray-500 uppercase">E-mail não chegou</p>
        <p class="text-2xl font-bold <?= (int) $stats['failed'] > 0 ? 'text-red-400' : 'text-white' ?> mt-1"><?= (int) $stats['failed'] ?></p>
    </div>
</div>

<!-- Filtros -->
<div class="flex flex-col md:flex-row md:items-center gap-3 mb-4">
    <div class="flex gap-1 bg-gray-100 dark:bg-gray-800 rounded-lg p-1 border border-gray-100 dark:border-gray-700">
        <?php foreach ($filters as $key => $label): ?>
            <a href="<?= htmlspecialchars($buildUrl(['filtro' => $key, 'pagina' => 1])) ?>"
               class="px-3 py-1.5 rounded-md text-sm transition <?= $filter === $key ? 'bg-purple-600 text-white' : 'text-gray-400 hover:text-white' ?>"><?= $label ?></a>
        <?php endforeach; ?>
    </div>
    <form method="GET" action="/admin/mensagens" class="flex-1 flex gap-2">
        <?php if ($filter !== 'todas'): ?><input type="hidden" name="filtro" value="<?= htmlspecialchars($filter) ?>"><?php endif; ?>
        <input type="text" name="busca" value="<?= htmlspecialchars($search) ?>" placeholder="Buscar por nome, e-mail, telefone, assunto ou mensagem..."
               class="flex-1 px-3 py-2 border border-gray-200 dark:border-gray-700 rounded-lg bg-white dark:bg-gray-900 dark:text-white text-sm">
        <button type="submit" class="px-4 py-2 bg-purple-600 hover:bg-purple-700 text-white text-sm rounded-lg transition"><i data-lucide="search" class="w-4 h-4"></i></button>
    </form>
</div>

<div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-100 dark:border-gray-700 overflow-hidden">
    <div class="overflow-x-auto">
        <table class="w-full">
            <thead>
                <tr class="bg-gray-50 dark:bg-gray-900/50">
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Contato</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Assunto / Mensagem</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Data</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">E-mail</th>
                    <th class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase">Ações</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                <?php foreach ($messages as $m):
                    $badge = $statusBadges[$m['email_status']] ?? $statusBadges['pending'];
                    $phoneDigits = preg_replace('/\D/', '', (string) ($m['phone'] ?? ''));
                    if ($phoneDigits !== '' && strlen($phoneDigits) <= 11) $phoneDigits = '55' . $phoneDigits;
                ?>
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-900/30 <?= !$m['is_read'] ? 'bg-purple-900/10' : '' ?>">
                    <td class="px-4 py-3 align-top">
                        <a href="/admin/mensagens/<?= $m['id'] ?>" class="flex items-center gap-2">
                            <?php if (!$m['is_read']): ?><span class="w-2 h-2 bg-purple-500 rounded-full flex-shrink-0" title="Não lida"></span><?php endif; ?>
                            <span class="text-sm text-white <?= !$m['is_read'] ? 'font-semibold' : 'font-medium' ?> hover:text-purple-400"><?= htmlspecialchars($m['name']) ?></span>
                        </a>
                        <p class="text-xs text-gray-400 mt-0.5"><?= htmlspecialchars($m['email']) ?></p>
                        <?php if (!empty($m['phone'])): ?><p class="text-xs text-gray-500"><?= htmlspecialchars($m['phone']) ?></p><?php endif; ?>
                    </td>
                    <td class="px-4 py-3 align-top max-w-md">
                        <a href="/admin/mensagens/<?= $m['id'] ?>" class="block">
                            <p class="text-sm text-gray-200 <?= !$m['is_read'] ? 'font-semibold' : '' ?>"><?= htmlspecialchars($m['subject']) ?></p>
                            <p class="text-xs text-gray-500 mt-0.5 line-clamp-2"><?= htmlspecialchars(mb_strimwidth($m['message'], 0, 160, '…')) ?></p>
                        </a>
                    </td>
                    <td class="px-4 py-3 align-top text-sm text-gray-400 whitespace-nowrap"><?= date('d/m/Y H:i', strtotime($m['created_at'])) ?></td>
                    <td class="px-4 py-3 align-top">
                        <span class="inline-flex px-2 py-0.5 rounded-full text-[10px] font-medium whitespace-nowrap <?= $badge[1] ?>"
                              <?php if (!empty($m['email_error'])): ?>title="<?= htmlspecialchars($m['email_error']) ?>"<?php endif; ?>><?= $badge[0] ?></span>
                    </td>
                    <td class="px-4 py-3 align-top text-right whitespace-nowrap">
                        <a href="/admin/mensagens/<?= $m['id'] ?>" class="inline-flex p-1.5 rounded-lg text-gray-400 hover:text-purple-400 hover:bg-purple-900/20 transition" title="Ver mensagem"><i data-lucide="eye" class="w-4 h-4"></i></a>
                        <?php if ($phoneDigits !== ''): ?>
                        <a href="https://wa.me/<?= $phoneDigits ?>" target="_blank" rel="noopener" class="inline-flex p-1.5 rounded-lg text-gray-400 hover:text-green-400 hover:bg-green-900/20 transition" title="Responder no WhatsApp"><i data-lucide="message-circle" class="w-4 h-4"></i></a>
                        <?php endif; ?>
                        <a href="mailto:<?= htmlspecialchars($m['email']) ?>?subject=<?= rawurlencode('Re: ' . $m['subject']) ?>" class="inline-flex p-1.5 rounded-lg text-gray-400 hover:text-blue-400 hover:bg-blue-900/20 transition" title="Responder por e-mail"><i data-lucide="reply" class="w-4 h-4"></i></a>
                        <button onclick="confirmDelete('/admin/mensagens/<?= $m['id'] ?>', 'Excluir esta mensagem?')" class="p-1.5 rounded-lg text-gray-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-900/20 transition" title="Excluir"><i data-lucide="trash-2" class="w-4 h-4"></i></button>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($messages)): ?>
                <tr><td colspan="5" class="px-4 py-12 text-center text-gray-500">
                    <?= $search !== '' || $filter !== 'todas' ? 'Nenhuma mensagem encontrada com esse filtro.' : 'Nenhuma mensagem recebida ainda.' ?>
                </td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($pages > 1): ?>
<div class="flex items-center justify-between mt-4 text-sm">
    <p class="text-gray-500">Página <?= $page ?> de <?= $pages ?> · <?= $total ?> mensagem(ns)</p>
    <div class="flex gap-2">
        <?php if ($page > 1): ?>
            <a href="<?= htmlspecialchars($buildUrl(['pagina' => $page - 1])) ?>" class="px-3 py-1.5 border border-gray-700 rounded-lg text-gray-300 hover:bg-gray-700 transition">Anterior</a>
        <?php endif; ?>
        <?php if ($page < $pages): ?>
            <a href="<?= htmlspecialchars($buildUrl(['pagina' => $page + 1])) ?>" class="px-3 py-1.5 border border-gray-700 rounded-lg text-gray-300 hover:bg-gray-700 transition">Próxima</a>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
