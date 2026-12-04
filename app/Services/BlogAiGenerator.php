<?php

/**
 * Gerador de posts de blog com IA (texto + SEO + imagem)
 *
 * Usado pelo painel (geração manual) e pelo cron (geração automática).
 * Gera o mesmo assunto em vários idiomas e reaproveita uma única imagem.
 *
 * @package App\Services
 */

declare(strict_types=1);

namespace App\Services;

use Core\Config;
use Core\Database;
use Core\Logger;

class BlogAiGenerator
{
    private const LANG_NAMES = [
        'pt' => 'Português Brasileiro',
        'en' => 'English (US)',
        'es' => 'Español (Latinoamérica)',
    ];

    /**
     * Gera tudo de uma vez (usado pelo cron, que não passa pelo Cloudflare).
     * Para o painel use generateOne() + createCover() em requisições separadas.
     *
     * @param string[] $languages Ex: ['pt', 'en', 'es']
     * @return array{results: array<int, array<string, mixed>>, image_error: ?string}
     */
    public static function generate(string $topic, array $languages, ?int $authorId = null): array
    {
        @set_time_limit(900);
        @ignore_user_abort(true);

        $languages = array_values(array_unique(array_filter(
            array_map('trim', $languages),
            fn($l) => isset(self::LANG_NAMES[$l])
        )));
        if (!$languages) {
            $languages = ['pt'];
        }

        $results = [];
        $baseTopic = $topic;
        $keyword = 'technology';

        foreach ($languages as $language) {
            $result = self::generateOne($baseTopic, $language, $authorId);
            $results[] = $result;

            if ($result['status'] === 'ok' && $baseTopic === '') {
                $baseTopic = $result['title'];
                $keyword = $result['image_search'] ?? $keyword;
            }
        }

        $imageError = null;
        $postIds = array_column(array_filter($results, fn($r) => $r['status'] === 'ok'), 'post_id');
        if ($postIds) {
            $imageError = self::createCover($keyword, $postIds)['error'];
        }

        return ['results' => $results, 'image_error' => $imageError];
    }

