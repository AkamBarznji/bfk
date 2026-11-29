<?php

namespace App\Services;

/**
 * A service class responsible for generating structured data (JSON-LD)
 * for search engine optimization.
 */
class JsonLdService
{
    /**
     * Generates the JSON-LD script tag for the requested schema types.
     */
    public function generate(array $types, array $data = []): string
    {
        if (empty($types)) {
            return '';
        }

        $schemas = [];
        $data['baseSettings'] = getContextValue('settings') ?? null;
        $data['activeLang'] = getContextValue('activeLang') ?? null;

        foreach (array_unique($types) as $type) {
            $schema = match ($type) {
                'website' => $this->buildWebsiteSchema($data),
                'organization' => $this->buildOrganizationSchema($data),
                'news_article' => $this->buildNewsArticleSchema($data),
                'recipe' => $this->buildRecipeSchema($data),
                'event' => $this->buildEventSchema($data),
                'breadcrumb' => $this->buildBreadcrumbSchema($data),
                default => []
            };

            if (!empty($schema)) {
                $schemas[] = $schema;
            }
        }

        if (empty($schemas)) {
            return '';
        }

        $outputSchema = count($schemas) > 1
            ? ['@context' => 'https://schema.org', '@graph' => $schemas]
            : array_merge(['@context' => 'https://schema.org'], $schemas[0]);

        try {
            $json = json_encode(
                $outputSchema,
                JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE
                | JSON_HEX_TAG
                | JSON_HEX_AMP
                | JSON_HEX_APOS
                | JSON_HEX_QUOT
                | JSON_INVALID_UTF8_SUBSTITUTE
                | JSON_THROW_ON_ERROR
              //  | JSON_PRETTY_PRINT
            );
        } catch (\JsonException $e) {
            log_message('error', '[JsonLdService::generate] JSON encode failed: ' . $e->getMessage());
            return '';
        }

        return '<script type="application/ld+json">' . "\n" . $json . "\n" . '</script>';
    }

    /**
     * Builds the WebSite schema.
     */
    private function buildWebsiteSchema(array $data): array
    {
        $baseSettings = $data['baseSettings'] ?? null;
        $name = $this->cleanText($baseSettings->application_name ?? '');

        $schema = ['@type' => 'WebSite', '@id' => $this->schemaId('website'), 'url' => base_url()];

        if ($name !== '') {
            $schema['name'] = $name;
        }

        return $schema;
    }

    /**
     * Builds the Organization schema.
     */
    private function buildOrganizationSchema(array $data): array
    {
        $baseSettings = $data['baseSettings'] ?? null;
        $schema = $this->buildPublisherSchema($baseSettings);

        if (empty($schema)) {
            return [];
        }

        $socialObjects = getSiteSocialLinks($baseSettings);
        $socialLinks = [];

        if (!empty($socialObjects)) {
            foreach ($socialObjects as $item) {
                $url = $this->normalizeUrl($item->url ?? '');
                if ($url !== '') {
                    $socialLinks[] = $url;
                }
            }
        }

        if (!empty($socialLinks)) {
            $schema['sameAs'] = array_values(array_unique($socialLinks));
        }

        return $schema;
    }

    /**
     * Builds the BreadcrumbList schema.
     */
    private function buildBreadcrumbSchema(array $data): array
    {
        $breadcrumbTree = $data['breadcrumb'] ?? [];
        if (empty($breadcrumbTree)) {
            return [];
        }

        $elements = [
            [
                '@type'    => 'ListItem',
                'position' => 1,
                'name'     => trans('posts'),
                'item'     => $this->normalizeUrl(generateURL('posts'))
            ]
        ];

        foreach ($breadcrumbTree as $item) {
            $name = $this->cleanText($item->name ?? $item->cat_name ?? '');
            $itemUrl = !empty($item->url) ? $item->url : generateCategoryUrl($item);
            $itemUrl = $this->normalizeUrl($itemUrl);

            if ($name === '' || $itemUrl === '') {
                continue;
            }

            $elements[] = [
                '@type'    => 'ListItem',
                'position' => count($elements) + 1,
                'name'     => $name,
                'item'     => $itemUrl
            ];
        }

        return count($elements) >= 2 ? [
            '@type'           => 'BreadcrumbList',
            'itemListElement' => $elements
        ] : [];
    }

