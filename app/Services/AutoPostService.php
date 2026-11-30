<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\Post;
use App\Libraries\AIWriter;
use Exception;
use InvalidArgumentException;

/**
 * Class AutoPostService
 *
 * Creates posts from outside the admin panel: the posting API, AI-generated
 * posts (using the AI Writer provider chosen in the admin panel, e.g. Grok)
 * and the scheduled auto-post cron job.
 *
 * Settings come from the server's .env file (never committed to Git):
 *   AUTOPOST_API_TOKEN    Secret token for the API. Empty = API disabled.
 *   AUTOPOST_CRON_KEY     Secret key for the cron URL. Empty = cron disabled.
 *   AUTOPOST_USER_ID      Author of created posts (default 1, the first admin).
 *   AUTOPOST_CATEGORY_ID  Default category ID.
 *   AUTOPOST_LANG_ID      Site language ID (default 1).
 *   AUTOPOST_STATUS       "draft" (default) or "publish".
 *   AUTOPOST_LANGUAGE     Language the AI writes in (default English).
 *   AUTOPOST_LENGTH       very_short | short | medium | long | very_long.
 *   AUTOPOST_TONE         e.g. neutral, professional, friendly.
 *   AUTOPOST_TOPICS       Topics for the cron job, separated by "|".
 */
class AutoPostService
{
    /** HTML tags allowed in post content coming from outside. */
    private const ALLOWED_TAGS = '<p><br><h3><h4><h5><ul><ol><li><strong><b><em><i><u><a><img><blockquote><table><thead><tbody><tr><th><td><figure><figcaption><span><code><pre><hr>';

    private object $postModel;

    public function __construct()
    {
        $this->postModel = model('PostModel');
    }

    /**
     * Read a setting from the server environment (.env). The API token falls back to the
     * connector token created in Admin > Content Settings > AI Writer, so no file editing is needed.
     */
    public static function setting(string $key, string $default = ''): string
    {
        $value = env($key);
        if ($value !== null && $value !== false && trim((string)$value) !== '') {
            return trim((string)$value);
        }

        if ($key === 'AUTOPOST_API_TOKEN') {
            $config = getContextValue('config');
            $token = (string)($config->ai_writer->connector_token ?? '');
            return $token !== '' ? $token : $default;
        }

        return $default;
    }

    /**
     * Create a post.
     *
     * @param array $data title (required), content (required HTML), summary, category_id,
     *                    tags (CSV or array), image_url, status (draft|publish), meta_title,
     *                    meta_description, source (stored for duplicate protection)
     * @return array{id:int,url:string,status:string}
     */
    public function createPost(array $data): array
    {
        $title = trim(strip_tags((string)($data['title'] ?? '')));
        $content = $this->cleanHtml((string)($data['content'] ?? ''));

        if (mb_strlen($title) < 3 || mb_strlen($title) > 500) {
            throw new InvalidArgumentException('title is required (3-500 characters).');
        }
        if (mb_strlen(strip_tags($content)) < 20) {
            throw new InvalidArgumentException('content is required (at least 20 characters of text).');
        }

        $categoryId = (int)($data['category_id'] ?? self::setting('AUTOPOST_CATEGORY_ID', '0'));
        if ($categoryId <= 0) {
            // No category given or configured: use the site's first category.
            $first = db_connect()->table('categories')->select('id')->orderBy('id', 'ASC')->limit(1)->get()->getRow();
            $categoryId = $first ? (int)$first->id : 0;
        }
        if ($categoryId <= 0 || !db_connect()->table('categories')->where('id', $categoryId)->countAllResults()) {
            throw new InvalidArgumentException('A valid category_id is required. Use GET /api/categories to list them.');
        }

        $status = strtolower((string)($data['status'] ?? self::setting('AUTOPOST_STATUS', 'draft')));
        if (!in_array($status, ['draft', 'publish'], true)) {
            throw new InvalidArgumentException('status must be "draft" or "publish".');
        }

        $summary = trim(strip_tags((string)($data['summary'] ?? '')));
        if ($summary === '') {
            $summary = word_limiter(strip_tags($content), 30);
        }

        $imageUrl = trim((string)($data['image_url'] ?? ''));
        if ($imageUrl !== '' && !preg_match('#^https?://#i', $imageUrl)) {
            throw new InvalidArgumentException('image_url must start with http:// or https://');
        }

        // Duplicate protection: the same title and content are never posted twice.
        $guid = md5('autopost|' . $title . '|' . strip_tags($content));
        if ($this->postModel->where('guid', $guid)->first()) {
            throw new InvalidArgumentException('This post already exists.');
        }

        $tags = $data['tags'] ?? '';
        if (is_array($tags)) {
            $tags = implode(',', $tags);
        }

        $post = new Post();
        $post->lang_id = (int)self::setting('AUTOPOST_LANG_ID', '1');
        $post->title = $title;
        $post->slug = strSlug($title) ?: 'post-' . uniqid();
        $post->guid = $guid;
        $post->summary = mb_substr($summary, 0, 1000);
        $post->content = $content;
        $post->category_id = $categoryId;
        $post->image_url = $imageUrl;
        $post->post_format = 'article';
        $post->user_id = (int)self::setting('AUTOPOST_USER_ID', '1');
        $post->status = $status === 'publish' ? 1 : 0;
        $post->visibility = 1;
        $post->meta_title = mb_substr(trim(strip_tags((string)($data['meta_title'] ?? $title))), 0, 500);
        $post->meta_description = mb_substr(trim(strip_tags((string)($data['meta_description'] ?? $summary))), 0, 1000);
        $post->meta_keywords = mb_substr(trim(strip_tags((string)$tags)), 0, 500);
        $post->created_at = dateTimeNow();

        if (!$this->postModel->trySave($post)) {
            throw new Exception('Could not save the post: ' . implode(', ', (array)$this->postModel->errors()));
        }
        $id = (int)$this->postModel->getInsertID();

        model('PageModel')->updateSlug('posts', $id);

        $saved = $this->postModel->find($id);
        if (!empty($tags) && $saved) {
            model('TagModel')->syncTagsForPost($saved, (string)$tags);
        }

        return [
            'id'     => $id,
            'url'    => $saved ? generatePostUrl($saved, base_url()) : '',
            'status' => $status,
        ];
    }

