<?php

namespace App\Http\Controllers;

use App\Exceptions\UserFacingException;
use App\Models\Reservation;
use App\Models\ReservationNotice;
use App\Models\Service;
use App\Services\AvailabilityService;
use App\Services\Line\LineSession;
use App\Services\Line\ReservationNotifier;
use App\Services\ReservationBooker;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class BookingController extends Controller
{
    public function __construct(
        private AvailabilityService $availability,
        private ReservationBooker $booker,
        private LineSession $line,
    ) {
    }

    /** メニュー選択 */
    public function index()
    {
        return view('booking.index', [
            'services' => Service::active()->get(),
            'lineUser' => $this->line->user(),
        ]);
    }

    /** 空き枠カレンダー（1週間分・weekパラメータで送り） */
    public function slots(Request $request, Service $service)
    {
        abort_unless($service->is_active, 404);

        $week = min(max((int) $request->query('week', 0), 0), 3);
        $from = CarbonImmutable::today()->addDays($week * 7);

        return view('booking.slots', [
            'service' => $service,
            'week' => $week,
            'calendar' => $this->availability->calendar($service, $from),
        ]);
    }

    /** 顧客情報の入力フォーム */
    public function form(Request $request, Service $service)
    {
        $startsAt = $this->parseSlot($request->query('date', ''), $request->query('time', ''));
        if (! $startsAt || ! $this->availability->isBookable($service, $startsAt)) {
            return redirect()->route('booking.slots', $service)
                ->with('error', '選択された枠は予約できません。別の枠をお選びください。');
        }

        $lineUser = $this->line->user();

        return view('booking.form', [
            'service' => $service,
            'date' => $startsAt->toDateString(),
            'time' => $startsAt->format('H:i'),
            'lineUser' => $lineUser,
            // LINEから開いた人は、前回の入力内容か、LINEの表示名を最初から入れておく
            'defaults' => $lineUser?->booking_profile ?? ['name' => mb_substr($lineUser?->display_name ?? '', 0, 50)],
        ]);
    }

    /** 予約の確定 */
    public function store(Request $request, Service $service)
    {
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'name' => ['required', 'string', 'max:50'],
            'kana' => ['nullable', 'string', 'max:50'],
            'phone' => ['required', 'string', 'max:20', 'regex:/^[0-9０-９\-ー()（）+ ]+$/u'],
            'email' => ['nullable', 'email', 'max:100'],
            'request_note' => ['nullable', 'string', 'max:500'],
        ], [], [
            'name' => 'お名前', 'kana' => 'フリガナ', 'phone' => '電話番号',
            'email' => 'メールアドレス', 'request_note' => 'ご要望',
        ]);

        $startsAt = $this->parseSlot($validated['date'], $validated['time']);

        try {
            $reservation = $this->booker->book($service, $startsAt, $validated, $this->line->user());
        } catch (UserFacingException $e) {
            return redirect()->route('booking.slots', $service)->with('error', $e->getMessage());
        }

        return redirect()->route('booking.complete', $reservation->code);
    }

    /** 予約完了画面 */
    public function complete(string $code, ReservationNotifier $notifier)
    {
        $reservation = Reservation::where('code', $code)
            ->with(['customer', 'service'])
            ->firstOrFail();

        // LINEの案内は、LINEから予約した本人にだけ出す
        $lineUser = $this->line->user();
        $lineUser = $lineUser && $lineUser->id === $reservation->line_user_id ? $lineUser : null;
        $notice = $lineUser ? $reservation->notices()->firstWhere('type', ReservationNotice::RECEIVED) : null;

        return view('booking.complete', [
            'reservation' => $reservation,
            'lineUser' => $lineUser,
            'lineNotice' => $notice && $notifier->willReach($notice),
        ]);
    }

    private function parseSlot(string $date, string $time): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::createFromFormat('Y-m-d H:i', "{$date} {$time}");
        } catch (\Exception) {
            return null;
        }
    }
}
