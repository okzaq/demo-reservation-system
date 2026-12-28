<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    /** 顧客一覧（名前・カナ・電話番号で検索） */
    public function index(Request $request)
    {
        $keyword = trim((string) $request->query('q', ''));

        $customers = Customer::query()
            ->when($keyword, function ($query) use ($keyword) {
                $digits = Customer::normalizePhone($keyword);
                $query->where(fn ($q) => $q
                    ->where('name', 'like', "%{$keyword}%")
                    ->orWhere('kana', 'like', "%{$keyword}%")
                    ->when($digits, fn ($qq) => $qq->orWhere('phone', 'like', "%{$digits}%")));
            })
            ->withCount('reservations')
            ->orderByDesc('updated_at')
            ->paginate(20)
            ->withQueryString();

        return view('admin.customers.index', [
            'customers' => $customers,
            'keyword' => $keyword,
        ]);
    }

    /** 顧客カルテ（来店履歴 + メモ） */
    public function show(Customer $customer)
    {
        return view('admin.customers.show', [
            'customer' => $customer->load('lineUsers'),
            'history' => $customer->reservations()
                ->with('service')
                ->orderByDesc('date')
                ->orderByDesc('starts_at')
                ->get(),
        ]);
    }

    /** カルテメモの更新 */
    public function updateNote(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $customer->update(['note' => $validated['note'] ?? '']);

        return back()->with('success', 'カルテメモを保存しました');
    }
}
