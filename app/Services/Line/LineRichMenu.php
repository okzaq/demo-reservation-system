<?php

namespace App\Services\Line;

/**
 * リッチメニューの定義（2500×1686・2列×2段）。
 * 画像は resources/line/richmenu.png（ボタンの配置はこの定義と一致させる）。
 * 登録は `php artisan line:richmenu`。
 */
class LineRichMenu
{
    public const IMAGE_PATH = 'resources/line/richmenu.png';

    /** postback の action => 会話ログに表示する名前 */
    public const LABELS = [
        'menu' => 'メニュー・料金',
        'my_reservation' => '予約の確認・キャンセル',
        'ask_ai' => 'AIに質問',
    ];

    public static function definition(string $bookingUrl): array
    {
        $w = 1250;
        $h = 843;

        return [
            'size' => ['width' => 2500, 'height' => 1686],
            'selected' => true, // 最初から開いた状態で表示する
            'name' => 'BARBER KAKU デモ v2',
            'chatBarText' => 'メニュー',
            'areas' => [
                [
                    'bounds' => ['x' => 0, 'y' => 0, 'width' => $w, 'height' => $h],
                    // LIFF を設定していれば、LINEの中で予約画面が開く
                    'action' => ['type' => 'uri', 'label' => '予約する', 'uri' => $bookingUrl],
                ],
                [
                    'bounds' => ['x' => $w, 'y' => 0, 'width' => $w, 'height' => $h],
                    'action' => ['type' => 'postback', 'label' => '予約の確認', 'data' => 'action=my_reservation', 'displayText' => '予約の確認・キャンセル'],
                ],
                [
                    'bounds' => ['x' => 0, 'y' => $h, 'width' => $w, 'height' => $h],
                    'action' => ['type' => 'postback', 'label' => 'メニュー・料金', 'data' => 'action=menu', 'displayText' => 'メニュー・料金'],
                ],
                [
                    'bounds' => ['x' => $w, 'y' => $h, 'width' => $w, 'height' => $h],
                    'action' => ['type' => 'postback', 'label' => 'AIに質問', 'data' => 'action=ask_ai', 'displayText' => 'AIに質問'],
                ],
            ],
        ];
    }
}
