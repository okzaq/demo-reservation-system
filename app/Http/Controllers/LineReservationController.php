<?php

namespace App\Http\Controllers;

use App\Exceptions\UserFacingException;
use App\Models\LineUser;
use App\Models\Reservation;
use App\Services\Line\LineSession;
use App\Services\ReservationLock;
use App\Services\ReservationStatusChanger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;

/** LINEで本人確認した人の、予約の確認・キャンセル */
class LineReservationController extends Controller implements HasMiddleware
{
    public function __construct(private LineSession $session)
    {
    }

    /** LINEでの本人確認がまだ（または期限切れ）なら、入口へ戻して確認し直す */
    public static function middleware(): array
    {
        return [fn (Request $request, Closure $next) => app(LineSession::class)->user()
            ? $next($request)
            : redirect()->route('liff.entry', ['to' => 'reservations'])];
    }

    public function index()
    {
        $user = $this->user();

        return view('line.reservations', [
            'user' => $user,
            'upcoming' => $user->reservations()->upcoming()->with('service')->get(),
            'past' => $user->reservations()->with('service')
                // 「これから」に出ないものすべて（きょう、もう始まった予約も含む）
                ->whereNotIn('id', $user->reservations()->upcoming()->pluck('id'))
                ->orderByDesc('date')->orderByDesc('starts_at')->limit(5)->get(),
        ]);
    }

    /** Webで取った予約を、予約番号と電話番号の下4桁で本人のLINEに結びつける */
    public function attach(Request $request)
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'phone_last4' => ['required', 'string', 'max:10'],
        ], [], ['code' => '予約番号', 'phone_last4' => '電話番号の下4桁']);

        $user = $this->user();
        $reservation = Reservation::findByCodeAndPhone($validated['code'], $validated['phone_last4']);
        if (! $reservation || ! $reservation->isUpcoming()) {
            return back()->withInput()->with('error', '予約番号と電話番号の組み合わせに一致する、これからのご予約が見つかりません');
        }

        try {
            ReservationLock::run(function () use ($reservation, $user) {
                $reservation->refresh();
                if ($reservation->line_user_id === $user->id) {
                    return; // 登録ずみ
                }
                if ($reservation->line_user_id) {
                    throw new UserFacingException('このご予約は、すでに別のLINEで登録されています。お電話でお問い合わせください');
                }
                $user->ensureCanAddReservation();
                $reservation->update(['line_user_id' => $user->id]);
            });
        } catch (UserFacingException $e) {
            return back()->with('error', $e->getMessage());
        }
        if (! $user->customer_id) {
            $user->update(['customer_id' => $reservation->customer_id]);
        }

        return redirect()->route('line.reservations')->with('success', "ご予約 {$reservation->code} をLINEに登録しました");
    }

    public function cancel(string $code, ReservationStatusChanger $changer)
    {
        $user = $this->user();
        // 自分の予約だけ。ほかの人の予約番号は「無い」のと同じ扱いにする
        $reservation = $user->reservations()->where('code', $code)->firstOrFail();

        try {
            $changer->cancelByCustomer($reservation);
        } catch (UserFacingException $e) {
            return redirect()->route('line.reservations')->with('error', $e->getMessage());
        }
        $user->recordAction('cancel', "［LINEから予約をキャンセル］{$reservation->dateTimeLabel()} {$reservation->service->name}（{$reservation->code}）");

        return redirect()->route('line.reservations')->with('success', "ご予約 {$reservation->code} をキャンセルしました");
    }

    private function user(): LineUser
    {
        return $this->session->user();
    }
}
