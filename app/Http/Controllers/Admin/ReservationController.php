<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\UserFacingException;
use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Services\ReservationStatusChanger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReservationController extends Controller
{
    /** 予約一覧（日付・ステータスで絞り込み） */
    public function index(Request $request)
    {
        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::in(array_keys(Reservation::STATUSES))],
        ]);

        $reservations = Reservation::query()
            ->when($filters['date'] ?? null, fn ($q, $date) => $q->whereDate('date', $date))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->with(['customer', 'service', 'notices'])
            ->orderByDesc('date')
            ->orderBy('starts_at')
            ->paginate(20)
            ->withQueryString();

        return view('admin.reservations.index', [
            'reservations' => $reservations,
            'filters' => $filters,
        ]);
    }

    /** ステータス変更 */
    public function updateStatus(Request $request, Reservation $reservation, ReservationStatusChanger $changer)
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(Reservation::STATUSES))],
        ]);

        try {
            $notice = $changer->changeByStaff($reservation, $validated['status']);
        } catch (UserFacingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success',
            "予約 {$reservation->code} を「{$reservation->statusLabel()}」に変更しました"
            . ($notice ? '。お客様にLINEでお知らせします（結果は予約一覧の「LINE」に出ます）' : ''));
    }
}
