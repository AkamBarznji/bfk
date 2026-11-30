<?php

namespace App\Libraries;

use InvalidArgumentException;
use Exception;

/**
 * Class AIWriter
 *
 * A unified library to handle content generation using advanced AI models.
 * Supports OpenAI (ChatGPT), Google Gemini, xAI Grok and Anthropic Claude APIs, enforcing structured
 * JSON outputs optimized for CMS usage (Title, Summary, Keywords, Content).
 */
class AIWriter
{
    /** @var string The selected AI provider */
    protected string $provider;

    /** @var string The authentication API key for the selected provider */
    protected string $apiKey;

    /** @var string The specific model string to be used */
    protected string $model;

    // API Endpoints
    private const URL_OPENAI = 'https://api.openai.com/v1/chat/completions';
    private const URL_GEMINI = 'https://generativelanguage.googleapis.com/v1beta/models/';
    private const URL_GROK = 'https://api.x.ai/v1/chat/completions'; // OpenAI-compatible
    private const URL_CLAUDE = 'https://api.anthropic.com/v1/messages';

    /**
     * Defined models with their readable names categorized by provider
     * @var array
     */
    public static array $models = [
        'chatgpt' => [
            'gpt-5.4'      => 'GPT-5.4 (Standard)',
            'gpt-5.4-mini' => 'GPT-5.4 Mini (Fast)',
            'gpt-5.4-nano' => 'GPT-5.4 Nano (Budget)',
            'gpt-5.2'      => 'GPT-5.2 (Legacy Pro)',
            'gpt-4.1'      => 'GPT-4.1 (Legacy Stable)',
            'gpt-4.1-mini' => 'GPT-4.1 Mini (Legacy Budget)'
        ],
        'claude'  => [
            'claude-opus-5-5'   => 'Claude Opus 5.5 (Best)',
            'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (Fast)',
            'claude-haiku-5-5'  => 'Claude Haiku 5.5 (Budget)'
        ],
        'grok'    => [
            'grok-4.7' => 'Grok 4.7 (Latest)',
            'grok-4.6' => 'Grok 4.6',
            'grok-4.5' => 'Grok 4.5'
        ],
        'gemini'  => [
            'gemini-3.1-pro-preview'        => 'Gemini 3.1 Pro (Best)',
            'gemini-3.1-flash-lite-preview' => 'Gemini 3.1 Flash-Lite (Budget)',
            'gemini-3-flash-preview'        => 'Gemini 3.0 Flash (Fast)',
            'gemini-2.5-pro'                => 'Gemini 2.5 Pro (Stable)',
            'gemini-2.5-flash'              => 'Gemini 2.5 Flash (Legacy Fast)',
            'gemini-2.5-flash-lite'         => 'Gemini 2.5 Flash-Lite (Legacy Budget)'
        ]
    ];

    /**
     * Available writing tones
     * @var array
     */
    public static array $tones = [
        'neutral',
        'professional',
        'academic',
        'casual',
        'critical',
        'formal',
        'humorous',
        'inspirational',
        'persuasive'
    ];

    /**
     * Available content length configurations
     * @var array
     */
    public static array $lengths = [
        'very_short',
        'short',
        'medium',
        'long',
        'very_long'
    ];

    /**
     * Constructor
     *
     * Initializes the AI provider credentials and validates the selected model
     *
     * @param object $config The global configuration object containing 'ai_writer' settings.
     * @throws InvalidArgumentException If the configured model is not in the whitelist.
     */
    public function __construct($config)
    {
        $settings = $config->ai_writer;

        $this->provider = $settings->provider ?? 'chatgpt';

        // Select credentials based on provider
        if ($this->provider === 'gemini') {
            $this->apiKey = trim($settings->gemini_api_key ?? '');
            $this->model = $settings->gemini_model ?? 'gemini-2.5-flash-lite';
        } elseif ($this->provider === 'claude') {
            $this->apiKey = trim($settings->claude_api_key ?? '');
            $this->model = $settings->claude_model ?? 'claude-opus-5-5';
        } elseif ($this->provider === 'grok') {
            $this->apiKey = trim($settings->grok_api_key ?? '');
            $this->model = $settings->grok_model ?? 'grok-4.7';
        } else {
            $this->apiKey = trim($settings->chatgpt_api_key ?? '');
            $this->model = $settings->chatgpt_model ?? 'gpt-4.1-mini';
        }

        // Security: Strict Whitelist Validation
        if (!isset(self::$models[$this->provider][$this->model])) {
            throw new InvalidArgumentException("Invalid or unsupported AI model selected: {$this->model}");
        }
    }

