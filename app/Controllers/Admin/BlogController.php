<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use Core\Config;
use Core\Controller;
use Core\Database;
use Core\Logger;
use Core\Request;
use Core\Response;

class BlogController extends Controller
{
    public function index(Request $request, Response $response): string
    {
        $this->requirePermission('blog.view');
        $posts = Database::getInstance()->fetchAll("
            SELECT p.*, bc.name as category_name
            FROM blog_posts p
            LEFT JOIN blog_categories bc ON p.category_id = bc.id
            WHERE p.deleted_at IS NULL
            ORDER BY p.created_at DESC
        ");
        return $this->adminView('blog/index', ['title' => 'Blog', 'posts' => $posts]);
    }

    public function create(Request $request, Response $response): string
    {
        $this->requirePermission('blog.manage');
        $categories = Database::getInstance()->fetchAll("SELECT * FROM blog_categories ORDER BY name");
        return $this->adminView('blog/form', ['title' => 'Novo Post', 'post' => null, 'categories' => $categories]);
    }

    public function store(Request $request, Response $response): void
    {
        $this->requirePermission('blog.manage');
        $data = $this->validate(['title' => 'required|max:255']);
        $db = Database::getInstance();

        $slug = $this->createSlug($data['title']);
        $existing = $db->fetchOne("SELECT id FROM blog_posts WHERE slug = :slug", ['slug' => $slug]);
        if ($existing) $slug .= '-' . time();

        $postData = [
            'title' => $data['title'],
            'slug' => $slug,
            'category_id' => $request->input('category_id') ?: null,
            'author_id' => $this->getUser()['id'],
            'excerpt' => $request->input('excerpt'),
            'content' => $request->input('content'),
            'tags' => $request->input('tags'),
            'meta_title' => $request->input('meta_title') ?: $data['title'],
            'meta_description' => $request->input('meta_description'),
            'meta_keywords' => $request->input('meta_keywords'),
            'status' => $request->input('status') ?? 'draft',
            'language' => $request->input('language') ?? 'pt',
            'published_at' => $request->input('status') === 'published' ? date('Y-m-d H:i:s') : null,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        $file = $request->file('image');
        if ($file && $file['error'] === UPLOAD_ERR_OK) {
            $postData['image'] = $this->uploadImage($file);
        }

        $id = $db->insert('blog_posts', $postData);
        Logger::audit('Post criado', ['post_id' => $id]);
        $this->session->flash('success', 'Post criado!');
        $this->redirect("/admin/blog/{$id}/editar");
    }

    public function edit(Request $request, Response $response, array $params): string
    {
        $this->requirePermission('blog.manage');
        $db = Database::getInstance();
        $post = $db->fetchOne("SELECT * FROM blog_posts WHERE id = :id AND deleted_at IS NULL", ['id' => (int) $params['id']]);
        if (!$post) { $this->redirect('/admin/blog'); return ''; }
        $categories = $db->fetchAll("SELECT * FROM blog_categories ORDER BY name");
        return $this->adminView('blog/form', ['title' => 'Editar: ' . $post['title'], 'post' => $post, 'categories' => $categories]);
    }

    public function update(Request $request, Response $response, array $params): void
    {
        $this->requirePermission('blog.manage');
        $id = (int) $params['id'];
        $db = Database::getInstance();

        $updateData = [
            'title' => $request->input('title'),
            'category_id' => $request->input('category_id') ?: null,
            'excerpt' => $request->input('excerpt'),
            'content' => $request->input('content'),
            'tags' => $request->input('tags'),
            'meta_title' => $request->input('meta_title'),
            'meta_description' => $request->input('meta_description'),
            'meta_keywords' => $request->input('meta_keywords'),
            'status' => $request->input('status') ?? 'draft',
            'language' => $request->input('language') ?? 'pt',
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($request->input('status') === 'published') {
            $current = $db->fetchOne("SELECT published_at FROM blog_posts WHERE id = :id", ['id' => $id]);
            if (!$current['published_at']) $updateData['published_at'] = date('Y-m-d H:i:s');
        }

        $file = $request->file('image');
        if ($file && $file['error'] === UPLOAD_ERR_OK) {
            $updateData['image'] = $this->uploadImage($file);
        }

        $db->update('blog_posts', $updateData, 'id = :id', ['id' => $id]);
        $this->session->flash('success', 'Post atualizado!');
        $this->redirect("/admin/blog/{$id}/editar");
    }

    public function destroy(Request $request, Response $response, array $params): void
    {
        $this->requirePermission('blog.manage');
        Database::getInstance()->update('blog_posts', ['deleted_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => (int) $params['id']]);
        $this->session->flash('success', 'Post excluído!');
        $this->redirect('/admin/blog');
    }

    /**
     * Geração por etapas (AJAX). Cada chamada faz uma coisa só e responde em
     * poucos segundos, para ficar abaixo do limite de 100s do Cloudflare.
     *
     * step=post  → gera um post (language, topic)
     * step=cover → gera a capa e aplica nos posts (keyword, post_ids[])
     */
    public function generateStep(Request $request, Response $response): void
    {
        $this->requirePermission('blog.manage');

        $step = (string) $request->input('step');

        if ($step === 'post') {
            $result = \App\Services\BlogAiGenerator::generateOne(
                trim((string) ($request->input('topic') ?? '')),
                (string) $request->input('language'),
                (int) $this->getUser()['id']
            );

            if ($result['status'] !== 'ok') {
                $this->response->error($result['message'] ?? 'Erro ao gerar post', 500);
                return;
            }

            Logger::audit('Post IA gerado', ['post_id' => $result['post_id'], 'lang' => $result['lang']]);
            $this->response->success($result, 'Post gerado');
            return;
        }

        if ($step === 'cover') {
            $postIds = (array) ($request->input('post_ids') ?? []);
            $cover = \App\Services\BlogAiGenerator::createCover((string) ($request->input('keyword') ?? ''), $postIds);

            if ($cover['image'] === '') {
                $this->response->error($cover['error'] ?? 'Imagem não gerada', 500);
                return;
            }

            $this->response->success($cover, 'Capa gerada');
            return;
        }

        $this->response->error('Etapa inválida', 400);
    }

    public function generateWithAi(Request $request, Response $response): void
    {
        $this->requirePermission('blog.manage');

        $apiKey = Config::get('openai.api_key') ?: Config::setting('openai.api_key');
        if (empty($apiKey)) {
            $this->session->flash('error', 'API Key do OpenAI não configurada. Vá em Configurações > Blog IA.');
            $this->redirect('/admin/blog/ia/configuracoes');
            return;
        }

        $language = $request->input('language') ?? 'all';
        $languages = $language === 'all' ? ['pt', 'en', 'es'] : [$language];
        $topic = trim((string) ($request->input('topic') ?? ''));

        $generated = \App\Services\BlogAiGenerator::generate($topic, $languages, (int) $this->getUser()['id']);

        $ok = array_filter($generated['results'], fn($r) => $r['status'] === 'ok');
        $failed = array_filter($generated['results'], fn($r) => $r['status'] !== 'ok');

        if ($ok) {
            $titles = array_map(fn($r) => strtoupper($r['lang']) . ': "' . $r['title'] . '"', $ok);
            $message = count($ok) . ' post(s) gerado(s) — ' . implode(' | ', $titles);
            if ($generated['image_error']) {
                $message .= ' — Imagem NÃO gerada: ' . $generated['image_error'];
            }
            if ($failed) {
                $message .= ' — Falhou: ' . implode('; ', array_map(fn($r) => strtoupper($r['lang']) . ' (' . ($r['message'] ?? 'erro') . ')', $failed));
            }
            $this->session->flash($generated['image_error'] || $failed ? 'error' : 'success', $message);
            Logger::audit('Posts IA gerados', ['posts' => array_column($ok, 'post_id')]);
        } else {
            $this->session->flash('error', 'Erro ao gerar post: ' . implode('; ', array_map(fn($r) => strtoupper($r['lang']) . ' ' . ($r['message'] ?? 'erro'), $failed)));
        }

        $this->redirect('/admin/blog/ia/configuracoes');
    }

    public function aiSettings(Request $request, Response $response): string
    {
        $this->requirePermission('blog.manage');

        // Busca config do arquivo E do banco (banco tem prioridade)
        $fileConfig = Config::get('openai') ?? [];
        $dbConfig = [
            'api_key' => Config::setting('openai.api_key') ?: ($fileConfig['api_key'] ?? ''),
            'model' => Config::setting('openai.model') ?: ($fileConfig['model'] ?? 'gpt-4o'),
            'blog_frequency' => Config::setting('openai.blog_frequency') ?: ($fileConfig['blog_frequency'] ?? 'weekly'),
            'blog_enabled' => Config::setting('openai.blog_enabled') ?: ($fileConfig['blog_enabled'] ?? false),
            'blog_languages' => Config::setting('openai.blog_languages') ?: implode(',', $fileConfig['blog_languages'] ?? ['pt','en','es']),
        ];

        $jobs = Database::getInstance()->fetchAll("SELECT * FROM blog_ai_jobs ORDER BY created_at DESC LIMIT 20");
        return $this->adminView('blog/ai-settings', ['title' => 'Blog IA - Configurações', 'config' => $dbConfig, 'jobs' => $jobs]);
    }

    public function updateAiSettings(Request $request, Response $response): void
    {
        $this->requirePermission('blog.manage');
        // Redireciona para a aba de configurações de IA
        $this->redirect('/admin/configuracoes?tab=openai');
    }

    private function uploadImage(array $file): string
    {
        $uploadDir = ROOT_PATH . '/public/assets/img/blog/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        $ext = pathinfo($file['name'], PATHINFO_EXTENSION);
        $filename = uniqid() . '.' . $ext;
        move_uploaded_file($file['tmp_name'], $uploadDir . $filename);
        return '/assets/img/blog/' . $filename;
    }

    private function createSlug(string $text): string
    {
        $slug = mb_strtolower($text);
        $slug = preg_replace('/[áàãâä]/u', 'a', $slug);
        $slug = preg_replace('/[éèêë]/u', 'e', $slug);
        $slug = preg_replace('/[íìîï]/u', 'i', $slug);
        $slug = preg_replace('/[óòõôö]/u', 'o', $slug);
        $slug = preg_replace('/[úùûü]/u', 'u', $slug);
        $slug = preg_replace('/[ç]/u', 'c', $slug);
        $slug = preg_replace('/[^a-z0-9\s-]/', '', $slug);
        $slug = preg_replace('/[\s-]+/', '-', $slug);
        return trim($slug, '-');
    }
}
