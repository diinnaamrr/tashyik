<?php

namespace App\Jobs;

use App\Models\Article;
use App\Models\Service;
use App\Models\Settings;
use App\Services\Seo\GeminiBlogGenerator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

class GenerateSeoArticleForServiceJob implements ShouldQueue
{
    use Queueable;
    //comment

    public int $tries = 5;

    public function __construct(public int $serviceId, public bool $force = false)
    {
    }

    /**
     * @return array<int, int> Seconds to wait before each retry (after the first failure).
     */
    public function backoff(): array
    {
        return [30, 90, 180, 300];
    }

    public function handle(GeminiBlogGenerator $generator): void
    {
        $settings = Settings::first();

        if (!$settings) {
            return;
        }

        if (!$this->force && !$settings->ai_blog_automation_enabled) {
            return;
        }

        if ($this->limitReached($settings)) {
            return;
        }

        $service = Service::with('category')->find($this->serviceId);

        if (!$service) {
            return;
        }

        $generated = $generator->generate($service, (string) $settings->ai_blog_prompt);

        $article = Article::create([
            'title' => [
                'ar' => $generated['title_ar'] ?? '',
                'en' => $generated['title_en'] ?? '',
            ],
            'slug' => Str::slug($generated['slug'] ?? '') ?: Article::generateUniqueSlug($generated['title_ar'] ?? 'article'),
            'excerpt' => [
                'ar' => $generated['excerpt_ar'] ?? '',
                'en' => $generated['excerpt_en'] ?? '',
            ],
            'body' => [
                'ar' => $generated['body_ar'] ?? '',
                'en' => $generated['body_en'] ?? '',
            ],
            'meta_title' => [
                'ar' => $generated['meta_title_ar'] ?? '',
                'en' => $generated['meta_title_en'] ?? '',
            ],
            'meta_description' => [
                'ar' => $generated['meta_description_ar'] ?? '',
                'en' => $generated['meta_description_en'] ?? '',
            ],
            'meta_keywords' => [
                'ar' => $generated['keywords_ar'] ?? [],
                'en' => $generated['keywords_en'] ?? [],
            ],
            'service_id' => $service->id,
            'category_id' => $service->category_id,
            'generated_by_ai' => true,
            'status' => Article::ACTIVE_STATUS,
            'published_at' => now(),
        ]);

        $imagePrompt = (string) ($generated['image_prompt'] ?? '');
        if ($imagePrompt !== '') {
            $tmp = $generator->createImageFromPrompt($imagePrompt);
            if ($tmp) {
                $article->addMedia($tmp)->toMediaCollection('featured_image');
                @unlink($tmp);
            }
        }
    }

    private function limitReached(Settings $settings): bool
    {
        $todayCount = Article::where('generated_by_ai', true)
            ->whereDate('created_at', now()->toDateString())
            ->count();

        if ($todayCount >= (int) $settings->ai_blog_daily_limit) {
            return true;
        }

        $monthCount = Article::where('generated_by_ai', true)
            ->whereYear('created_at', now()->year)
            ->whereMonth('created_at', now()->month)
            ->count();

        return $monthCount >= (int) $settings->ai_blog_monthly_limit;
    }
}