    /**
     * Gera e publica UM post em um idioma (sem imagem).
     *
     * @return array<string, mixed> status ok|error, lang, title, post_id, image_search
     */
    public static function generateOne(string $topic, string $language, ?int $authorId = null): array
    {
        @set_time_limit(300);
        @ignore_user_abort(true);

        if (!isset(self::LANG_NAMES[$language])) {
            return ['lang' => $language, 'status' => 'error', 'message' => 'Idioma inválido'];
        }

        $apiKey = Config::get('openai.api_key') ?: Config::setting('openai.api_key');
        if (empty($apiKey)) {
            return ['lang' => $language, 'status' => 'error', 'message' => 'API Key do OpenAI não configurada'];
        }

        $model = Config::setting('openai.model') ?: Config::get('openai.model', 'gpt-4o-mini');
        $db = Database::getInstance();

        $jobId = $db->insert('blog_ai_jobs', [
            'status' => 'processing',
            'language' => $language,
            'topic' => $topic,
            'started_at' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        try {
            $data = self::generateText($apiKey, $model, $language, $topic);

            $post = [
                'title' => $data['title'],
                'slug' => self::uniqueSlug($db, $data['title'], $language),
                'excerpt' => mb_substr((string) ($data['excerpt'] ?? ''), 0, 200),
                'content' => $data['content'] ?? '',
                'image' => '',
                'meta_title' => mb_substr((string) ($data['meta_title'] ?? $data['title']), 0, 70),
                'meta_description' => mb_substr((string) ($data['meta_description'] ?? ''), 0, 160),
                'meta_keywords' => mb_substr((string) ($data['keywords'] ?? ''), 0, 300),
                'tags' => mb_substr((string) ($data['keywords'] ?? ''), 0, 500),
                'status' => 'published',
                'is_ai_generated' => 1,
                'language' => $language,
                'published_at' => date('Y-m-d H:i:s'),
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($authorId) {
                $post['author_id'] = $authorId;
            }

            $postId = $db->insert('blog_posts', $post);

            $db->update('blog_ai_jobs', [
                'status' => 'completed',
                'post_id' => $postId,
                'generated_title' => $data['title'],
                'generated_content' => $data['content'] ?? '',
                'generated_meta' => json_encode($data, JSON_UNESCAPED_UNICODE),
                'completed_at' => date('Y-m-d H:i:s'),
            ], 'id = :id', ['id' => $jobId]);

            return [
                'lang' => $language,
                'status' => 'ok',
                'title' => $data['title'],
                'post_id' => $postId,
                'image_search' => (string) ($data['image_search'] ?? 'technology'),
            ];
        } catch (\Throwable $e) {
            $db->update('blog_ai_jobs', [
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'completed_at' => date('Y-m-d H:i:s'),
            ], 'id = :id', ['id' => $jobId]);
            Logger::error('Blog IA falhou', ['lang' => $language, 'error' => $e->getMessage()]);

            return ['lang' => $language, 'status' => 'error', 'message' => $e->getMessage()];
        }
    }

    /**
     * Gera a capa e aplica nos posts informados.
     *
     * @param int[] $postIds
     * @return array{image: string, error: ?string}
     */
    public static function createCover(string $keyword, array $postIds): array
    {
        @set_time_limit(300);
        @ignore_user_abort(true);

        $apiKey = Config::get('openai.api_key') ?: Config::setting('openai.api_key');
        if (empty($apiKey)) {
            return ['image' => '', 'error' => 'API Key do OpenAI não configurada'];
        }

        $error = null;
        $image = self::generateImage($apiKey, $keyword !== '' ? $keyword : 'technology', $error);

        $postIds = array_values(array_filter(array_map('intval', $postIds)));
        if ($image !== '' && $postIds) {
            $db = Database::getInstance();
            foreach ($postIds as $id) {
                $db->update('blog_posts', ['image' => $image, 'updated_at' => date('Y-m-d H:i:s')], 'id = :id AND is_ai_generated = 1', ['id' => $id]);
            }
        }

        return ['image' => $image, 'error' => $error];
    }

    /**
     * Gera título, conteúdo e campos de SEO no idioma pedido.
     */
    private static function generateText(string $apiKey, string $model, string $language, string $topic): array
    {
        $langName = self::LANG_NAMES[$language];
        $topicInstruction = $topic !== ''
            ? "O assunto do artigo é: \"{$topic}\". Escreva um artigo ORIGINAL em {$langName} sobre esse assunto, adaptado ao público e às buscas desse idioma (não faça tradução literal)."
            : "Escolha um tema relevante sobre desenvolvimento web, hospedagem de sites, marketing digital ou tecnologia para pequenos negócios.";

        $prompt = "Você é um redator sênior de SEO da LRV Web, empresa brasileira de desenvolvimento de sites, sistemas e hospedagem.
{$topicInstruction}

Escreva um artigo de blog otimizado para ranquear no Google, em {$langName}, com 900 a 1300 palavras.
Defina UMA palavra-chave principal (a busca real que o público digitaria no Google nesse idioma) e 4 a 5 secundárias.

Retorne um JSON com estas chaves:
- title: título (H1) com a palavra-chave principal, no máximo 60 caracteres
- meta_title: título para o Google, no máximo 60 caracteres, palavra-chave no início
- meta_description: de 140 a 155 caracteres, com a palavra-chave e uma chamada para ação
- excerpt: resumo de até 160 caracteres
- keywords: 6 palavras-chave separadas por vírgula, a principal primeiro
- image_search: 2 a 4 palavras em inglês descrevendo a imagem de capa
- content: HTML com <h2>, <h3>, <p>, <ul>, <li>, <strong>. Não use <h1>.

Regras do content:
- A palavra-chave principal aparece nas primeiras 100 palavras e em pelo menos um <h2>.
- Introdução curta, de 4 a 6 seções <h2> com subtítulos <h3> quando fizer sentido, e conclusão com chamada para ação convidando a falar com a LRV Web.
- Termine com uma seção de perguntas frequentes (FAQ), com 3 perguntas em <h3> e respostas em <p>.
- Texto natural e útil, sem repetir a palavra-chave de forma forçada. Não invente estatísticas, preços ou dados.
- Não inclua o título dentro do content.

Responda somente com o JSON.";

        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => 'Você é um redator especialista em SEO e marketing de conteúdo. Responda sempre com JSON válido.'],
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => 0.7,
            'max_tokens' => 5000,
            'response_format' => ['type' => 'json_object'],
        ];

        $ch = curl_init('https://api.openai.com/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer {$apiKey}"],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
        ]);
        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || !$response) {
            $err = json_decode((string) $response, true);
            throw new \RuntimeException("OpenAI (HTTP {$httpCode}): " . ($err['error']['message'] ?? 'sem detalhes'));
        }

        $result = json_decode($response, true);
        $content = (string) ($result['choices'][0]['message']['content'] ?? '');
        $content = preg_replace('/^```json\s*|\s*```$/m', '', trim($content));
        $data = json_decode($content, true);

