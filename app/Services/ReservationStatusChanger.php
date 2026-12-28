<?php

namespace App\Services;

use App\Exceptions\UserFacingException;
use App\Models\Reservation;
use App\Models\ReservationNotice;
use App\Services\Line\ReservationNotifier;

/** 予約のステータスを変える処理（お客様のLINEからのキャンセルと、管理画面での変更） */
class ReservationStatusChanger
{
    public function __construct(
        private AvailabilityService $availability,
        private ReservationNotifier $notifier,
    ) {
    }

    /** @throws UserFacingException キャンセルできないとき（当日・来店済み・キャンセル済み） */
    public function cancelByCustomer(Reservation $reservation): void
    {
        ReservationLock::run(function () use ($reservation) {
            $reservation->refresh();
            if ($reservation->status === 'cancelled') {
                throw new UserFacingException('この予約はすでにキャンセルされています');
            }
            if (! $reservation->isCancellableOnline()) {
                throw new UserFacingException('LINEからキャンセルできるのは前日までです。当日のキャンセルはお電話でご連絡ください');
            }
            $reservation->update(['status' => 'cancelled', 'cancelled_via' => 'line']);
        });
    }

    /**
     * 管理画面からの変更。これからの予約の「確定」「キャンセル」「キャンセルの取り消し」は、LINEで予約した人にお知らせする。
     *
     * @return ReservationNotice|null 送ることにしたお知らせ
     *
     * @throws UserFacingException キャンセルを取り消そうとした枠が、もう埋まっているとき
     */
    public function changeByStaff(Reservation $reservation, string $status): ?ReservationNotice
    {
        $from = ReservationLock::run(function () use ($reservation, $status) {
            $reservation->refresh();
            if ($reservation->status === $status) {
                return null;
            }
            $from = $reservation->status;
            if ($from === 'cancelled' && ! $this->availability->isStillFree($reservation)) {
                throw new UserFacingException('この時間には別の予約が入っているため、キャンセルを取り消せません');
            }
            $reservation->update([
                'status' => $status,
                'cancelled_via' => $status === 'cancelled' ? 'shop' : null,
            ]);

            return $from;
        });

        $type = match (true) {
            $from === null => null, // 変わっていない
            $status === 'confirmed' => ReservationNotice::CONFIRMED,
            $status === 'cancelled' => ReservationNotice::CANCELLED,
            $status === 'pending' && $from === 'cancelled' => ReservationNotice::RESTORED,
            default => null,
        };

        return $type && $reservation->startsAtDateTime()->isFuture()
            ? $this->notifier->notify($reservation, $type)
            : null;
    }
}
