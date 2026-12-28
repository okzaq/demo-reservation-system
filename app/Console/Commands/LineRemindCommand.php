<?php

namespace App\Console\Commands;

use App\Models\Reservation;
use App\Models\ReservationNotice;
use App\Services\Line\ReservationNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * 明日の予約の前日のお知らせを送る（routes/console.php から、毎日夕方に数回実行する）。
 * 何度実行しても、1つの予約に送るのは1回だけ。
 */
class LineRemindCommand extends Command
{
    protected $signature = 'line:remind {--dry-run : 送らずに、対象の予約だけを表示する}';

    protected $description = '明日の予約を、LINEで予約した人に知らせる';

    public function handle(ReservationNotifier $notifier): int
    {
        $reservations = Reservation::query()
            ->whereNotNull('line_user_id')
            ->whereIn('status', Reservation::ACTIVE_STATUSES)
            ->whereDate('date', CarbonImmutable::tomorrow()->toDateString())
            // 今日、受付のお知らせが届いたばかりの予約には、重ねて送らない
            ->whereDoesntHave('notices', fn ($q) => $q
                ->where('type', ReservationNotice::RECEIVED)
                ->whereIn('status', ['sent', 'dry_run'])
                ->where('updated_at', '>=', CarbonImmutable::today()))
            ->orderBy('starts_at')
            ->get();

        $count = 0;
        foreach ($reservations as $reservation) {
            if ($this->option('dry-run')) {
                $this->line("{$reservation->code} {$reservation->dateTimeLabel()}");
                $count++;
            } elseif ($notifier->notify($reservation, ReservationNotice::REMINDER)) {
                $count++;
            }
        }
        $this->info($this->option('dry-run') ? "対象: {$count}件" : "前日のお知らせ: {$count}件");

        return self::SUCCESS;
    }
}
