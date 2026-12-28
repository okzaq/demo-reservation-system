<?php

namespace App\Services\Line;

use App\Models\Reservation;
use App\Models\ReservationNotice;

/** 予約のお知らせの文面。LINE には Flex Message で送り、会話ログには同じ内容の文章を残す */
class ReservationMessage
{
    public const DEMO_NOTE = '架空の店舗のデモです。実際のご来店・施術はありません。';

    private const TEXTS = [
        ReservationNotice::RECEIVED => ['ご予約を受け付けました', 'お店で確認できしだい、確定のお知らせをお送りします。'],
        ReservationNotice::CONFIRMED => ['ご予約が確定しました', '当日お会いできるのを楽しみにしております。'],
        ReservationNotice::CANCELLED => ['ご予約をキャンセルしました', 'お店の都合により、下のご予約をキャンセルいたしました。申し訳ございません。'],
        ReservationNotice::RESTORED => ['ご予約を元に戻しました', 'キャンセルを取り消し、下のご予約をお取りしています。'],
        ReservationNotice::REMINDER => ['明日のご予約のお知らせ', '明日のご来店をお待ちしております。ご都合が悪くなった場合は、本日中にキャンセルのお手続きをお願いします。'],
    ];

    public function __construct(private string $type, private Reservation $reservation)
    {
    }

    public function toText(): string
    {
        [$title, $lead] = self::TEXTS[$this->type];
        $rows = collect(self::rows($this->reservation))->map(fn ($value, $label) => "{$label}：{$value}")->implode("\n");

        return "{$title}\n{$lead}\n\n{$rows}\n\n" . self::DEMO_NOTE;
    }

    public function toFlex(): array
    {
        [$title, $lead] = self::TEXTS[$this->type];
        $button = $this->type === ReservationNotice::CANCELLED
            ? ['別の日時で予約する', 'booking']
            : ['予約の確認・キャンセル', 'reservations'];

        return self::flex("{$title}（{$this->reservation->dateTimeLabel()}）", $title, $lead, [$this->reservation], $button);
    }

    /**
     * 見出し・説明・予約の一覧・ボタンの Flex Message。
     *
     * @param list<Reservation> $reservations
     * @param array{0: string, 1: string} $button [ボタンの文字, LIFF の行き先]
     */
    public static function flex(string $altText, string $title, string $lead, array $reservations, array $button): array
    {
        $contents = [
            ['type' => 'text', 'text' => $title, 'weight' => 'bold', 'size' => 'lg', 'wrap' => true],
            ['type' => 'text', 'text' => $lead, 'size' => 'sm', 'color' => '#555555', 'wrap' => true],
        ];
        foreach ($reservations as $reservation) {
            $contents[] = ['type' => 'separator', 'margin' => 'lg'];
            $contents[] = [
                'type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'margin' => 'lg',
                'contents' => collect(self::rows($reservation))->map(fn ($value, $label) => [
                    'type' => 'box', 'layout' => 'baseline', 'spacing' => 'sm',
                    'contents' => [
                        ['type' => 'text', 'text' => $label, 'size' => 'sm', 'color' => '#6b7280', 'flex' => 2],
                        ['type' => 'text', 'text' => $value, 'size' => 'sm', 'flex' => 5, 'wrap' => true],
                    ],
                ])->values()->all(),
            ];
        }
        $contents[] = ['type' => 'text', 'text' => self::DEMO_NOTE, 'size' => 'xxs', 'color' => '#6b7280', 'wrap' => true, 'margin' => 'lg'];

        $bubble = [
            'type' => 'bubble',
            'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'contents' => $contents],
        ];
        if (Liff::enabled()) {
            $bubble['footer'] = ['type' => 'box', 'layout' => 'vertical', 'contents' => [[
                'type' => 'button', 'style' => 'primary', 'color' => '#0f766e', 'height' => 'sm',
                'action' => ['type' => 'uri', 'label' => $button[0], 'uri' => Liff::url($button[1])],
            ]]];
        }

        return ['type' => 'flex', 'altText' => $altText, 'contents' => $bubble];
    }

    /** @return array<string, string> */
    public static function rows(Reservation $reservation): array
    {
        return [
            '日時' => $reservation->dateTimeLabel(),
            'メニュー' => $reservation->service->name,
            '料金' => '¥' . number_format($reservation->service->price) . '（税込）',
            '予約番号' => $reservation->code,
            '状態' => $reservation->statusLabel(),
        ];
    }
}
