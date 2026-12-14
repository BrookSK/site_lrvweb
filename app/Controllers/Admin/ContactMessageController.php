<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Services\ContactMessageStore;
use Core\Controller;
use Core\Database;
use Core\Request;
use Core\Response;

/**
 * Mensagens recebidas pelo formulário de contato do site.
 */
class ContactMessageController extends Controller
{
    private const PER_PAGE = 30;

    public function index(Request $request, Response $response): string
    {
        $this->requirePermission('settings.view');
        ContactMessageStore::ensureTable();

        $db = Database::getInstance();
        $filter = (string) ($request->query('filtro') ?? 'todas');
        $search = trim((string) ($request->query('busca') ?? ''));
        $page = max(1, (int) ($request->query('pagina') ?? 1));

        $where = [];
        $params = [];
        if ($filter === 'nao-lidas') {
            $where[] = 'is_read = 0';
        } elseif ($filter === 'falhas') {
            $where[] = "email_status = 'failed'";
        }
        if ($search !== '') {
            $where[] = '(name LIKE :s1 OR email LIKE :s2 OR phone LIKE :s3 OR subject LIKE :s4 OR message LIKE :s5)';
            foreach (['s1', 's2', 's3', 's4', 's5'] as $key) {
                $params[$key] = '%' . $search . '%';
            }
        }
        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $total = (int) ($db->fetchOne("SELECT COUNT(*) AS total FROM contact_messages {$whereSql}", $params)['total'] ?? 0);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);
        $offset = ($page - 1) * self::PER_PAGE;

        $messages = $db->fetchAll(
            "SELECT * FROM contact_messages {$whereSql} ORDER BY created_at DESC, id DESC LIMIT " . self::PER_PAGE . " OFFSET {$offset}",
            $params
        );

        $stats = $db->fetchOne("
            SELECT COUNT(*) AS total,
                   COALESCE(SUM(is_read = 0), 0) AS unread,
                   COALESCE(SUM(email_status = 'failed'), 0) AS failed
            FROM contact_messages
        ") ?? ['total' => 0, 'unread' => 0, 'failed' => 0];

        return $this->adminView('contact-messages/index', [
            'title' => 'Mensagens do Site',
            'messages' => $messages,
            'stats' => $stats,
            'filter' => $filter,
            'search' => $search,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ]);
    }

    public function show(Request $request, Response $response, array $params): string
    {
        $this->requirePermission('settings.view');
        ContactMessageStore::ensureTable();

        $db = Database::getInstance();
        $message = $db->fetchOne("SELECT * FROM contact_messages WHERE id = :id", ['id' => (int) $params['id']]);
        if (!$message) {
            $this->session->flash('error', 'Mensagem não encontrada.');
            $this->redirect('/admin/mensagens');
        }

        if (!$message['is_read']) {
            $db->update('contact_messages', ['is_read' => 1], 'id = :id', ['id' => $message['id']]);
            $message['is_read'] = 1;
        }

        return $this->adminView('contact-messages/show', [
            'title' => 'Mensagem de ' . $message['name'],
            'message' => $message,
        ]);
    }

    public function toggleRead(Request $request, Response $response, array $params): void
    {
        $this->requirePermission('settings.view');
        Database::getInstance()->query(
            "UPDATE contact_messages SET is_read = 1 - is_read WHERE id = :id",
            ['id' => (int) $params['id']]
        );
        // Volta para a lista (voltar para a mensagem a marcaria como lida de novo)
        $this->redirect('/admin/mensagens');
    }

    public function markAllRead(Request $request, Response $response): void
    {
        $this->requirePermission('settings.view');
        Database::getInstance()->query("UPDATE contact_messages SET is_read = 1 WHERE is_read = 0");
        $this->session->flash('success', 'Todas as mensagens foram marcadas como lidas.');
        $this->redirect('/admin/mensagens');
    }

    public function destroy(Request $request, Response $response, array $params): void
    {
        $this->requirePermission('settings.manage');
        Database::getInstance()->delete('contact_messages', 'id = :id', ['id' => (int) $params['id']]);
        $this->session->flash('success', 'Mensagem excluída!');
        $this->redirect('/admin/mensagens');
    }
}
