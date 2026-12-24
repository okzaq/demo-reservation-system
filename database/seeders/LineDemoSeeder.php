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

        foreach ($conversation['messages'] as $i => [$sender, $text]) {
            $message = $user->messages()->make([
                'direction' => $sender === 'user' ? 'in' : 'out',
                'sender' => $sender,
                'message_type' => 'text',
                'text' => $text,
                // 見本なのでLINEには送っていない。画面でも「未送信（LINE未接続）」と出る
                'delivery' => $sender === 'user' ? null : 'reply',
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
