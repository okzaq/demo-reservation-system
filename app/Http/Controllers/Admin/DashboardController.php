<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Reservation;
use Carbon\CarbonImmutable;

class DashboardController extends Controller
{
    public function index()
    {
        $today = CarbonImmutable::today();

        return view('admin.dashboard', [
            'todayReservations' => Reservation::whereDate('date', $today)
                ->whereIn('status', Reservation::BLOCKING_STATUSES)
                ->with(['customer', 'service'])
                ->orderBy('starts_at')
                ->get(),
            'stats' => [
                '本日の予約' => Reservation::whereDate('date', $today)
                    ->whereIn('status', Reservation::BLOCKING_STATUSES)->count(),
                '未確定（受付）' => Reservation::where('status', 'pending')
                    ->whereDate('date', '>=', $today)->count(),
                '今週の予約' => Reservation::whereBetween('date', [$today, $today->addDays(6)])
                    ->whereIn('status', Reservation::BLOCKING_STATUSES)->count(),
                '登録顧客数' => Customer::count(),
            ],
        ]);
    }
}
