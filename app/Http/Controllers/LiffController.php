<?php

namespace App\Http\Controllers;

use App\Exceptions\UserFacingException;
use App\Models\LineUser;
use App\Services\Line\Liff;
use App\Services\Line\LiffLogin;
use App\Services\Line\LineSession;
use Illuminate\Http\Request;

/**
 * LINEの中で開いたときの入口（LIFF のエンドポイントURL）。
 * ここで1回だけ本人確認をして、あとは普通のWeb予約画面をそのまま使う。
 */
class LiffController extends Controller
{
    public function __construct(private LineSession $session)
    {
    }

    public function entry(Request $request)
    {
        return view('line.entry', [
            'liffId' => Liff::id(),
            'to' => $this->to($request),
            'devLogin' => Liff::allowsDevLogin(),
        ]);
    }

    public function login(Request $request, LiffLogin $login)
    {
        abort_unless(Liff::enabled(), 404);
        $validated = $request->validate(['id_token' => ['required', 'string', 'max:5000']]);

        try {
            $user = $login->login($validated['id_token']);
        } catch (UserFacingException $e) {
            return redirect()->route('liff.entry', ['to' => $this->to($request)])->with('error', $e->getMessage());
        }
        $this->session->login($user);

        return redirect(Liff::destination($this->to($request)));
    }

    /** LIFF ID を設定していないローカル環境で、架空の友だちとして試す（line:simulate と同じ人） */
    public function devLogin(Request $request)
    {
        abort_unless(Liff::allowsDevLogin(), 404);

        $user = LineUser::firstOrCreate(['line_user_id' => 'Udemo0000000000000000000000000001'], ['display_name' => 'デモ 太郎']);
        $this->session->login($user);

        return redirect(Liff::destination($this->to($request)));
    }

    public function logout()
    {
        $this->session->logout();

        return redirect()->route('booking.index')->with('success', 'LINEとの連携を終了しました');
    }

    private function to(Request $request): string
    {
        $to = $request->input('to');

        return is_string($to) && isset(Liff::DESTINATIONS[$to]) ? $to : 'booking';
    }
}