    /**
     * Builds the NewsArticle schema.
     */
    private function buildNewsArticleSchema(array $data): array
    {
        $post = $data['post'] ?? null;
        if (empty($post)) {
            return [];
        }

        $title = $this->cleanText($post->title ?? '');
        $postUrl = $this->normalizeUrl(generatePostUrl($post));

        if ($title === '' || $postUrl === '') {
            return [];
        }

        $baseSettings = $data['baseSettings'] ?? null;
        $activeLang = $data['activeLang'] ?? null;
        $postVideo = $data['postVideo'] ?? null;
        $isPremium = $this->isPremiumContent($post);

        $datePublished = $this->formatDateTime($post->created_at ?? null);
        $dateModified = $this->formatDateTime($post->updated_at ?? null) ?: $datePublished;
        $imageUrl = $this->normalizeUrl(getPostImageUrl($post, 'big'));

        $schema = [
            '@type'               => 'NewsArticle',
            '@id'                 => $postUrl . '#article',
            'mainEntityOfPage'    => ['@type' => 'WebPage', '@id' => $postUrl],
            'headline'            => $title,
            'name'                => $title,
            'datePublished'       => $datePublished,
            'dateModified'        => $dateModified,
            'description'         => $this->cleanText($post->summary ?? ''),
            'inLanguage'          => $this->cleanText($activeLang->language_code ?? ''),
            'isAccessibleForFree' => !$isPremium
        ];

        $author = $this->buildAuthorSchema($post);
        if (!empty($author)) {
            $schema['author'] = $author;
        }

        $publisher = $this->buildPublisherSchema($baseSettings);
        if (!empty($publisher)) {
            $schema['publisher'] = $publisher;
        }

        if ($imageUrl !== '') {
            $schema['image'] = [$imageUrl];
        }

        if (!$isPremium) {
            $articleBody = $this->cleanText($post->content ?? $post->summary ?? '', 5000);
            if ($articleBody !== '') {
                $schema['articleBody'] = $articleBody;
            }
        }

        $video = $this->buildVideoSchema($post, $postVideo);
        if (!empty($video)) {
            $schema['video'] = $video;
        }

        $keywords = $this->buildKeywords($post->meta_keywords ?? '');
        if (!empty($keywords)) {
            $schema['keywords'] = $keywords;
        }

        return $this->cleanSchema($schema);
    }

    /**
     * Builds the Recipe schema.
     */
    private function buildRecipeSchema(array $data): array
    {
        $post = $data['post'] ?? null;
        if (empty($post)) {
            return [];
        }

        $title = $this->cleanText($post->title ?? '');
        $postUrl = $this->normalizeUrl(generatePostUrl($post));
        $imageUrl = $this->normalizeUrl(getPostImageUrl($post, 'big'));

        // Google Recipe rich results require name and image.
        if ($title === '' || $imageUrl === '') {
            return [];
        }

        $dataRecipe = $data['post']->post_data ?? null;
        $postListItems = $data['postListItems'] ?? [];
        $postVideo = $data['postVideo'] ?? null;
        $isPremium = $this->isPremiumContent($post);

        $prepTime = (int)($dataRecipe->prep_time ?? 0);
        $cookTime = (int)($dataRecipe->cook_time ?? 0);
        $totalTime = $prepTime + $cookTime;
        $serving = $this->cleanText($dataRecipe->serving ?? '');

        $schema = [
            '@type'               => 'Recipe',
            '@id'                 => $postUrl !== '' ? $postUrl . '#recipe' : null,
            'name'                => $title,
            'image'               => [$imageUrl],
            'datePublished'       => $this->formatDateTime($post->created_at ?? null),
            'description'         => $this->cleanText($post->summary ?? ''),
            'prepTime'            => $prepTime > 0 ? "PT{$prepTime}M" : null,
            'cookTime'            => $cookTime > 0 ? "PT{$cookTime}M" : null,
            'totalTime'           => $totalTime > 0 ? "PT{$totalTime}M" : null,
            'recipeYield'         => $serving !== '' ? $serving : null,
            'isAccessibleForFree' => !$isPremium
        ];

        $author = $this->buildAuthorSchema($post);
        if (!empty($author)) {
            $schema['author'] = $author;
        }

        if (!$isPremium && !empty($postListItems)) {
            $instructions = [];

            foreach ($postListItems as $item) {
                $stepName = $this->cleanText($item->title ?? '');
                $stepText = $this->cleanText($item->content ?? $item->title ?? '');

                if ($stepText === '') {
                    continue;
                }

                $step = ['@type' => 'HowToStep', 'text' => $stepText];

                if ($stepName !== '' && $stepName !== $stepText) {
                    $step['name'] = $stepName;
                }

                $instructions[] = $step;
            }

            if (!empty($instructions)) {
                $schema['recipeInstructions'] = $instructions;
            }
        }

        $video = $this->buildVideoSchema($post, $postVideo);
        if (!empty($video)) {
            $schema['video'] = $video;
        }

        $keywords = $this->buildKeywords($post->meta_keywords ?? '');
        if (!empty($keywords)) {
            $schema['keywords'] = $keywords;
        }

        return $this->cleanSchema($schema);
    }