        if (!is_array($data) || empty($data['title']) || empty($data['content'])) {
            throw new \RuntimeException('Resposta da IA sem título ou conteúdo');
        }

        return $data;
    }

    /**
     * Gera a imagem de capa. Retorna o caminho público ou '' se falhar ($error recebe o motivo).
     */
    private static function generateImage(string $apiKey, string $keyword, ?string &$error): string
    {
        $imageModel = Config::setting('openai.image_model') ?: Config::get('openai.image_model', 'gpt-image-2');
        // Modelos antigos salvos (inexistentes ou descontinuados na conta) caem no padrão atual
        if (in_array($imageModel, ['gpt-image-1', 'gpt-image-1-mini', 'dall-e-3'], true)) {
            $imageModel = 'gpt-image-2';
        }

        $prompt = "Create a professional, modern, visually appealing blog cover image related to: {$keyword}. Style: clean, minimal, tech-oriented, with purple and dark tones. IMPORTANT: Do NOT include any text, letters, words or typography in the image. Pure visual/graphic only.";

        // Tenta o modelo configurado e, se a conta não tiver acesso, os outros
        $candidates = array_values(array_unique([$imageModel, 'gpt-image-2']));

        try {
            $dir = ROOT_PATH . '/public/assets/img/blog/';
            if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
                throw new \RuntimeException('Não foi possível criar a pasta public/assets/img/blog');
            }
            if (!is_writable($dir)) {
                throw new \RuntimeException('Sem permissão de escrita em public/assets/img/blog');
            }

            $response = null;
            $errors = [];

            foreach ($candidates as $candidate) {
                // 1ª tentativa com tamanho e qualidade; se a API recusar algum parâmetro,
                // 2ª tentativa só com modelo e prompt (usa os padrões do modelo)
                $payloads = [
                    ['model' => $candidate, 'prompt' => $prompt, 'n' => 1, 'size' => '1536x1024', 'quality' => 'medium'],
                    ['model' => $candidate, 'prompt' => $prompt, 'n' => 1],
                ];

                foreach ($payloads as $payload) {
                    $ch = curl_init('https://api.openai.com/v1/images/generations');
                    curl_setopt_array($ch, [
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => json_encode($payload),
                        CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer {$apiKey}"],
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT => 180,
                    ]);
                    $body = curl_exec($ch);
                    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);

                    if ($httpCode === 200 && $body) {
                        $response = $body;
                        break 2;
                    }

                    $err = json_decode((string) $body, true);
                    $errors[] = "{$candidate} (HTTP {$httpCode}): " . ($err['error']['message'] ?? 'sem detalhes');

                    // Só tenta o payload simples quando o erro é de parâmetro
                    if ($httpCode !== 400 || stripos((string) ($err['error']['message'] ?? ''), 'does not exist') !== false) {
                        break;
                    }
                }
            }

            if ($response === null) {
                throw new \RuntimeException(implode(' | ', $errors));
            }

            $result = json_decode($response, true);
            $b64 = $result['data'][0]['b64_json'] ?? null;
            $remote = $result['data'][0]['url'] ?? null;
            $bytes = $b64 ? base64_decode($b64) : ($remote ? @file_get_contents($remote) : false);

            if (!$bytes || strlen($bytes) < 1000) {
                throw new \RuntimeException('A OpenAI não devolveu uma imagem válida');
            }

            $filename = 'ai_' . time() . '_' . uniqid() . '.png';
            if (file_put_contents($dir . $filename, $bytes) === false) {
                throw new \RuntimeException('Falha ao salvar a imagem no servidor');
            }

            return '/assets/img/blog/' . $filename;
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            Logger::warning('Geração de imagem IA falhou', ['error' => $error]);
            return '';
        }
    }

    private static function uniqueSlug(Database $db, string $title, string $language): string
    {
        $slug = mb_strtolower($title);
        $slug = strtr($slug, [
            'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'õ' => 'o', 'ô' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c', 'ñ' => 'n',
        ]);
        $slug = preg_replace('/[^a-z0-9\s-]/', '', $slug);
        $slug = trim((string) preg_replace('/[\s-]+/', '-', $slug), '-');
        $slug = mb_substr($slug, 0, 200);

        if ($slug === '') {
            $slug = 'post';
        }

        if ($db->fetchOne("SELECT id FROM blog_posts WHERE slug = :s", ['s' => $slug])) {
            $slug .= '-' . $language . '-' . date('Ymd');
            if ($db->fetchOne("SELECT id FROM blog_posts WHERE slug = :s", ['s' => $slug])) {
                $slug .= '-' . substr(uniqid(), -5);
            }
        }

        return $slug;
    }
}
