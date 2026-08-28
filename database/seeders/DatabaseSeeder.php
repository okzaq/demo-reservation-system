<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\Reservation;
use App\Models\Service;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * デモ用シーダー。登場する人物・店舗はすべて架空。
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 管理者（デモ用の公開アカウント）
        User::updateOrCreate(
            ['email' => 'admin@example.com'],
            ['name' => '店長（デモ）', 'password' => Hash::make('demo-password')],
        );

        $services = collect([
            ['name' => 'カット', 'duration_minutes' => 30, 'price' => 4400,
             'description' => 'シャンプー・スタイリング込み', 'sort_order' => 1],
            ['name' => 'カット + シェービング', 'duration_minutes' => 60, 'price' => 6050,
             'description' => 'お顔そり付きの定番コース', 'sort_order' => 2],
            ['name' => 'カット + カラー', 'duration_minutes' => 90, 'price' => 9350,
             'description' => '白髪染め・おしゃれ染め対応', 'sort_order' => 3],
            ['name' => 'ヘッドスパ', 'duration_minutes' => 30, 'price' => 3300,
             'description' => '炭酸スパで頭皮ケア', 'sort_order' => 4],
        ])->map(fn ($attrs) => Service::updateOrCreate(['name' => $attrs['name']], $attrs))->values();

        $customers = collect([
            ['name' => '山田 太郎', 'kana' => 'ヤマダ タロウ', 'phone' => '09011112222',
             'email' => 'taro@example.com', 'note' => 'サイド短め・ツーブロック希望が定番。'],
            ['name' => '佐藤 健', 'kana' => 'サトウ ケン', 'phone' => '09033334444',
             'email' => 'ken@example.com', 'note' => '頭皮が敏感。シャンプーは低刺激のものを使用。'],
            ['name' => '鈴木 大地', 'kana' => 'スズキ ダイチ', 'phone' => '09055556666',
             'email' => '', 'note' => ''],
            ['name' => '高橋 誠', 'kana' => 'タカハシ マコト', 'phone' => '09077778888',
             'email' => 'makoto@example.com', 'note' => '毎回シェービング付き。次回カラー相談したいとのこと。'],
        ])->map(fn ($attrs) => Customer::updateOrCreate(['phone' => $attrs['phone']], $attrs))->values();

        // 過去の来店履歴と今後の予約（相対日付で生成）
        $today = CarbonImmutable::today();
        $plans = [
            [$customers[0], $services[0], $today->subDays(28), '10:00', 'done'],
            [$customers[0], $services[0], $today->subDays(7), '10:00', 'done'],
            [$customers[1], $services[1], $today->subDays(14), '14:00', 'done'],
            [$customers[2], $services[3], $today->subDays(3), '17:00', 'done'],
            [$customers[3], $services[1], $today->subDays(21), '11:00', 'done'],
            [$customers[3], $services[1], $today->subDays(1), '11:00', 'cancelled'],
            [$customers[0], $services[0], $today->addDays(1), '10:30', 'confirmed'],
            [$customers[1], $services[2], $today->addDays(2), '14:00', 'pending'],
            [$customers[3], $services[1], $today->addDays(4), '16:00', 'pending'],
        ];

        foreach ($plans as [$customer, $service, $date, $time, $status]) {
            // 定休日（月曜）に当たった場合は翌日にずらす
            if ($date->isMonday()) {
                $date = $date->addDay();
            }
            $starts = CarbonImmutable::parse("{$date->toDateString()} {$time}");
            Reservation::updateOrCreate(
                ['customer_id' => $customer->id, 'date' => $date->toDateString(), 'starts_at' => $time],
                [
                    'code' => Reservation::generateCode(),
                    'service_id' => $service->id,
                    'ends_at' => $starts->addMinutes($service->duration_minutes)->format('H:i'),
                    'status' => $status,
                    'request_note' => '',
                ],
            );
        }
    }
}