    /**
     * Builds the Event schema.
     */
    private function buildEventSchema(array $data): array
    {
        $post = $data['post'] ?? null;
        if (empty($post)) {
            return [];
        }

        $eventDetails = $post->post_data->details ?? null;
        if (empty($eventDetails)) {
            return [];
        }

        $title = $this->cleanText($post->title ?? '');
        $startDate = $this->formatDateTime($post->event_start_date ?? null);
        $endDate = $this->formatDateTime($post->event_end_date ?? null);
        $venueName = $this->cleanText($eventDetails->venue_name ?? $eventDetails->location ?? '');
        $address = $this->cleanText($eventDetails->map_address ?? '');
        $organizer = $this->cleanText($eventDetails->organizer ?? '');

        if ($title === '' || $startDate === null || $venueName === '' || $address === '') {
            return [];
        }

        $postUrl = $this->normalizeUrl(generatePostUrl($post));
        $imageUrl = $this->normalizeUrl(getPostImageUrl($post, 'big'));

        $location = [
            '@type'   => 'Place',
            'name'    => $venueName,
            'address' => [
                '@type'         => 'PostalAddress',
                'streetAddress' => $address
            ]
        ];

        $lat = $eventDetails->map_latitude ?? null;
        $lng = $eventDetails->map_longitude ?? null;

        if (is_numeric($lat) && is_numeric($lng)) {
            $location['geo'] = [
                '@type'     => 'GeoCoordinates',
                'latitude'  => (float)$lat,
                'longitude' => (float)$lng
            ];
        }

        $schema = [
            '@type'               => 'Event',
            '@id'                 => $postUrl !== '' ? $postUrl . '#event' : null,
            'name'                => $title,
            'description'         => $this->cleanText($post->summary ?? $post->content ?? '', 500),
            'startDate'           => $startDate,
            'endDate'             => $endDate,
            'url'                 => $postUrl,
            'image'               => $imageUrl !== '' ? [$imageUrl] : null,
            'eventStatus'         => 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            'location'            => $location,
            'isAccessibleForFree' => !$this->isPremiumContent($post)
        ];

        if ($organizer !== '') {
            $schema['organizer'] = [
                '@type' => 'Organization',
                'name'  => $organizer
            ];
        }

        return $this->cleanSchema($schema);
    }

    /**
     * Builds VideoObject for local uploads or embedded videos.
     */
    private function buildVideoSchema(object $post, ?object $postVideo = null): array
    {
        $name = $this->cleanText($post->title ?? '');
        $thumbnailUrl = $this->normalizeUrl(getPostImageUrl($post, 'big'));

        $uploadDateSource = !empty($postVideo->created_at)
            ? $postVideo->created_at
            : ($post->created_at ?? null);

        $uploadDate = $this->formatDateTime($uploadDateSource);

        if ($name === '' || $thumbnailUrl === '' || $uploadDate === null) {
            return [];
        }

        $contentUrl = '';
        $embedUrl = '';

        // Local video file
        if (!empty($postVideo->file_path)) {
            $contentUrl = $this->normalizeUrl(
                getStorageFileUrl($postVideo->file_path, $postVideo->storage ?? '')
            );
        }

        // Embedded video
        if ($contentUrl === '' && !empty($post->video_embed_code)) {
            $embedCode = trim((string)$post->video_embed_code);

            // The stored value may already be a direct embed URL
            $embedUrl = $this->normalizeUrl($embedCode);

            // If HTML iframe code is stored, extract its src
            if ($embedUrl === '') {
                $embedUrl = $this->extractEmbedUrl($embedCode);
            }
        }

        if ($contentUrl === '' && $embedUrl === '') {
            return [];
        }

        $postUrl = $this->normalizeUrl(generatePostUrl($post));

        return $this->cleanSchema([
            '@type'        => 'VideoObject',
            '@id'          => $postUrl !== '' ? $postUrl . '#video' : null,
            'name'         => $name,
            'description'  => $this->cleanText($post->summary ?? '', 200),
            'thumbnailUrl' => [$thumbnailUrl],
            'uploadDate'   => $uploadDate,
            'contentUrl'   => $contentUrl,
            'embedUrl'     => $embedUrl
        ]);
    }