    /**
     * Ask the AI Writer (provider set in Admin > Content settings > AI Writer, e.g. Grok)
     * to write a post about $topic, then save it.
     */
    public function generatePost(object $config, string $topic, array $overrides = []): array
    {
        $topic = trim(strip_tags($topic));
        if (mb_strlen($topic) < 3) {
            throw new InvalidArgumentException('topic is required (at least 3 characters).');
        }

        $writer = new AIWriter($config);
        $result = $writer->write((object)[
            'topic'        => $topic,
            'langName'     => (string)($overrides['language'] ?? self::setting('AUTOPOST_LANGUAGE', 'English')),
            'tone'         => (string)($overrides['tone'] ?? self::setting('AUTOPOST_TONE', 'professional')),
            'length'       => (string)($overrides['length'] ?? self::setting('AUTOPOST_LENGTH', 'medium')),
            'generateType' => 'full',
        ]);

        if (($result['status'] ?? '') !== 'success' || empty($result['content'])) {
            throw new Exception('AI Writer failed: ' . ($result['message'] ?? 'empty response'));
        }

        return $this->createPost([
            'title'       => $result['title'] ?: $topic,
            'content'     => $result['content'],
            'summary'     => $result['summary'] ?? '',
            'tags'        => $result['keywords'] ?? '',
            'category_id' => $overrides['category_id'] ?? null,
            'status'      => $overrides['status'] ?? null,
            'image_url'   => $overrides['image_url'] ?? '',
        ]);
    }

    /**
     * Create a category the same way the admin panel does (Category entity + CategoryModel::create).
     * Returns the existing category if one with the same slug already exists in that language.
     *
     * @param array $data name (required), description, parent_id, color (#hex), show_on_menu, show_on_homepage
     */
    public function createCategory(array $data): array
    {
        $name = trim(strip_tags((string)($data['name'] ?? '')));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 200) {
            throw new InvalidArgumentException('name is required (2-200 characters).');
        }

        $langId = (int)self::setting('AUTOPOST_LANG_ID', '1');
        $categoryModel = model('CategoryModel');

        $parent = null;
        $parentId = (int)($data['parent_id'] ?? 0);
        if ($parentId > 0) {
            $parent = $categoryModel->find($parentId);
            if (!$parent) {
                throw new InvalidArgumentException('parent_id does not exist.');
            }
        }

