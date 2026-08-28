<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\MailLog;
use App\Models\Reservation;
use App\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ReservationBooker
{
    public function __construct(private AvailabilityService $availability)
    {
    }

    /**
     * 予約を確定する。トランザクション内で空きを再確認し、
     * 同時アクセスによるダブルブッキングを防ぐ。
     *
     * @param array{name: string, kana?: string, phone: string, email?: string, request_note?: string} $input
     */
    public function book(Service $service, CarbonImmutable $startsAt, array $input): Reservation
    {
        return DB::transaction(function () use ($service, $startsAt, $input) {
            if (! $this->availability->isBookable($service, $startsAt)) {
                throw new RuntimeException('選択された枠は予約できません（他のお客様の予約と重なった可能性があります）');
            }

            $customer = $this->findOrCreateCustomer($input);

            $reservation = Reservation::create([
                'code' => Reservation::generateCode(),
                'customer_id' => $customer->id,
                'service_id' => $service->id,
                'date' => $startsAt->toDateString(),
                'starts_at' => $startsAt->format('H:i'),
                'ends_at' => $startsAt->addMinutes($service->duration_minutes)->format('H:i'),
                'status' => 'pending',
                'request_note' => $input['request_note'] ?? '',
            ]);

            $this->logConfirmationMail($reservation);

            return $reservation;
        });
    }

    /** 電話番号（正規化済み）で既存顧客に名寄せし、なければ新規作成する。 */
    private function findOrCreateCustomer(array $input): Customer
    {
        $phone = Customer::normalizePhone($input['phone']);
        $customer = Customer::where('phone', $phone)->first();

        if ($customer) {
            // 最新の連絡先情報で上書き（メモは保持）
            $customer->update([
                'name' => $input['name'],
                'kana' => $input['kana'] ?? $customer->kana,
                'email' => $input['email'] ?? $customer->email,
            ]);

            return $customer;
        }

        return Customer::create([
            'name' => $input['name'],
            'kana' => $input['kana'] ?? '',
            'phone' => $phone,
            'email' => $input['email'] ?? '',
        ]);
    }

    /**
     * 予約確認メールの記録。
     * デモでは実送信せず mail_logs に保存し、管理画面から内容を確認できるようにしている。
     * 実案件では Mailable + キュー送信に置き換える箇所。
     */
    private function logConfirmationMail(Reservation $reservation): void
    {
        $reservation->load(['customer', 'service']);
        $to = $reservation->customer->email ?: '（メールアドレス未登録）';

        MailLog::create([
            'reservation_id' => $reservation->id,
            'to' => $to,
            'subject' => "【BARBER KAKU】ご予約を受け付けました（{$reservation->code}）",
            'body' => implode("\n", [
                "{$reservation->customer->name} 様",
                '',
                'ご予約ありがとうございます。以下の内容で受け付けました。',
                '',
                "予約番号: {$reservation->code}",
                "メニュー: {$reservation->service->name}",
                "日時: {$reservation->date->isoFormat('YYYY年M月D日(ddd)')} {$reservation->starts_at}〜{$reservation->ends_at}",
                "料金: ¥" . number_format($reservation->service->price) . "（税込）",
                '',
                '変更・キャンセルはお電話にてご連絡ください。',
                'BARBER KAKU（架空の店舗です）',
            ]),
        ]);
    }
}
