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
     * Dados reais da LRV Web que a IA pode citar. Atualize aqui se mudarem planos ou serviços.
     */
    private const COMPANY_FACTS = <<<'TXT'
LRV Web (lrvweb.com.br) é uma empresa brasileira de tecnologia. Fatos que PODEM ser citados:
- Criação de sites institucionais, landing pages e lojas virtuais sob medida (programação própria, com painel administrativo).
- Sistemas web sob medida e automação de processos.
- Hospedagem VPS em cloud, com planos na página de hospedagem: Startup a partir de R$ 90/mês (1 vCPU, 2 GB RAM, 20 GB SSD), Essencial R$ 297 (2 vCPU, 4 GB, 40 GB SSD), Profissional R$ 697 (4 vCPU, 8 GB, 80 GB SSD), Business R$ 957 (8 vCPU, 16 GB, 160 GB SSD), Enterprise R$ 1.497 (16 vCPU, 32 GB, 300 GB SSD). Todos com proteção DDoS e SSL gratuito. Suporte por e-mail no Startup, e suporte especializado, prioritário, 24/7 e dedicado nos planos acima dele. Adicionais: backup diário (+R$ 90/mês) e suporte por WhatsApp (+R$ 290/mês). Também existe plano sob medida.
- Portfólio de projetos entregues e atendimento por formulário de contato.
Qualquer coisa que não esteja nesta lista NÃO deve ser afirmada sobre a LRV Web (nada de prêmios, número de clientes, anos de mercado, garantias ou uptime).
TXT;

    /** Pilares de conteúdo. O sorteio garante variedade e mistura venda com informação. */
    private const PILLARS = [
        'Hospedagem de sites, VPS e cloud: como escolher e quando migrar (conectar com os planos VPS da LRV Web)',
        'Criação de sites institucionais que passam credibilidade e geram contatos (conectar com o serviço de sites da LRV Web)',
        'Landing pages que convertem: estrutura, velocidade e erros comuns (conectar com o serviço da LRV Web)',
        'Lojas virtuais e e-commerce: o que importa para vender online (conectar com o serviço da LRV Web)',
        'Sistemas web sob medida e automação de processos para empresas (conectar com o serviço da LRV Web)',
        'Velocidade e SEO técnico de sites: Core Web Vitals, imagens, cache, hospedagem',
        'Segurança de sites: SSL, backups, atualizações, proteção contra ataques',
        'Marketing digital e presença online para pequenos negócios (Google Meu Negócio, SEO local, conteúdo)',
        'Inteligência artificial aplicada a pequenos negócios: atendimento, produtividade e automação',
        'Tendências consolidadas de tecnologia e web que impactam empresas (sem citar notícias ou lançamentos recentes)',
        'LGPD, acessibilidade e boas práticas de UX em sites',
    ];

    /**
     * Gera título, conteúdo e campos de SEO no idioma pedido.
     */
    private static function generateText(string $apiKey, string $model, string $language, string $topic): array
    {
        $langName = self::LANG_NAMES[$language];
        $db = Database::getInstance();

        // Serviços cadastrados no painel (complementam os fatos fixos)
        $servicesText = '';
        try {
            $services = $db->fetchAll("SELECT name, short_description FROM services WHERE is_active = 1 ORDER BY sort_order LIMIT 12");
            foreach ($services as $s) {
                $servicesText .= '- ' . $s['name'] . ($s['short_description'] ? ': ' . mb_substr(strip_tags((string) $s['short_description']), 0, 140) : '') . "\n";
            }
        } catch (\Throwable $e) {
            // sem serviços no contexto, segue só com os fatos fixos
        }

        // Títulos recentes no mesmo idioma, para não repetir assunto
        $recent = '';
        try {
            $rows = $db->fetchAll("SELECT title FROM blog_posts WHERE language = :l AND deleted_at IS NULL ORDER BY id DESC LIMIT 30", ['l' => $language]);
            $recent = implode("\n", array_map(fn($r) => '- ' . $r['title'], $rows));
        } catch (\Throwable $e) {
        }

        if ($topic !== '') {
            $topicInstruction = "ASSUNTO DEFINIDO: \"{$topic}\". Escreva um artigo ORIGINAL em {$langName} sobre esse assunto, adaptado ao público e às buscas desse idioma (não faça tradução literal).";
        } else {
            $pillar = self::PILLARS[array_rand(self::PILLARS)];
            $topicInstruction = "Nenhum assunto foi definido. Escolha um tema específico e útil dentro deste pilar: {$pillar}.";
        }

        $recentBlock = $recent !== '' ? "ARTIGOS JÁ PUBLICADOS (não repita o assunto nem o ângulo):\n{$recent}" : '';
        $servicesBlock = $servicesText !== '' ? "SERVIÇOS CADASTRADOS NO SITE:\n{$servicesText}" : '';
        $facts = self::COMPANY_FACTS;
        $base = '/' . $language;

        $prompt = <<<PROMPT
Você é redator sênior de conteúdo e SEO da LRV Web. Seu texto precisa ser útil de verdade para o leitor, fácil de escanear e, quando o assunto tiver relação com os serviços da LRV Web, apresentar a empresa como a solução.

{$topicInstruction}

{$recentBlock}

DADOS DA EMPRESA:
{$facts}
{$servicesBlock}

OBJETIVO: artigo em {$langName}, de 1000 a 1400 palavras, para ranquear no Google e gerar contatos. Defina UMA palavra-chave principal (a busca real que o público digitaria nesse idioma) e 4 a 5 secundárias.

JSON de saída, com estas chaves:
- title: título (H1) com a palavra-chave principal, no máximo 60 caracteres
- meta_title: no máximo 60 caracteres, palavra-chave no início
- meta_description: de 140 a 155 caracteres, com a palavra-chave e uma chamada para ação
- excerpt: resumo de até 160 caracteres
- keywords: 6 palavras-chave separadas por vírgula, a principal primeiro
- image_search: 2 a 4 palavras em inglês descrevendo a imagem de capa
- content: HTML do artigo, conforme a estrutura abaixo

ESTRUTURA E FORMATAÇÃO DO content (escaneável, nada de parede de texto):
1. Abertura: 2 a 3 frases curtas que prendem o leitor, com a palavra-chave nas primeiras 100 palavras.
2. Logo depois, um bloco "Resumo rápido" (em {$langName}): <h2> seguido de <ul> com 3 a 5 itens curtos, os pontos principais do artigo.
3. De 4 a 6 seções <h2>. A palavra-chave principal aparece em pelo menos um <h2>.
4. Parágrafos de no máximo 3 linhas. Destaque termos importantes com <strong>.
5. Em cada seção use pelo menos um destes elementos, variando: <ul> com itens curtos e objetivos, <ol> para passo a passo, checklist (itens começando com ✅), ou <h3> para dividir subtópicos. No artigo inteiro: pelo menos 3 listas.
6. Quando o assunto permitir comparação (tipos, planos, prós e contras, antes e depois), inclua uma <table> com <thead> e <tbody>, 3 a 5 linhas, textos curtos.
7. Inclua 1 <blockquote> com uma dica prática (em {$langName}, começando por "Dica:" ou equivalente no idioma).
8. Seção "Como a LRV Web pode ajudar" (traduza o título): quando o tema se relaciona com sites, hospedagem, e-commerce, sistemas, SEO, segurança ou automação, explique em 2 a 4 frases e uma lista curta como os serviços da LRV Web resolvem o problema do leitor, usando SÓ os DADOS DA EMPRESA. Se o tema for mais geral, faça uma ligação natural e breve.
9. Links internos naturais, no máximo 4 no total, só com estes caminhos: <a href='{$base}/hospedagem'>, <a href='{$base}/servicos'>, <a href='{$base}/portfolio'>, <a href='{$base}/contato'>. Para contratar hospedagem VPS use <a href='https://cloud.lrvweb.com.br/#planos'>.
10. Antes do FAQ, uma caixa de chamada para ação exatamente neste formato, com o texto adaptado ao assunto e ao idioma:
<div style='margin:32px 0;padding:24px;border-radius:12px;border:1px solid rgba(168,85,247,.45);background:rgba(168,85,247,.12)'><p><strong>TÍTULO CURTO DA CHAMADA</strong></p><p>Uma ou duas frases convidando o leitor a falar com a LRV Web.</p><p><a href='{$base}/contato'>TEXTO DO BOTÃO</a></p></div>
11. FAQ no final: <h2> com o título FAQ no idioma e 3 a 4 perguntas em <h3>, cada uma com resposta de 2 a 3 frases em <p>.
12. Não inclua o título do artigo dentro do content e não use <h1>. Em todos os atributos HTML use aspas simples.

QUALIDADE E VERACIDADE (muito importante, nada de fake news):
- Escreva só o que você tem certeza que é verdadeiro e consolidado. Na dúvida, omita.
- Não invente estatísticas, percentuais, estudos, pesquisas, citações, nomes de pessoas, datas, versões de produto, preços de terceiros ou "novidades". Se citar número, que seja um fato amplamente conhecido ou um dado da LRV Web listado acima.
- Você não tem acesso a notícias em tempo real. Não afirme que algo "acabou de ser lançado" ou "foi anunciado". Para assuntos de tecnologia e novidades, escreva sobre tendências e práticas já consolidadas.
- Sobre a LRV Web, afirme apenas o que está em DADOS DA EMPRESA. Preços da LRV Web devem aparecer como "a partir de" e com convite para conferir a página de hospedagem.
- Não prometa resultados garantidos (posição no Google, aumento de vendas, 100% de uptime).
- Tom profissional, direto e humano. Sem repetir a palavra-chave de forma forçada e sem enrolação.
- Revise antes de responder: remova qualquer afirmação que você não consiga sustentar.

Responda somente com o JSON.
PROMPT;

        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => 'Você é um redator especialista em SEO e marketing de conteúdo. Responda sempre com JSON válido.'],
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => 0.7,
            'max_tokens' => 7000,
            'response_format' => ['type' => 'json_object'],
        ];

        $ch = curl_init('https://api.openai.com/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer {$apiKey}"],
            CURLOPT_RETURNTRANSFER => true,
            // Abaixo dos 100s do Cloudflare, para falhar com mensagem clara em vez de 504
            CURLOPT_TIMEOUT => 95,
        ]);
        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($httpCode !== 200 || !$response) {
            $err = json_decode((string) $response, true);
            throw new \RuntimeException("OpenAI (HTTP {$httpCode}): " . ($err['error']['message'] ?? ($curlError ?: 'sem detalhes')));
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
                        CURLOPT_TIMEOUT => 95, // abaixo do limite de 100s do Cloudflare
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