    /**
     * Builds the publisher Organization object.
     */
    private function buildPublisherSchema(?object $baseSettings): array
    {
        $name = $this->cleanText($baseSettings->application_name ?? '');
        if ($name === '') {
            return [];
        }

        $schema = [
            '@type' => 'Organization',
            '@id'   => $this->schemaId('organization'),
            'name'  => $name,
            'url'   => base_url()
        ];

        $logoUrl = $this->normalizeUrl(getLogo());

        if ($logoUrl !== '') {
            $schema['logo'] = [
                '@type' => 'ImageObject',
                'url'   => $logoUrl
            ];
        }

        return $schema;
    }

    /**
     * Builds the post author Person object.
     */
    private function buildAuthorSchema(object $post): array
    {
        $name = $this->cleanText($post->author_username ?? '');
        if ($name === '') {
            return [];
        }

        $author = ['@type' => 'Person', 'name' => $name];
        $slug = trim((string)($post->author_slug ?? ''));

        if ($slug !== '') {
            $author['url'] = base_url('profile/' . rawurlencode($slug));
        }

        return $author;
    }

    /**
     * Checks whether premium/exclusive access is active for the post.
     */
    private function isPremiumContent(object $post): bool
    {
        $config = getContextValue('config');
        $premiumSettings = $config->premium_membership_settings ?? null;

        $isPremiumActive = (int)($premiumSettings->subscription_status ?? 0) === 1;
        $isExclusiveActive = (int)($premiumSettings->exclusive_sale_status ?? 0) === 1;

        return (!empty($post->is_premium) && $isPremiumActive)
            || (!empty($post->is_exclusive) && $isExclusiveActive);
    }

    /**
     * Extracts iframe src from stored embed HTML.
     */
    private function extractEmbedUrl(string $embedCode): string
    {
        if ($embedCode === '') {
            return '';
        }

        $embedCode = html_entity_decode($embedCode, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (preg_match('~<iframe\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1~is', $embedCode, $matches)) {
            return $this->normalizeUrl($matches[2] ?? '');
        }

        return '';
    }

    /**
     * Builds a clean keyword list.
     */
    private function buildKeywords(mixed $value): array
    {
        if (!is_scalar($value) || trim((string)$value) === '') {
            return [];
        }

        $keywords = [];

        foreach (explode(',', (string)$value) as $keyword) {
            $keyword = $this->cleanText($keyword);

            if ($keyword !== '') {
                $keywords[] = $keyword;
            }
        }

        return array_values(array_unique($keywords));
    }

    /**
     * Formats article/media dates as ISO 8601.
     */
    private function formatDateTime(mixed $value): ?string
    {
        if (empty($value)) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        if (is_object($value) && !method_exists($value, '__toString')) {
            return null;
        }

        try {
            return (new \DateTimeImmutable((string)$value))->format(DATE_ATOM);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Cleans plain text for JSON-LD without HTML escaping.
     */
    private function cleanText(mixed $value, int $limit = 0): string
    {
        if ($value === null || (!is_scalar($value) && !is_object($value))) {
            return '';
        }

        if (is_object($value) && !method_exists($value, '__toString')) {
            return '';
        }

        $text = html_entity_decode(strip_tags((string)$value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        if ($limit > 0 && mb_strlen($text, 'UTF-8') > $limit) {
            $text = mb_substr($text, 0, $limit, 'UTF-8');
        }

        return $text;
    }

    /**
     * Normalizes an absolute HTTP(S) URL.
     */
    private function normalizeUrl(mixed $value): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $url = trim(html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if ($url === '') {
            return '';
        }

        if (str_starts_with($url, '//')) {
            $url = 'https:' . $url;

        } elseif (str_starts_with($url, '/')) {
            $url = rtrim(base_url(), '/') . $url;
        }

        return preg_match('~^https?://~i', $url) ? $url : '';
    }

    /**
     * Recursively removes null and empty-string values while preserving false and zero.
     */
    private function cleanSchema(array $schema): array
    {
        $isList = array_is_list($schema);
        $clean = [];

        foreach ($schema as $key => $value) {
            if (is_array($value)) {
                $value = $this->cleanSchema($value);

                if ($value === []) {
                    continue;
                }

            } elseif ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }

            $clean[$key] = $value;
        }

        return $isList ? array_values($clean) : $clean;
    }

    /**
     * Returns a stable ID for site-level schema entities.
     */
    private function schemaId(string $fragment): string
    {
        return rtrim(base_url(), '/') . '/#' . ltrim($fragment, '#');
    }
}