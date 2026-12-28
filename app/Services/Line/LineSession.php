<?php

namespace App\Services\Line;

use App\Models\LineUser;

/** LINEで本人確認した人を、Web予約のセッションに結びつける（管理画面のログインとは別物） */
class LineSession
{
    private const KEY = 'line_user_id';

    public function login(LineUser $user): void
    {
        session()->regenerate(); // セッション固定攻撃を防ぐ
        session([self::KEY => $user->id]);
    }

    public function user(): ?LineUser
    {
        $id = session(self::KEY);

        return $id ? LineUser::find($id) : null;
    }

    public function logout(): void
    {
        session()->forget(self::KEY);
        session()->regenerate();
    }
}
