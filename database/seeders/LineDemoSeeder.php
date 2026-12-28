<?php

namespace Database\Seeders;

use App\Models\LineUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * 管理画面「LINE会話」に見本の会話を入れる（登場する人物はすべて架空）。
 * デプロイのたびに流し、見本の会話だけを作り直す。userId が demo- で始まる行以外には触らない。
 */
class LineDemoSeeder extends Seeder
{
    public const PREFIX = 'demo-';

    public function run(): void
    {
        DB::transaction(function () {
            LineUser::where('line_user_id', 'like', self::PREFIX . '%')->get()->each(function (LineUser $user) {
                $user->messages()->delete();
                $user->delete();
            });

            foreach ($this->conversations() as $key => $conversation) {
                $this->create($key, $conversation);
            }
        });
    }

    private function create(string $key, array $conversation): void
    {
        $start = CarbonImmutable::parse($conversation['start']);
        $count = count($conversation['messages']);

        $user = LineUser::create([
            'line_user_id' => self::PREFIX . $key,
            'display_name' => $conversation['name'],
            'ai_enabled' => ! isset($conversation['handoff']),
            'handoff_reason' => $conversation['handoff'] ?? '',
            'handoff_requested_at' => isset($conversation['handoff']) ? $start->addMinutes($count - 1) : null,
            'followed_at' => $start->subMinutes(5),
            'last_message_at' => $start->addMinutes($count - 1),
        ]);

        foreach ($conversation['messages'] as $i => $row) {
            [$sender, $text, $type] = $row + [2 => 'text'];
            $message = $user->messages()->make([
                'direction' => $sender === 'user' ? 'in' : 'out',
                'sender' => $sender,
                'message_type' => $type,
                'text' => $text,
                // 見本なのでLINEには送っていない。画面でも「未送信（LINE未接続）」と出る
                'delivery' => $sender === 'user' ? null : ($type === 'notice' ? 'push' : 'reply'),
                'status' => $sender === 'user' ? null : 'dry_run',
            ]);
            $message->created_at = $message->updated_at = $start->addMinutes($i);
            $message->save();
        }
    }

    private function conversations(): array
    {
        return [
            // AIだけで完結した会話
            'sample-1' => [
                'name' => '見本 はるき',
                'start' => '-2 days 12:10',
                'messages' => [
                    ['user', 'カットとシェービングの料金を教えてください'],
                    ['ai', '「カット + シェービング」は6,050円、所要時間は60分です。お顔そり付きの定番コースです。'],
                    ['user', '定休日はいつですか？'],
                    ['ai', '定休日は月曜日です。営業時間は10:00〜19:00です。ご予約はWeb予約の画面からお取りいただけます。'],
                ],
            ],
            // スタッフが引き継いで返信した会話
            'sample-2' => [
                'name' => '見本 ゆうた',
                'start' => '-1 day 15:20',
                'handoff' => 'お客様がスタッフとの会話を希望',
                'messages' => [
                    ['user', '頭皮が敏感なのですが、カラーはできますか？'],
                    ['ai', '頭皮の状態によってご案内が変わるため、スタッフからお返事いたします。少々お待ちください。'],
                    ['staff', 'お問い合わせありがとうございます。低刺激の薬剤もございます。当日、頭皮の状態を拝見してからご提案しますね。'],
                    ['user', '安心しました。ありがとうございます！'],
                    ['staff', 'ご来店をお待ちしております。'],
                ],
            ],
            // LINEから予約し、お知らせを受け取った会話
            'sample-4' => [
                'name' => '見本 りく',
                'start' => '-1 day 11:30',
                'messages' => [
                    ['user', '土曜の午前中は空いていますか？'],
                    ['ai', 'はい、土曜の午前は 10:00 と 11:00 からお取りいただけます。ご予約は、下のメニューの「予約する」からどうぞ。'],
                    ['user', '［LINEから予約］土曜 10:00〜10:30 カット', 'booking'],
                    ['system', "ご予約を受け付けました\nお店で確認できしだい、確定のお知らせをお送りします。\n\n日時：土曜 10:00〜10:30\nメニュー：カット\n料金：¥4,400（税込）", 'notice'],
                    ['system', "ご予約が確定しました\n当日お会いできるのを楽しみにしております。\n\n日時：土曜 10:00〜10:30\nメニュー：カット", 'notice'],
                ],
            ],
            // 対応待ち（スタッフの返信がまだ）
            'sample-3' => [
                'name' => '見本 そうた',
                'start' => '-1 day 18:05',
                'handoff' => 'お客様がスタッフとの会話を希望',
                'messages' => [
                    ['user', '来週、子どもと2人で続けて予約したいです'],
                    ['ai', 'お二人続けてのご予約は、スタッフが確認してお返事いたします。少々お待ちください。'],
                    ['user', '土曜の午前だと助かります'],
                ],
            ],
        ];
    }
}
