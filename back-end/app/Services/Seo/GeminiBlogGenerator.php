<?php

namespace App\Services\Seo;

use App\Models\Article;
use App\Models\Service;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class GeminiBlogGenerator
{
    //comment
    public function generate(Service $service, string $extraPrompt = ''): array
    {
        $relatedArticles = Article::published()
            ->whereNotNull('published_at')
            ->latest('published_at')
            ->limit(3)
            ->get(['title', 'slug']);

        $internalLinks = $relatedArticles
            ->map(function (Article $article) {
                return [
                    'title_ar' => $article->getTranslation('title', 'ar', false),
                    'title_en' => $article->getTranslation('title', 'en', false),
                    'slug' => $article->slug,
                ];
            })
            ->values()
            ->all();

        $prompt = $this->buildPrompt($service, $internalLinks, $extraPrompt);

        $configuredBase = rtrim((string) config('services.gemini.base_url'), '/');
        $apiKey = (string) config('services.gemini.api_key');
        $preferredModel = $this->normalizeModelId((string) config('services.gemini.text_model'));
        $fallbackModels = array_map(
            fn (string $m) => $this->normalizeModelId($m),
            (array) config('services.gemini.text_models', [])
        );

        $models = array_values(array_unique(array_filter([$preferredModel, ...$fallbackModels])));

        $baseCandidates = [$configuredBase];
        $v1FromBeta = preg_replace('#/v1beta$#', '/v1', $configuredBase);
        if ($v1FromBeta !== $configuredBase && $v1FromBeta !== '') {
            $baseCandidates[] = $v1FromBeta;
        }
        $baseCandidates[] = 'https://generativelanguage.googleapis.com/v1beta';
        $baseCandidates[] = 'https://generativelanguage.googleapis.com/v1';
        $baseUrls = array_values(array_unique(array_filter($baseCandidates)));

        $response = null;
        $lastException = null;
        $tried = [];

        foreach ($baseUrls as $baseUrl) {
            foreach ($models as $model) {
                $tried[] = "{$baseUrl}/models/{$model}";
                $response = $this->requestGenerateContent(
                    "{$baseUrl}/models/{$model}:generateContent?key={$apiKey}",
                    $prompt,
                    $lastException
                );

                if (is_array($response)) {
                    break 2;
                }
            }
        }

        if (!is_array($response)) {
            throw new \RuntimeException(
                'Gemini text models not available. Tried: ' . implode(' | ', $tried),
                previous: $lastException
            );
        }

        $text = $this->extractCandidateText($response);
        $payload = $this->decodeBlogJsonPayload($text);

        if (!is_array($payload)) {
            throw new \RuntimeException(
                'Gemini response is not a valid JSON payload. Snippet: ' . Str::limit(preg_replace('/\s+/', ' ', $text) ?? '', 400)
            );
        }

        return $payload;
    }

    public function createImageFromPrompt(string $imagePrompt): ?string
    {
        $url = 'https://image.pollinations.ai/prompt/' . rawurlencode($imagePrompt);
        $tmp = storage_path('app/tmp/' . Str::uuid() . '.png');

        if (!is_dir(dirname($tmp))) {
            mkdir(dirname($tmp), 0755, true);
        }

        $imageData = Http::timeout(45)->get($url)->body();

        if (!$imageData) {
            return null;
        }

        file_put_contents($tmp, $imageData);

        return $tmp;
    }

    private function buildPrompt(Service $service, array $internalLinks, string $extraPrompt): string
    {
        $category = $service->category;
        $serviceNameAr = $service->getTranslation('name', 'ar', false) ?: 'الخدمة';
        $serviceNameEn = $service->getTranslation('name', 'en', false) ?: 'service';

        return "You are an SEO Arabic/English blog generator.\n"
            . "Return only valid JSON without markdown fences.\n"
            . "JSON keys exactly:\n"
            . "title_ar,title_en,excerpt_ar,excerpt_en,body_ar,body_en,meta_title_ar,meta_title_en,meta_description_ar,meta_description_en,keywords_ar,keywords_en,slug,image_prompt\n"
            . "keywords_ar and keywords_en must be arrays of strings.\n"
            . "meta_description_ar and meta_description_en must be at least 500 characters each.\n"
            . "body_ar and body_en must be clean semantic HTML (no markdown) using only: h2,h3,p,strong,ul,ol,li,a.\n"
            . "For body_ar, keep RTL-friendly sectioning and bold key phrases with <strong>.\n"
            . "Use this article structure for body_ar exactly in spirit and order:\n"
            . "1) Opening H2 question style title about {$serviceNameAr} and why it is necessary.\n"
            . "2) Introductory paragraph(s) explaining importance and risks of neglect.\n"
            . "3) H2 for warning signs + unordered list of signs.\n"
            . "4) H2 for inspection/maintenance steps + ordered list with short explanation under each item.\n"
            . "5) H2 for benefits + unordered list.\n"
            . "6) H2 for frequency + unordered list.\n"
            . "7) H2 for when to call a technician + unordered list.\n"
            . "8) H2 for choosing a professional service + closing persuasive paragraph.\n"
            . "Do not output plain text blocks for body_ar/body_en; output proper HTML sections.\n"
            . "When listing major benefits or warnings, highlight lead phrase in <strong>.\n"
            . "Include internal links naturally in body content.\n"
            . "image_prompt must describe a marketing hero image in Arabic context with:\n"
            . "- One clear professional technician person interacting with an air-conditioner.\n"
            . "- Arabic headline text visible in the image and a short Arabic subheadline.\n"
            . "- Expressive, premium, realistic-advertising look.\n"
            . "- Dominant brand palette based on #724193 with matching violet/purple gradients and glow.\n"
            . "- Clean composition suitable as blog featured image, no clutter, readable text.\n"
            . "Service data:\n"
            . json_encode([
                'service_name_ar' => $serviceNameAr,
                'service_name_en' => $serviceNameEn,
                'service_description_ar' => $service->getTranslation('description', 'ar', false),
                'service_description_en' => $service->getTranslation('description', 'en', false),
                'service_slug' => $service->slug,
                'category_name_ar' => $category?->getTranslation('name', 'ar', false),
                'category_name_en' => $category?->getTranslation('name', 'en', false),
                'category_slug' => $category?->slug,
                'internal_links' => $internalLinks,
                'client_extra_prompt' => $extraPrompt,
            ], JSON_UNESCAPED_UNICODE);
    }

    private function normalizeModelId(string $model): string
    {
        $model = trim($model);

        if ($model === '') {
            return '';
        }

        $model = preg_replace('#^models/#', '', $model) ?? $model;

        return $model;
    }

    /**
     * @return array<string, mixed>
     */
    private function generationConfig(): array
    {
        $config = [
            'maxOutputTokens' => max(1024, (int) config('services.gemini.max_output_tokens', 16384)),
            'temperature' => 0.7,
            'responseMimeType' => 'application/json',
        ];

        $thinking = config('services.gemini.thinking_budget');

        if ($thinking !== null && $thinking !== '') {
            $config['thinkingConfig'] = [
                'thinkingBudget' => (int) $thinking,
            ];
        }

        return $config;
    }

    /**
     * @param  ?\Throwable  $lastException  updated when a non-success response occurs
     * @return array<string, mixed>|null Decoded JSON body on success, or null to try next model/base.
     */
    private function requestGenerateContent(string $url, string $prompt, ?\Throwable &$lastException): ?array
    {
        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $httpResponse = Http::acceptJson()
                    ->timeout(90)
                    ->post($url, [
                        'contents' => [
                            [
                                'parts' => [
                                    ['text' => $prompt],
                                ],
                            ],
                        ],
                        'generationConfig' => $this->generationConfig(),
                    ]);

                if ($httpResponse->successful()) {
                    return $httpResponse->json();
                }

                $status = $httpResponse->status();
                $lastException = $httpResponse->toException();

                if ($status === 404) {
                    return null;
                }

                if (in_array($status, [503, 429, 408], true) && $attempt < $maxAttempts) {
                    usleep(random_int(1_500_000, 4_000_000));

                    continue;
                }

                if (in_array($status, [503, 429, 408], true)) {
                    return null;
                }

                throw $lastException;
            } catch (RequestException $exception) {
                $lastException = $exception;
                $status = $exception->response?->status();

                if ($status === 404) {
                    return null;
                }

                if (in_array($status, [503, 429, 408], true) && $attempt < $maxAttempts) {
                    usleep(random_int(1_500_000, 4_000_000));

                    continue;
                }

                if (in_array($status, [503, 429, 408], true)) {
                    return null;
                }

                throw $exception;
            }
        }

        return null;
    }

    /**
     * Concatenate all text parts from the first candidate (some models split output across parts).
     */
    private function extractCandidateText(array $apiResponse): string
    {
        $parts = data_get($apiResponse, 'candidates.0.content.parts', []);

        if (!is_array($parts)) {
            return '';
        }

        $chunks = [];

        foreach ($parts as $part) {
            if (!is_array($part)) {
                continue;
            }

            if (isset($part['text']) && is_string($part['text'])) {
                $chunks[] = $part['text'];
            }
        }

        return trim(implode("\n", $chunks));
    }

    /**
     * Parse model output into an array (handles markdown fences and leading/trailing prose).
     *
     * @return array<string, mixed>|null
     */
    private function decodeBlogJsonPayload(string $raw): ?array
    {
        $raw = trim($raw);

        if ($raw === '') {
            return null;
        }

        $raw = preg_replace('/^```(?:json)?\s*/i', '', $raw) ?? $raw;
        $raw = preg_replace('/\s*```\s*$/', '', $raw) ?? $raw;
        $raw = trim($raw);

        $decoded = json_decode($raw, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        $start = strpos($raw, '{');
        $end = strrpos($raw, '}');

        if ($start !== false && $end !== false && $end > $start) {
            $slice = substr($raw, $start, $end - $start + 1);
            $decoded = json_decode($slice, true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }
}
