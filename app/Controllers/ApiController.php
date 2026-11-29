<?php

namespace App\Controllers;

use App\Services\AutoPostService;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

/**
 * Posting API and auto-post cron.
 *
 *   GET  /api/categories        List categories (id, name)       Bearer token
 *   POST /api/posts             Create a post from JSON          Bearer token
 *   POST /api/posts/generate    AI writes and saves a post       Bearer token
 *   GET  /service/cron/autopost?key=...  AI post on next topic  AUTOPOST_CRON_KEY
 *
 * The token and key are set in the server's .env (see AutoPostService).
 */
class ApiController extends BaseController
{
    private function json(array $data, int $code = 200): ResponseInterface
    {
        return $this->response->setStatusCode($code)->setJSON($data);
    }

    /** Constant-time check of the Authorization: Bearer token. Returns an error response or null. */
    private function authorize(): ?ResponseInterface
    {
        $token = AutoPostService::setting('AUTOPOST_API_TOKEN');
        if (strlen($token) < 24) {
            return $this->json(['error' => 'API is disabled. Set AUTOPOST_API_TOKEN (24+ characters) in .env.'], 503);
        }

        $header = $this->request->getHeaderLine('Authorization');
        $given = preg_match('/^Bearer\s+(.+)$/i', $header, $m) ? trim($m[1]) : '';

        if ($given === '' || !hash_equals($token, $given)) {
            return $this->json(['error' => 'Unauthorized.'], 401);
        }

        return null;
    }

    /** JSON body, or form fields as a fallback. */
    private function input(): array
    {
        $json = $this->request->getJSON(true);
        if (is_array($json)) {
            return $json;
        }
        return (array)$this->request->getPost();
    }

    public function categories()
    {
        if ($error = $this->authorize()) {
            return $error;
        }

        $rows = db_connect()->table('categories')
            ->select('id, name, parent_id, lang_id')
            ->orderBy('lang_id, parent_id, id')
            ->get()->getResultArray();

        return $this->json(['categories' => $rows]);
    }

    public function createPost()
    {
        if ($error = $this->authorize()) {
            return $error;
        }

        try {
            $result = (new AutoPostService())->createPost($this->input());
            return $this->json(['success' => true] + $result, 201);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            log_message('error', '[API createPost] ' . $e->getMessage());
            return $this->json(['error' => 'Server error while creating the post.'], 500);
        }
    }

    public function generatePost()
    {
        if ($error = $this->authorize()) {
            return $error;
        }

        $input = $this->input();
        @set_time_limit(180);

        try {
            $result = (new AutoPostService())->generatePost($this->config, (string)($input['topic'] ?? ''), $input);
            return $this->json(['success' => true] + $result, 201);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            log_message('error', '[API generatePost] ' . $e->getMessage());
            return $this->json(['error' => $e->getMessage()], 502);
        }
    }

    /** Called by the server's scheduler (aaPanel Cron) to publish/draft one AI post. */
    public function cronAutoPost()
    {
        $key = AutoPostService::setting('AUTOPOST_CRON_KEY');
        $given = (string)$this->request->getGet('key');

        if (strlen($key) < 24 || $given === '' || !hash_equals($key, $given)) {
            return $this->json(['error' => 'Not found.'], 404);
        }

        @set_time_limit(180);
        $service = new AutoPostService();
        $topic = $service->nextTopic();

        if ($topic === null) {
            return $this->json(['error' => 'No topics. Set AUTOPOST_TOPICS in .env (separate topics with |).'], 422);
        }

        try {
            $result = $service->generatePost($this->config, $topic);
            return $this->json(['success' => true, 'topic' => $topic] + $result, 201);
        } catch (Throwable $e) {
            log_message('error', '[Cron autopost] ' . $e->getMessage());
            return $this->json(['error' => $e->getMessage(), 'topic' => $topic], 502);
        }
    }
}