        $color = (string)($data['color'] ?? '#2d65fe');
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $color = '#2d65fe';
        }

        $formData = [
            'lang_id'          => $langId,
            'name'             => $name,
            'description'      => mb_substr(trim(strip_tags((string)($data['description'] ?? ''))), 0, 500),
            'meta_title'       => $name,
            'parent_id'        => $parentId,
            'color'            => $color,
            'show_on_menu'     => isset($data['show_on_menu']) ? (int)(bool)$data['show_on_menu'] : 1,
            'show_on_homepage' => isset($data['show_on_homepage']) ? (int)(bool)$data['show_on_homepage'] : 1,
            'category_order'   => 0,
            'status'           => 1,
        ];

        $category = new \App\Entities\Category();
        $category->fill($formData);
        $category->handleCategoryForm($formData, $parent);
        $insertData = $category->toArray();

        $existing = $categoryModel->findBySlug((string)$insertData['slug'], $langId);
        if ($existing) {
            return ['id' => (int)$existing->id, 'name' => $existing->name, 'created' => false, 'note' => 'A category with this name already exists.'];
        }

        if (!$categoryModel->validate($insertData)) {
            throw new InvalidArgumentException(implode(' ', (array)$categoryModel->errors()));
        }

        $id = $categoryModel->create($insertData);
        if (!$id) {
            throw new Exception('Could not create the category.');
        }

        if (function_exists('clearContentCache')) {
            clearContentCache();
        }

        return ['id' => (int)$id, 'name' => $name, 'created' => true];
    }

    /** Recent posts, newest first. $status: all | draft | publish */
    public function listPosts(int $limit = 10, string $status = 'all'): array
    {
        $limit = max(1, min(50, $limit));
        $builder = db_connect()->table('posts')
            ->select('id, title, slug, status, category_id, created_at')
            ->orderBy('id', 'DESC')
            ->limit($limit);

        if ($status === 'draft') {
            $builder->where('status', 0);
        } elseif ($status === 'publish') {
            $builder->where('status', 1);
        }

        $rows = [];
        foreach ($builder->get()->getResult() as $row) {
            $rows[] = [
                'id'          => (int)$row->id,
                'title'       => $row->title,
                'status'      => (int)$row->status === 1 ? 'publish' : 'draft',
                'category_id' => (int)$row->category_id,
                'url'         => generatePostUrl($row, base_url()),
                'created_at'  => $row->created_at,
            ];
        }

        return $rows;
    }

    /**
     * Update an existing post. Only the given fields change.
     * Accepts: title, content, summary, category_id, image_url, status (draft|publish), tags.
     */
    public function updatePost(int $id, array $data): array
    {
        $post = $this->postModel->find($id);
        if (!$post) {
            throw new InvalidArgumentException("Post #$id was not found.");
        }

        $changes = [];

        if (isset($data['title'])) {
            $title = trim(strip_tags((string)$data['title']));
            if (mb_strlen($title) < 3 || mb_strlen($title) > 500) {
                throw new InvalidArgumentException('title must be 3-500 characters.');
            }
            $changes['title'] = $title;
        }
        if (isset($data['content'])) {
            $content = $this->cleanHtml((string)$data['content']);
            if (mb_strlen(strip_tags($content)) < 20) {
                throw new InvalidArgumentException('content must have at least 20 characters of text.');
            }
            $changes['content'] = $content;
        }
        if (isset($data['summary'])) {
            $changes['summary'] = mb_substr(trim(strip_tags((string)$data['summary'])), 0, 1000);
        }
        if (isset($data['category_id'])) {
            $categoryId = (int)$data['category_id'];
            if (!db_connect()->table('categories')->where('id', $categoryId)->countAllResults()) {
                throw new InvalidArgumentException('category_id does not exist.');
            }
            $changes['category_id'] = $categoryId;
        }
        if (isset($data['image_url'])) {
            $imageUrl = trim((string)$data['image_url']);
            if ($imageUrl !== '' && !preg_match('#^https?://#i', $imageUrl)) {
                throw new InvalidArgumentException('image_url must start with http:// or https://');
            }
            $changes['image_url'] = $imageUrl;
        }
        if (isset($data['status'])) {
            $status = strtolower((string)$data['status']);
            if (!in_array($status, ['draft', 'publish'], true)) {
                throw new InvalidArgumentException('status must be "draft" or "publish".');
            }
            $changes['status'] = $status === 'publish' ? 1 : 0;
        }

        if ($changes) {
            $changes['updated_at'] = dateTimeNow();
            db_connect()->table('posts')->where('id', $id)->update($changes);
        }

        if (isset($data['tags'])) {
            $tags = is_array($data['tags']) ? implode(',', $data['tags']) : (string)$data['tags'];
            model('TagModel')->syncTagsForPost($this->postModel->find($id), $tags);
        }

        $saved = $this->postModel->find($id);

        return [
            'id'      => $id,
            'title'   => $saved->title,
            'status'  => (int)$saved->status === 1 ? 'publish' : 'draft',
            'url'     => generatePostUrl($saved, base_url()),
            'changed' => array_values(array_diff(array_keys($changes), ['updated_at'])),
        ];
    }

    /** Pick the next topic for the cron job, rotating through AUTOPOST_TOPICS. */
    public function nextTopic(): ?string
    {
        $topics = array_values(array_filter(array_map('trim', explode('|', self::setting('AUTOPOST_TOPICS')))));
        if (empty($topics)) {
            return null;
        }

        $stateFile = WRITEPATH . 'cache/autopost_state.json';
        $state = is_file($stateFile) ? (json_decode((string)file_get_contents($stateFile), true) ?: []) : [];
        $index = ((int)($state['next'] ?? 0)) % count($topics);
        @file_put_contents($stateFile, json_encode(['next' => $index + 1, 'at' => dateTimeNow()]), LOCK_EX);

        return $topics[$index];
    }

    /** Keep safe formatting only: allowed tags, no scripts, no event handlers, no javascript: links. */
    private function cleanHtml(string $html): string
    {
        $html = preg_replace('#<(script|style|iframe|object|embed|form)\b[^>]*>.*?</\1>#is', '', $html) ?? '';
        $html = strip_tags($html, self::ALLOWED_TAGS);
        $html = preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? '';
        $html = preg_replace('/(href|src)\s*=\s*(["\']?)\s*(javascript|data|vbscript):[^"\'>\s]*\2/i', '$1="#"', $html) ?? '';

        return trim($html);
    }
}
