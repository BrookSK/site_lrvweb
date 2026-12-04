<?php

declare(strict_types=1);

namespace App\Controllers\Site;

use Core\Controller;
use Core\Config;
use Core\Database;
use Core\Request;
use Core\Response;

class PageController extends Controller
{
    /**
     * Exibe página dinâmica pelo slug
     */
    public function show(Request $request, Response $response, array $params): string
    {
        $slug = $params['slug'] ?? '';
        $page = Database::getInstance()->fetchOne(
            "SELECT * FROM pages WHERE slug = :slug AND is_active = 1",
            ['slug' => $slug]
        );

        if (!$page) {
            $this->response->setStatusCode(404);
            return \Core\View::render('errors/404');
        }

        return $this->view('site/page', [
            'title' => $page['meta_title'] ?: $page['title'],
            'meta_description' => $page['meta_description'] ?? '',
            'page' => $page,
        ], 'site');
    }

    /**
     * Cron via URL — Gera post com IA
     * URL: /cron/blog-ai/{token}
     * O token deve ser o APP_KEY do config/app.php
     */
    public function cronBlogAi(Request $request, Response $response, array $params): void
    {
        $token = $params['token'] ?? '';
        $appKey = Config::get('app.key', '');

        // Valida token de segurança
        if (empty($appKey) || $token !== $appKey) {
            $response->setStatusCode(403);
            $response->json(['error' => 'Token inválido']);
            return;
        }

        $apiKey = Config::get('openai.api_key') ?: Config::setting('openai.api_key');
        if (empty($apiKey)) {
            $response->json(['error' => 'API Key OpenAI não configurada']);
            return;
        }

        $enabled = Config::setting('openai.blog_enabled') ?: Config::get('openai.blog_enabled', false);
        if (!$enabled) {
            $response->json(['error' => 'Blog IA desativado']);
            return;
        }

        // Verifica frequência — quantos posts já foram gerados esta semana
        $db = Database::getInstance();
        $postsPerWeek = (int) (Config::setting('openai.blog_posts_per_week') ?: 3);
        $postsThisWeek = $db->fetchOne("
            SELECT COUNT(*) as total FROM blog_posts 
            WHERE is_ai_generated = 1 
            AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
        ");

        if ((int)($postsThisWeek['total'] ?? 0) >= $postsPerWeek) {
            $response->json([
                'success' => true, 
                'skipped' => true, 
                'message' => "Limite semanal atingido ({$postsPerWeek} posts/semana). Já foram gerados {$postsThisWeek['total']} nos últimos 7 dias."
            ]);
            return;
        }

        // Executa geração
        $languages = Config::setting('openai.blog_languages') ?: implode(',', Config::get('openai.blog_languages', ['pt']));
        $generated = \App\Services\BlogAiGenerator::generate('', array_filter(explode(',', $languages)));

        $response->json([
            'success' => true,
            'results' => $generated['results'],
            'image_error' => $generated['image_error'],
        ]);
    }

    /**
     * Gera sitemap.xml
     */
    public function sitemap(Request $request, Response $response): void
    {
        $db = Database::getInstance();
        $baseUrl = Config::get('app.url', 'https://lrvweb.com.br');
        $today = date('Y-m-d');

        $xml = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">';

        // Páginas estáticas com hreflang
        $staticPages = [
            ['', 1.0, 'weekly'],
            ['/sobre', 0.8, 'monthly'],
            ['/servicos', 0.9, 'weekly'],
            ['/hospedagem', 0.9, 'weekly'],
            ['/portfolio', 0.8, 'weekly'],
            ['/blog', 0.9, 'daily'],
            ['/contato', 0.7, 'monthly'],
        ];

        $languages = ['pt', 'en', 'es'];

        foreach ($staticPages as $page) {
            foreach ($languages as $lang) {
                $xml .= "<url>";
                $xml .= "<loc>{$baseUrl}/{$lang}{$page[0]}</loc>";
                $xml .= "<lastmod>{$today}</lastmod>";
                $xml .= "<changefreq>{$page[2]}</changefreq>";
                $xml .= "<priority>{$page[1]}</priority>";
                // Hreflang alternates
                foreach ($languages as $altLang) {
                    $xml .= "<xhtml:link rel=\"alternate\" hreflang=\"{$altLang}\" href=\"{$baseUrl}/{$altLang}{$page[0]}\"/>";
                }
                $xml .= "</url>";
            }
        }

        // Blog posts
        $posts = $db->fetchAll("SELECT slug, language, updated_at FROM blog_posts WHERE status = 'published' AND deleted_at IS NULL ORDER BY published_at DESC");
        foreach ($posts as $post) {
            $xml .= "<url><loc>{$baseUrl}/{$post['language']}/blog/{$post['slug']}</loc><lastmod>" . date('Y-m-d', strtotime($post['updated_at'])) . "</lastmod><changefreq>monthly</changefreq><priority>0.7</priority></url>";
        }

        // Portfolio
        $portfolios = $db->fetchAll("SELECT slug, updated_at FROM portfolios WHERE is_active = 1");
        foreach ($portfolios as $item) {
            foreach ($languages as $lang) {
                $xml .= "<url><loc>{$baseUrl}/{$lang}/portfolio/{$item['slug']}</loc><lastmod>" . date('Y-m-d', strtotime($item['updated_at'])) . "</lastmod><changefreq>monthly</changefreq><priority>0.6</priority></url>";
            }
        }

        // Serviços
        $services = $db->fetchAll("SELECT slug, updated_at FROM services WHERE is_active = 1");
        foreach ($services as $svc) {
            foreach ($languages as $lang) {
                $xml .= "<url><loc>{$baseUrl}/{$lang}/servicos/{$svc['slug']}</loc><lastmod>" . date('Y-m-d', strtotime($svc['updated_at'])) . "</lastmod><changefreq>monthly</changefreq><priority>0.6</priority></url>";
            }
        }

        $xml .= '</urlset>';

        $response->setHeader('Content-Type', 'application/xml; charset=utf-8');
        $response->setBody($xml);
        $response->send();
    }

    /**
     * Gera robots.txt
     */
    public function robots(Request $request, Response $response): void
    {
        $baseUrl = Config::get('app.url', 'https://lrvweb.com.br');

        $robots = "User-agent: *\n";
        $robots .= "Allow: /\n";
        $robots .= "Disallow: /admin/\n";
        $robots .= "Disallow: /cliente/\n";
        $robots .= "Disallow: /api/\n";
        $robots .= "Disallow: /login\n";
        $robots .= "\n";
        $robots .= "Sitemap: {$baseUrl}/sitemap.xml\n";

        $response->setHeader('Content-Type', 'text/plain; charset=utf-8');
        $response->setBody($robots);
        $response->send();
    }
}
