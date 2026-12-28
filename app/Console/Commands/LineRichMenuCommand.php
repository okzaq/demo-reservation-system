<?php

namespace App\Console\Commands;

use App\Services\Line\Ai\ShopTools;
use App\Services\Line\LineMessagingClient;
use App\Services\Line\LineRichMenu;
use Illuminate\Console\Command;
use Throwable;

/**
 * リッチメニューを LINE に登録し、全員の既定メニューにする。
 * 検証 → 作成 → 画像のアップロード → 既定に設定 → 古いメニューの削除 の順に行う。
 *
 *   php artisan line:richmenu --dry-run   # 送る内容を表示するだけ
 *   php artisan line:richmenu             # 登録する（LINE_CHANNEL_ACCESS_TOKEN が必要）
 */
class LineRichMenuCommand extends Command
{
    protected $signature = 'line:richmenu
        {--image= : メニュー画像（2500×1686 の PNG/JPEG・1MB以下）。省略時は resources/line/richmenu.png}
        {--dry-run : LINE には送らず、内容を表示する}
        {--keep-old : 以前に登録したリッチメニューを削除しない}';

    protected $description = 'リッチメニュー（予約する／予約の確認・キャンセル／メニュー・料金／AIに質問）を LINE に登録する';

    public function handle(LineMessagingClient $line, ShopTools $tools): int
    {
        $definition = LineRichMenu::definition($tools->bookingUrl());
        $image = $this->option('image') ?: base_path(LineRichMenu::IMAGE_PATH);

        if (! is_file($image)) {
            $this->error("画像が見つかりません: {$image}");

            return self::FAILURE;
        }
        if (filesize($image) > 1024 * 1024) {
            $this->error('画像は1MB以下にしてください');

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->line(json_encode($definition, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->info("画像: {$image}（" . number_format(filesize($image)) . ' bytes）');

            return self::SUCCESS;
        }

        if (! $line->isConfigured()) {
            $this->error('LINE_CHANNEL_ACCESS_TOKEN が設定されていません（.env に設定してください）');

            return self::FAILURE;
        }

        try {
            $old = $this->option('keep-old') ? [] : $line->listRichMenus();

            $line->validateRichMenu($definition);
            $id = $line->createRichMenu($definition);
            $this->info("作成しました: {$id}");

            $line->uploadRichMenuImage($id, $image);
            $line->setDefaultRichMenu($id);
            $this->info('画像をアップロードし、既定のリッチメニューに設定しました');

            foreach ($old as $menu) {
                $line->deleteRichMenu($menu['richMenuId']);
                $this->line("古いメニューを削除しました: {$menu['richMenuId']}（{$menu['name']}）");
            }
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
