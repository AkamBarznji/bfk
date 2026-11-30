<?php

namespace App\Controllers;

use App\Services\AutoPostService;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

/**
 * MCP (Model Context Protocol) server, so Grok (grok.com/connectors) and
 * Claude (custom connectors) can manage posts from a chat.
 *
 * URL to give the chat app:  https://YOUR-SITE/mcp/<AUTOPOST_API_TOKEN>
 *   or https://YOUR-SITE/mcp with API Key / Bearer token = AUTOPOST_API_TOKEN
 * Transport: Streamable HTTP, stateless, JSON responses (POST only).
 */
class McpController extends BaseController
{
    private const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    private function tools(): array
    {
        $status = ['type' => 'string', 'enum' => ['draft', 'publish'], 'description' => 'draft = save for review (default), publish = live now'];

        return [
            [
                'name'        => 'list_categories',
                'description' => 'List the site categories with their IDs. Call this before creating a post if you do not know the category_id.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()],
            ],
            [
                'name'        => 'create_category',
                'description' => 'Create a category, or a subcategory when parent_id is given. If a category with the same name already exists under the same parent and language, the existing one is returned instead of a duplicate. Call list_categories first to find parent IDs.',
                'inputSchema' => ['type' => 'object', 'required' => ['name'], 'properties' => [
                    'name'             => ['type' => 'string', 'description' => 'Category name (max 255 characters)'],
                    'parent_id'        => ['type' => 'integer', 'description' => 'Parent category ID for a subcategory (optional, 0 or empty = top-level)'],
                    'description'      => ['type' => 'string', 'description' => 'Short description / meta description (optional)'],
                    'keywords'         => ['type' => 'string', 'description' => 'Comma-separated SEO keywords (optional)'],
                    'slug'             => ['type' => 'string', 'description' => 'URL slug (optional, generated from the name)'],
                    'color'            => ['type' => 'string', 'description' => 'Hex colour like #1e88e5 for top-level categories (optional; subcategories inherit the parent colour)'],
                    'lang_id'          => ['type' => 'integer', 'description' => 'Language ID (optional; defaults to the parent language or the site default language)'],
                    'show_on_menu'     => ['type' => 'boolean', 'description' => 'Show in the main menu (default true)'],
                    'show_on_homepage' => ['type' => 'boolean', 'description' => 'Show as a block on the homepage (default true, top-level only)'],
                ]],
            ],
            [
                'name'        => 'list_posts',
                'description' => 'List the most recent posts on the site with id, title, status and URL.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'limit'  => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'How many posts (default 10)'],
                    'status' => ['type' => 'string', 'enum' => ['all', 'draft', 'publish'], 'description' => 'Filter (default all)'],
                ]],
            ],
            [
                'name'        => 'create_post',
                'description' => 'Create a new article on the website. Write the full article yourself in HTML (use <p>, <h3>, <ul>, <li>, <strong>; no <h1>). Saved as a draft unless status is "publish".',
                'inputSchema' => ['type' => 'object', 'required' => ['title', 'content'], 'properties' => [
                    'title'       => ['type' => 'string', 'description' => 'Post title (max 500 characters)'],
                    'content'     => ['type' => 'string', 'description' => 'Article body as HTML'],
                    'summary'     => ['type' => 'string', 'description' => 'Short summary / meta description (optional)'],
                    'category_id' => ['type' => 'integer', 'description' => 'Category ID from list_categories (optional, a default is used)'],
                    'tags'        => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '3-5 tags (optional)'],
                    'image_url'   => ['type' => 'string', 'description' => 'Featured image URL starting with https:// (optional)'],
                    'status'      => $status,
                ]],
            ],
            [
                'name'        => 'generate_post_with_ai',
                'description' => "Have the website's own AI Writer (configured in the admin panel, e.g. Grok) write and save a post about a topic.",
                'inputSchema' => ['type' => 'object', 'required' => ['topic'], 'properties' => [
                    'topic'       => ['type' => 'string', 'description' => 'What the post should be about'],
                    'category_id' => ['type' => 'integer', 'description' => 'Category ID (optional)'],
                    'language'    => ['type' => 'string', 'description' => 'e.g. English, Kurdish (Sorani) (optional)'],
                    'length'      => ['type' => 'string', 'enum' => ['very_short', 'short', 'medium', 'long', 'very_long']],
                    'status'      => $status,
                ]],
            ],
            [
                'name'        => 'update_post',
                'description' => 'Edit an existing post by id. Only the fields you send are changed. Use status "publish" to publish a draft or "draft" to unpublish.',
                'inputSchema' => ['type' => 'object', 'required' => ['id'], 'properties' => [
                    'id'          => ['type' => 'integer', 'description' => 'Post id from list_posts'],
                    'title'       => ['type' => 'string'],
                    'content'     => ['type' => 'string', 'description' => 'New HTML body'],
                    'summary'     => ['type' => 'string'],
                    'category_id' => ['type' => 'integer'],
                    'tags'        => ['type' => 'array', 'items' => ['type' => 'string']],
                    'image_url'   => ['type' => 'string'],
                    'status'      => $status,
                ]],
            ],
        ];
    }

    public function handle(string $token = '')
    {
        $secret = AutoPostService::setting('AUTOPOST_API_TOKEN');

        // Token in the URL (/mcp/<token>) or as "Authorization: Bearer <token>" (the API Key field in Grok/Claude).
        if ($token === '' && preg_match('/^Bearer\s+(.+)$/i', $this->request->getHeaderLine('Authorization'), $m)) {
            $token = trim($m[1]);
        }

        if (strlen($secret) < 24 || $token === '' || !hash_equals($secret, $token)) {
            return $this->response->setStatusCode(404)->setJSON(['error' => 'Not found.']);
        }

        if (strtoupper($this->request->getMethod()) !== 'POST') {
            // No server-to-client stream in this stateless server.
            return $this->response->setStatusCode(405)->setHeader('Allow', 'POST')->setJSON(['error' => 'Method not allowed. Use POST.']);
        }

        $body = json_decode((string)$this->request->getBody(), true);
        if (!is_array($body)) {
            return $this->rpcResponse($this->rpcError(null, -32700, 'Parse error'));
        }

        // Batch or single message
        $isBatch = array_is_list($body);
        $messages = $isBatch ? $body : [$body];
        $replies = [];

        foreach ($messages as $msg) {
            $reply = $this->dispatch(is_array($msg) ? $msg : []);
            if ($reply !== null) {
                $replies[] = $reply;
            }
        }

        if (empty($replies)) {
            return $this->response->setStatusCode(202)->setContentType('application/json')->setBody(''); // notifications only
        }

        return $this->rpcResponse($isBatch ? $replies : $replies[0]);
    }

    private function dispatch(array $msg): ?array
    {
        $id = $msg['id'] ?? null;
        $method = (string)($msg['method'] ?? '');
        $params = (array)($msg['params'] ?? []);

        // Notifications (no id) get no reply.
        if (!array_key_exists('id', $msg)) {
            return null;
        }

        switch ($method) {
            case 'initialize':
                $requested = (string)($params['protocolVersion'] ?? '');
                return $this->rpcResult($id, [
                    'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
                    'capabilities'    => ['tools' => ['listChanged' => false]],
                    'serverInfo'      => ['name' => 'website-posts', 'title' => 'Website posts', 'version' => '1.0.0'],
                    'instructions'    => 'Manage articles on this website. Posts are saved as drafts unless status is "publish". Use list_categories to find category IDs, and create_category to add a category or subcategory when none fits.',
                ]);

            case 'ping':
                return $this->rpcResult($id, new \stdClass());

            case 'tools/list':
                return $this->rpcResult($id, ['tools' => $this->tools()]);

            case 'tools/call':
                return $this->rpcResult($id, $this->callTool((string)($params['name'] ?? ''), (array)($params['arguments'] ?? [])));

            default:
                return $this->rpcError($id, -32601, "Method not found: $method");
        }
    }

    private function callTool(string $name, array $args): array
    {
        $service = new AutoPostService();

        try {
            switch ($name) {
                case 'list_categories':
                    $data = db_connect()->table('categories')->select('id, name, slug, parent_id, lang_id')->orderBy('lang_id, parent_id, id')->get()->getResultArray();
                    break;
                case 'create_category':
                    $data = $this->createCategory($args);
                    break;
                case 'list_posts':
                    $data = $service->listPosts((int)($args['limit'] ?? 10), (string)($args['status'] ?? 'all'));
                    break;
                case 'create_post':
                    $data = $service->createPost($args);
                    break;
                case 'generate_post_with_ai':
                    @set_time_limit(180);
                    $data = $service->generatePost($this->config, (string)($args['topic'] ?? ''), $args);
                    break;
                case 'update_post':
                    $data = $service->updatePost((int)($args['id'] ?? 0), $args);
                    break;
                default:
                    return $this->toolText("Unknown tool: $name", true);
            }

            return $this->toolText(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        } catch (\InvalidArgumentException $e) {
            return $this->toolText('Error: ' . $e->getMessage(), true);
        } catch (Throwable $e) {
            log_message('error', "[MCP $name] " . $e->getMessage());
            return $this->toolText('Error: ' . $e->getMessage(), true);
        }
    }

    /**
     * Create a category or subcategory through the same model/entity path as the admin panel.
     * Returns the existing category instead of creating a duplicate with the same name/parent/language.
     */
    private function createCategory(array $args): array
    {
        $name = trim(strip_tags((string)($args['name'] ?? '')));
        if ($name === '') {
            throw new \InvalidArgumentException('name is required.');
        }
        if (mb_strlen($name) > 255) {
            throw new \InvalidArgumentException('name must be 255 characters or fewer.');
        }

        $categoryModel = model('CategoryModel');
        $db = db_connect();

        $parentId = max(0, (int)($args['parent_id'] ?? 0));
        $parent = null;
        if ($parentId > 0) {
            $parent = $db->table('categories')->where('id', $parentId)->get()->getRow();
            if (!$parent) {
                throw new \InvalidArgumentException("Parent category $parentId does not exist. Call list_categories to see valid IDs.");
            }
        }

        // Language: explicit > parent's > site default.
        $langId = (int)($args['lang_id'] ?? 0);
        if ($langId <= 0) {
            $langId = $parent ? (int)$parent->lang_id : (int)($this->activeLang->id ?? 1);
        }
        if ($parent && (int)$parent->lang_id !== $langId) {
            throw new \InvalidArgumentException('A subcategory must use the same language as its parent (lang_id ' . (int)$parent->lang_id . ').');
        }
        if (!$db->table('languages')->where('id', $langId)->countAllResults()) {
            throw new \InvalidArgumentException("Language $langId does not exist.");
        }

        // No duplicates: same name (case-insensitive) under the same parent and language.
        $existing = $db->table('categories')
            ->where('parent_id', $parentId)
            ->where('lang_id', $langId)
            ->where('LOWER(name)', mb_strtolower($name))
            ->get()->getRow();
        if ($existing) {
            return [
                'id'        => (int)$existing->id,
                'name'      => $existing->name,
                'slug'      => $existing->slug,
                'parent_id' => (int)$existing->parent_id,
                'lang_id'   => (int)$existing->lang_id,
                'existing'  => true,
            ];
        }

        $formData = [
            'name'      => $name,
            'parent_id' => $parentId,
            'slug'      => trim(strip_tags((string)($args['slug'] ?? ''))),
        ];

        $category = new \App\Entities\Category();
        $category->fill([
            'lang_id'          => $langId,
            'name'             => $name,
            'meta_title'       => mb_substr($name, 0, 255),
            'description'      => mb_substr(trim(strip_tags((string)($args['description'] ?? ''))), 0, 500),
            'keywords'         => mb_substr(trim(strip_tags((string)($args['keywords'] ?? ''))), 0, 500),
            'category_order'   => 0,
            'show_on_menu'     => array_key_exists('show_on_menu', $args) ? (int)(bool)$args['show_on_menu'] : 1,
            'show_on_homepage' => $parent ? 0 : (array_key_exists('show_on_homepage', $args) ? (int)(bool)$args['show_on_homepage'] : 1),
            'is_premium'       => $parent ? (int)($parent->is_premium ?? 0) : 0,
            'status'           => 1,
        ]);

        if (!$parent) {
            $color = trim((string)($args['color'] ?? ''));
            $category->color = preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : '#2d65fe';
        }

        // Same slug / colour / block-type rules as the admin form.
        $category->handleCategoryForm($formData, $parent);

        // Make the slug unique within the language.
        $baseSlug = $category->slug;
        $slug = $baseSlug;
        for ($i = 2; $db->table('categories')->where('lang_id', $langId)->where('slug', $slug)->countAllResults(); $i++) {
            $slug = $baseSlug . '-' . $i;
        }
        $category->slug = $slug;

        $insertData = $category->toArray();
        if (!$categoryModel->validate($insertData)) {
            throw new \InvalidArgumentException(implode(' ', $categoryModel->errors()));
        }

        $newId = $categoryModel->create($insertData);
        if (!$newId) {
            throw new \RuntimeException('Could not create the category.');
        }

        clearContentCache();

        return [
            'id'        => (int)$newId,
            'name'      => $name,
            'slug'      => $slug,
            'parent_id' => $parentId,
            'lang_id'   => $langId,
            'existing'  => false,
        ];
    }

    private function toolText(string $text, bool $isError = false): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError];
    }

    private function rpcResult($id, $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function rpcError($id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    private function rpcResponse(array $payload): ResponseInterface
    {
        return $this->response->setStatusCode(200)
            ->setContentType('application/json')
            ->setBody(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
