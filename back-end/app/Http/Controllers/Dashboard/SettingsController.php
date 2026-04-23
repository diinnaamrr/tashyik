<?php

namespace App\Http\Controllers\Dashboard;

use App\Models\Page;
use App\Models\Settings;
use App\Http\Controllers\Controller;
use App\Http\Requests\PageRequest;
use App\Http\Requests\Settings\BasicInformationRequest;
use App\Http\Requests\Settings\SeoAutomationSettingsRequest;
use App\Http\Requests\Settings\SocialLinksRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    private function getOrCreateSettings(): Settings
    {
        return Settings::firstOrCreate(
            ['id' => 1],
            [
                'name' => ['ar' => 'Tashyik', 'en' => 'Tashyik'],
                'description' => ['ar' => 'Default description', 'en' => 'Default description'],
                'phone_number' => '-',
                'whatsapp_link' => '-',
                'email' => 'no-reply@tashyik.com',
            ]
        );
    }

    public function index(Request $request)
    {
        Gate::authorize('manage settings');

        $settings = $this->getOrCreateSettings();

        $tab = $request->tab;

        $iconUrl = Cache::get('icon');

        $lightModeLogoUrl = Cache::get('light_mode_logo');

        $darkModeLogoUrl = Cache::get('dark_mode_logo');

        return view('dashboard.settings.index', compact('tab', 'settings', 'iconUrl', 'lightModeLogoUrl', 'darkModeLogoUrl'));
    }

    public function update_basic_information(BasicInformationRequest $request)
    {
        Gate::authorize('manage settings');

        $settings = $this->getOrCreateSettings();

        $settings->update($request->validated());

        // Update logo (light mode)
        if ($request->light_mode_logo) {
            $settings->addMediaFromRequest('light_mode_logo')->toMediaCollection('light_mode_logo');
        }

        // Update logo (dark mode)
        if ($request->dark_mode_logo) {
            $settings->addMediaFromRequest('dark_mode_logo')->toMediaCollection('dark_mode_logo');
        }

        // Update icon
        if ($request->icon) {
            $settings->addMediaFromRequest('icon')->toMediaCollection('icon');
        }

        $settings->updateCache();

        return redirect()
            ->route('dashboard.settings.index', ['tab' => 'basic-information'])
            ->with(['status' => __('ui.updated_successfully')]);
    }

    public function update_social_links(SocialLinksRequest $request)
    {
        Gate::authorize('manage settings');

        $settings = $this->getOrCreateSettings();

        $settings->update($request->validated());

        $settings->updateCache();

        return redirect()
            ->route('dashboard.settings.index', ['tab' => 'social-links'])
            ->with(['status' => __('ui.updated_successfully')]);
    }

    public function update_seo_automation(SeoAutomationSettingsRequest $request)
    {
        Gate::authorize('manage settings');

        $settings = $this->getOrCreateSettings();

        $settings->update([
            'ai_blog_automation_enabled' => $request->boolean('ai_blog_automation_enabled'),
            'ai_blog_daily_limit' => $request->integer('ai_blog_daily_limit'),
            'ai_blog_monthly_limit' => $request->integer('ai_blog_monthly_limit'),
            'ai_blog_prompt' => $request->input('ai_blog_prompt'),
        ]);

        $settings->updateCache();

        return redirect()
            ->route('dashboard.settings.index', ['tab' => 'seo-automation'])
            ->with(['status' => __('ui.updated_successfully')]);
    }

    public function edit_default_page($pageName)
    {
        Gate::authorize('manage settings');

        $page = Page::getDefaultPage($pageName);

        return view('dashboard.settings.edit-default-page', compact('page'));
    }

    public function update_default_page(Page $page, PageRequest $request)
    {
        Gate::authorize('manage settings');

        $page->update($request->validated());

        return redirect()->back()->with(['status' => __('ui.updated_successfully')]);
    }
}
