<?php

namespace App\Providers;

use App\Models\LineUser;
use App\Services\Line\Ai\ClaudeShopAssistant;
use App\Services\Line\Ai\MockShopAssistant;
use App\Services\Line\Ai\ShopAssistant;
use App\Services\Line\LineSession;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // LINE の AI 応答: APIキーがあれば Claude、なければキーワードによる簡易応答（費用なしで流れを試せる）
        $this->app->bind(ShopAssistant::class, fn ($app) => filled(config('line.ai.api_key'))
            ? $app->make(ClaudeShopAssistant::class)
            : $app->make(MockShopAssistant::class));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Date::use(CarbonImmutable::class);
        CarbonImmutable::setLocale('ja');
        Paginator::defaultView('vendor.pagination.default');

        // LINEの中で開いているときは、予約画面の見出しをお客様向けのものだけにする
        View::composer('layouts.app', fn ($view) => $view->with('lineSessionUser', app(LineSession::class)->user()));

        // 管理画面のナビに「LINE会話」の対応待ち件数を出す
        View::composer('layouts.admin', fn ($view) => $view->with(
            'lineWaitingCount', LineUser::query()->waitingForStaff()->count(),
        ));
    }
}