    /**
     * Main execution method
     *
     * @param object $options Object containing parameters like 'topic', 'langName', 'tone', 'generateType', 'length'.
     * @return array Returns an associative array with 'status', 'title', 'content', etc. or an error message.
     */
    public function write(object $options): array
    {
        if (empty($this->apiKey)) {
            return ['status' => 'error', 'message' => "API Key is missing for {$this->provider}."];
        }

        try {
            $prompt = $this->buildPrompt($options);

            if ($this->provider === 'gemini') {
                return $this->runGemini($prompt);
            }

            if ($this->provider === 'grok') {
                return $this->runGrok($prompt);
            }

            if ($this->provider === 'claude') {
                return $this->runClaude($prompt, ($options->generateType ?? 'content_only') !== 'content_only');
            }

            return $this->runChatGPT($prompt);

        } catch (Exception $e) {
            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    /**
     * Builds the system prompt with dynamic JSON structure
     *
     * @param object $options The configuration object for the generation request.
     * @return string The generated prompt ready to be sent to the AI API.
     * @throws InvalidArgumentException If the 'topic' is missing from the options.
     */
    private function buildPrompt(object $options): string
    {
        if (empty($options->topic)) {
            throw new InvalidArgumentException('Topic is required');
        }

        $topic = $options->topic;
        $language = $options->langName ?? 'English';
        $tone = $options->tone ?? 'neutral';
        $genType = $options->generateType ?? 'content_only';
        $rawLength = $options->length ?? 'medium';

        $lengthMap = [
            'very_short' => 'STRICT MAX 100 words. 1 short paragraph only.',
            'short'      => 'STRICT 200–300 words. Quick news update. No filler.',
            'medium'     => 'STRICT 500–600 words. Standard blog post. Balanced detail.',
            'long'       => 'STRICT 900–1000 words. Detailed article. Comprehensive.',
            'very_long'  => 'MINIMUM 1200 words. In-depth analysis. Multiple sections.'
        ];
        $targetLength = $lengthMap[$rawLength] ?? 'STRICT 500–600 words';

        $seoRules = '';

        if ($genType === 'content_only') {
            $jsonStructure = <<<JSON
{
  "content": "HTML string"
}
JSON;
        } else {
            $jsonStructure = <<<JSON
{
  "title": "SEO-friendly title (max 70 chars)",
  "summary": "Meta description (max 160 chars)",
  "keywords": ["tag1", "tag2", "tag3"],
  "content": "HTML string"
}
JSON;
            $seoRules = <<<RULES
SEO Requirements:
- Title: Catchy, SEO-optimized.
- Keywords: 3-5 relevant, specific, high-traffic tags (No generic terms).
- Summary: Compelling meta description.
RULES;
        }

        return <<<PROMPT
Role: Expert Content Writer API. 
Constraint: Output ONLY valid JSON. No markdown blocks, no conversational text.

Task: Generate professional, ready-to-publish content for: "{$topic}"

Settings:
- Language: {$language} (Write ALL content values in this language. JSON keys MUST remain in English. Do NOT translate keys.)
- Tone: {$tone}
- Length: {$targetLength}

HTML & Structure Rules:
- CRITICAL: DO NOT repeat the Title at the start. Start directly with the text.
- CRITICAL: Organic Flow. Do not force subheadings. Use them only for distinct topic shifts.
- HTML Tags: Use <p>, <h3>, <ul>, <ol>, <li>, <strong> naturally and ONLY when necessary.
- Restricted Tags: STRICTLY NO <h1>, <h2>, <blockquote>.
- Format: Return a pure HTML string ready for CMS.

{$seoRules}

Output Format:
Return a single valid JSON object matching this structure:
{$jsonStructure}
PROMPT;
    }

    /**
     * Executes the request against the OpenAI API
     *
     * @param string $prompt The formatted system and user prompt.
     * @return array The standardized response array from the API.
     */
    private function runChatGPT(string $prompt): array
    {
        $payload = [
            'model'       => $this->model,
            'messages'    => [
                ['role' => 'system', 'content' => 'You are a JSON generator.'],
                ['role' => 'user', 'content' => $prompt]
            ],
            'temperature' => 0.7
        ];

        // Strict JSON Mode Check
        if (in_array($this->model, array_keys(self::$models['chatgpt']), true)) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
        ];

        return $this->sendRequest(self::URL_OPENAI, $payload, $headers);
    }

    /**
     * Executes the request against the Anthropic Claude Messages API.
     *
     * Uses structured outputs (output_config.format = json_schema) so the reply text is
     * always valid JSON, and server-side refusal fallbacks so a declined request is
     * retried on a fallback model instead of failing.
     *
     * @param string $prompt The formatted prompt.
     * @param bool $withSeo Whether title/summary/keywords are requested.
     * @return array The standardized response array from the API.
     */
    private function runClaude(string $prompt, bool $withSeo): array
    {
        $properties = ['content' => ['type' => 'string']];
        $required = ['content'];
        if ($withSeo) {
            $properties = [
                'title'    => ['type' => 'string'],
                'summary'  => ['type' => 'string'],
                'keywords' => ['type' => 'array', 'items' => ['type' => 'string']],
                'content'  => ['type' => 'string'],
            ];
            $required = ['title', 'summary', 'keywords', 'content'];
        }

        $payload = [
            'model'         => $this->model,
            'max_tokens'    => 16000,
            'messages'      => [['role' => 'user', 'content' => $prompt]],
            'output_config' => [
                'format' => [
                    'type'   => 'json_schema',
                    'schema' => [
                        'type'                 => 'object',
                        'properties'           => $properties,
                        'required'             => $required,
                        'additionalProperties' => false,
                    ],
                ],
            ],
            // Server-side refusal fallback (beta); Haiku has no server-side fallback.
        ];

        $headers = [
            'x-api-key: ' . $this->apiKey,
            'anthropic-version: 2026-10-21',
            'Content-Type: application/json',
        ];

        if ($this->model !== 'claude-haiku-5-5') {
            $payload['fallbacks'] = 'default';
            $headers[] = 'anthropic-beta: server-side-fallback-2026-07-01';
        }

        return $this->sendRequest(self::URL_CLAUDE, $payload, $headers, 180);
    }

    /**
     * Executes the request against the xAI Grok API (OpenAI-compatible format)
     *
     * @param string $prompt The formatted system and user prompt.
     * @return array The standardized response array from the API.
     */
    private function runGrok(string $prompt): array
    {
        $payload = [
            'model'           => $this->model,
            'messages'        => [
                ['role' => 'system', 'content' => 'You are a JSON generator.'],
                ['role' => 'user', 'content' => $prompt]
            ],
            'temperature'     => 0.7,
            'response_format' => ['type' => 'json_object']
        ];

        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
        ];

        return $this->sendRequest(self::URL_GROK, $payload, $headers);
    }

