<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\Service;
use Carbon\CarbonImmutable;

/**
 * 空き枠の計算。
 *
 * 架空店舗の営業条件（1席のみ・スタッフ1名を想定）:
 *   営業時間 10:00〜19:00 / 定休日 月曜 / 予約枠 30分刻み
 *   メニュー所要時間ぶんの連続した空きがある枠のみ予約可能
 */
class AvailabilityService
{
    public const OPEN_HOUR = 10;
    public const CLOSE_HOUR = 19;
    public const SLOT_MINUTES = 30;
    public const CLOSED_WEEKDAY = CarbonImmutable::MONDAY;
    public const BOOKABLE_DAYS = 30; // 何日先まで予約できるか

    /** @return array<string, list<array{time: string, available: bool}>> 日付 => 枠一覧 */
    public function calendar(Service $service, CarbonImmutable $from, int $days = 7): array
    {
        $calendar = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $from->addDays($i);
            $calendar[$date->toDateString()] = $this->slotsForDate($service, $date);
        }

        return $calendar;
    }

    /** @return list<array{time: string, available: bool}> */
    public function slotsForDate(Service $service, CarbonImmutable $date): array
    {
        if ($this->isClosed($date)) {
            return [];
        }

        $booked = $this->bookedIntervals($date);
        $now = CarbonImmutable::now();
        $slots = [];

        $slot = $date->setTime(self::OPEN_HOUR, 0);
        $close = $date->setTime(self::CLOSE_HOUR, 0);

        while ($slot->addMinutes($service->duration_minutes) <= $close) {
            $slots[] = [
                'time' => $slot->format('H:i'),
                'available' => $slot > $now
                    && $this->fits($slot, $service->duration_minutes, $booked),
            ];
            $slot = $slot->addMinutes(self::SLOT_MINUTES);
        }

        return $slots;
    }

    public function isClosed(CarbonImmutable $date): bool
    {
        return $date->dayOfWeek === self::CLOSED_WEEKDAY;
    }

    public function isBookable(Service $service, CarbonImmutable $startsAt): bool
    {
        $date = $startsAt->startOfDay();
        if ($this->isClosed($date) || $startsAt <= CarbonImmutable::now()) {
            return false;
        }
        if ($date > CarbonImmutable::today()->addDays(self::BOOKABLE_DAYS)) {
            return false;
        }
        if ($startsAt->minute % self::SLOT_MINUTES !== 0) {
            return false;
        }
        $open = $date->setTime(self::OPEN_HOUR, 0);
        $close = $date->setTime(self::CLOSE_HOUR, 0);
        if ($startsAt < $open || $startsAt->addMinutes($service->duration_minutes) > $close) {
            return false;
        }

        return $this->fits($startsAt, $service->duration_minutes, $this->bookedIntervals($date));
    }

    /** キャンセル済みの予約の時間が、いまも空いているか（キャンセルを取り消せるか） */
    public function isStillFree(Reservation $reservation): bool
    {
        $start = $reservation->startsAtDateTime();
        $minutes = (int) $start->diffInMinutes($start->setTimeFromTimeString($reservation->ends_at));

        return $this->fits($start, $minutes, $this->bookedIntervals($start->startOfDay()));
    }

    /** @param list<array{0: CarbonImmutable, 1: CarbonImmutable}> $booked */
    private function fits(CarbonImmutable $start, int $minutes, array $booked): bool
    {
        $end = $start->addMinutes($minutes);
        foreach ($booked as [$bookedStart, $bookedEnd]) {
            if ($start < $bookedEnd && $bookedStart < $end) {
                return false;
            }
        }

        return true;
    }

    /** @return list<array{0: CarbonImmutable, 1: CarbonImmutable}> */
    private function bookedIntervals(CarbonImmutable $date): array
    {
        return Reservation::whereDate('date', $date)
            ->whereIn('status', Reservation::BLOCKING_STATUSES)
            ->get(['starts_at', 'ends_at'])
            ->map(fn ($r) => [
                $date->setTimeFromTimeString($r->starts_at),
                $date->setTimeFromTimeString($r->ends_at),
            ])
            ->all();
    }
}