    /**
     * Executes the request against the Google Gemini API
     *
     * @param string $prompt The formatted prompt.
     * @return array The standardized response array from the API.
     */
    private function runGemini(string $prompt): array
    {
        $url = self::URL_GEMINI . $this->model . ':generateContent?key=' . $this->apiKey;

        $payload = [
            'contents'         => [
                ['parts' => [['text' => $prompt]]]
            ],
            'generationConfig' => [
                'temperature'      => 0.7,
                'responseMimeType' => 'application/json'
            ]
        ];

        $headers = ['Content-Type: application/json'];

        return $this->sendRequest($url, $payload, $headers);
    }

    /**
     * Shared cURL Handler for HTTP requests to AI APIs
     *
     * @param string $url The endpoint URL.
     * @param array $data The payload to be JSON encoded.
     * @param array $headers The HTTP headers.
     * @return array Returns the decoded response or an error array.
     */
    private function sendRequest(string $url, array $data, array $headers, int $timeout = 60): array
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));

        // Timeout settings to prevent hanging processes
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_USERAGENT, 'AIWriter/2.1');

        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        // Connection Error Handling
        if ($curlError) {
            return ['status' => 'error', 'message' => 'Connection Error: ' . $curlError];
        }

        $result = json_decode($response, true);

        // JSON Integrity Check
        if (json_last_error() !== JSON_ERROR_NONE) {
            return ['status' => 'error', 'message' => 'Invalid JSON received from API Provider.'];
        }

        // API Error Handling (HTTP != 200)
        if ($httpCode !== 200) {
            // OpenAI/Gemini: error.message; xAI Grok: error is a plain string
            $msg = $result['error']['message']
                ?? (is_string($result['error'] ?? null) ? $result['error'] : null)
                ?? 'Unknown API Error';
            return ['status' => 'error', 'message' => "API Error ($httpCode): $msg"];
        }

        return $this->parseResponse($result);
    }

    /**
     * Response Parser & Cleaner
     *
     * @param array $result The raw decoded JSON array from the API.
     * @return array Returns a mapped associative array containing status, title, content, etc.
     */
    private function parseResponse(array $result): array
    {
        $rawContent = '';

        if ($this->provider === 'claude') {
            // Claude: a declined request reports stop_reason "refusal"; content blocks may
            // include thinking blocks before the text block, so read text blocks only.
            if (($result['stop_reason'] ?? '') === 'refusal') {
                $why = $result['stop_details']['explanation'] ?? 'The model declined this topic.';
                return ['status' => 'error', 'message' => 'Claude declined the request: ' . $why];
            }
            foreach ($result['content'] ?? [] as $block) {
                if (($block['type'] ?? '') === 'text') {
                    $rawContent .= $block['text'] ?? '';
                }
            }
        } elseif ($this->provider === 'gemini') {
            // Robust Gemini path extraction (handles text or inlineData)
            $rawContent = $result['candidates'][0]['content']['parts'][0]['text']
                ?? $result['candidates'][0]['content']['text']
                ?? '';
        } else {
            // OpenAI standard path
            $rawContent = $result['choices'][0]['message']['content'] ?? '';
        }

        if (empty($rawContent)) {
            return ['status' => 'error', 'message' => 'Empty response from AI Provider'];
        }

        // Advanced Regex: Removes ```json ... ``` wrappers strictly
        if (preg_match('/```(?:json)?\s*(.*?)\s*```/s', $rawContent, $matches)) {
            $rawContent = $matches[1];
        }

        $parsedData = json_decode($rawContent, true);

        // Strict Validation: Fail if JSON is invalid
        if (json_last_error() !== JSON_ERROR_NONE) {
            return [
                'status'  => 'error',
                'message' => 'AI Response Parsing Failed: Invalid JSON format.',
                'raw'     => $rawContent // Useful for debugging
            ];
        }

        // Format keywords (Array to String)
        $keywords = '';
        if (isset($parsedData['keywords'])) {
            $keywords = is_array($parsedData['keywords'])
                ? implode(', ', $parsedData['keywords'])
                : $parsedData['keywords'];
        }

        return [
            'status'   => 'success',
            'title'    => $parsedData['title'] ?? '',
            'summary'  => $parsedData['summary'] ?? '',
            'keywords' => $keywords,
            'content'  => $parsedData['content'] ?? ''
        ];
    }

    /**
     * Parse AI JSON data from a raw string
     *
     * @param string|array $text The raw text or array to extract JSON from.
     * @return array|null Returns the decoded associative array, or null if invalid.
     */
    public function extractJson($text)
    {
        if (is_array($text)) {
            return $text;
        }

        if (!is_string($text)) {
            return [];
        }

        $text = preg_replace('/^```json/m', '', $text);
        $text = preg_replace('/^```/m', '', $text);

        $text = trim($text);

        $start = strpos($text, '{');
        $end = strrpos($text, '}');

        if ($start !== false && $end !== false) {
            $text = substr($text, $start, $end - $start + 1);
        }

        return json_decode($text, true);
    }
}